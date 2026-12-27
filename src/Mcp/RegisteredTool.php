<?php

namespace GptActions\Mcp;

use Exception;
use GptActions\Controller\OAuthController;
use GptActions\Util\GPTActionRegistry;
use Mcp\Schema\Tool as ToolDefinition;
use Mcp\Schema\ToolAnnotations;
use Mcp\Server\Capability\Discovery\SchemaValidator;
use Mcp\Server\ClientGateway;
use Mcp\Server\Exception\ToolCallException;
use Mcp\Server\Handler\ToolHandlerInterface;
use Psr\Log\LoggerInterface;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use stdClass;
use Throwable;

/**
 * A tool of the registry as the MCP SDK takes it: its describe() as the definition, and its run() as the handler.
 */
class RegisteredTool implements ToolHandlerInterface
{
    /** @param array $tool the tool's describe(), see Tool */
    public function __construct(private readonly array $tool)
    {
    }

    public function definition(): ToolDefinition
    {
        $title = $this->title();

        return new ToolDefinition(
            $this->tool['name'],
            $title,
            $this->inputSchema(),
            $this->tool['description'] ?? '',
            // What a tool doesn't say is left out, and the client then supposes the worst
            new ToolAnnotations(
                $title,
                $this->readOnly(),
                $this->tool['destructive'] ?? null,
                $this->tool['idempotent'] ?? null,
                $this->tool['openWorld'] ?? null
            ),
            // ChatGPT asks it of each tool. The server checks the token on every call whatever it says
            meta: OAuthController::isOn()
                ? ['securitySchemes' => [['type' => 'oauth2', 'scopes' => [$this->readOnly() ? 'read' : 'write']]]]
                : null
        );
    }

    private function readOnly(): bool
    {
        return ($this->tool['readOnly'] ?? false) === true;
    }

    /** The SDK calls it after checking the arguments against the schema */
    public function execute(array $arguments, ClientGateway $gateway): mixed
    {
        try {
            return $this->run(json_decode(json_encode($arguments), true));
        } catch (ToolException $e) {
            throw new ToolCallException($e->getMessage());
        }
    }

    /** Runs it, for a caller that doesn't come through the SDK: checks the arguments first */
    public function checkAndRun(array $arguments): mixed
    {
        $errors = (new SchemaValidator())->validateAgainstJsonSchema((object) $arguments, $this->inputSchema());
        if ($errors) {
            throw new ToolException(implode(' ', array_column($errors, 'message')));
        }

        return $this->run($arguments);
    }

    /** @throws ToolException the only failure it lets out, with a text that is for the caller to read */
    private function run(array $arguments): mixed
    {
        $key = Grant::current()?->key;
        if ($key?->isLink() && !$this->readOnly()) {
            $key->spend(max(1, count((array) ($arguments[$this->tool['counts'] ?? ''] ?? []))));
        }
        try {
            $result = GPTActionRegistry::call($this->tool['name'], $arguments);
        } catch (Throwable $e) {
            // The name only: the arguments, and what an unexpected error says, may be private
            Injector::inst()->get(LoggerInterface::class)
                ->warning('[MCP] Tool failed', ['tool' => $this->tool['name'], 'error' => get_class($e)]);
            // Tools from before ToolException throw a plain Exception for the caller to read
            $said = get_class($e) === Exception::class || $e instanceof ToolException || $e instanceof ValidationException;
            throw new ToolException($said ? mb_substr($e->getMessage(), 0, 300) : 'The tool failed.');
        }
        if (json_encode($result) === false) {
            throw new ToolException('The result could not be encoded.');
        }

        return $result;
    }

    /** The name people see: describe()'s title, else the tool's name in words (GetPersonChildren: "Get person children") */
    private function title(): string
    {
        $title = trim($this->tool['title'] ?? '');

        return $title !== '' ? $title : ucfirst(strtolower(implode(' ', preg_split(
            '/(?<=[a-z])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/',
            $this->tool['name']
        ))));
    }

    private function inputSchema(): array
    {
        return self::schema(['properties' => $this->tool['parameters'] ?? [], 'additionalProperties' => false, 'type' => 'object']);
    }

    /** describe()'s way to JSON Schema: 'required' => true on a property becomes a name in its object's list */
    private static function schema(array $spec): array
    {
        if (is_bool($spec['required'] ?? null)) {
            unset($spec['required']);
        }
        // Only a description is a text. Anything else that names no type (an enum, oneOf) is left as it was written
        if (!array_diff_key($spec, ['title' => 1, 'description' => 1, 'default' => 1])) {
            $spec['type'] = 'string';
        }
        if (is_array($spec['items'] ?? null)) {
            $spec['items'] = self::schema($spec['items']);
        }
        if (is_array($spec['properties'] ?? null)) {
            $required = array_keys(array_filter($spec['properties'], fn($property) => ($property['required'] ?? false) === true));
            if ($required) {
                $spec['required'] = array_values(array_unique([...$spec['required'] ?? [], ...$required]));
            }
            $spec['properties'] = array_map([self::class, 'schema'], $spec['properties']) ?: new stdClass();
        }

        return $spec;
    }
}
