<?php

namespace GptActions\Controller;

use GptActions\Mcp\McpProtocol;
use GptActions\Security\GPTKeyAuthenticator;
use Throwable;
use GptActions\Util\GPTActionRegistry;

use Psr\Log\LoggerInterface;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Injector\Injector;

/**
 * Model Context Protocol endpoint over the GPT action registry (Streamable HTTP, POST only, JSON responses).
 *
 *   GET  /mcp/manifest  the tool list, public for discovery
 *   POST /mcp/call      JSON-RPC 2.0; everything except initialize and ping needs the key
 *
 * The protocol itself is McpProtocol. Tools are the registered GPTActionRegistry actions, so a new action in
 * the project's GPTActionRegistry.available_actions config shows up here and in /gpt/openapi with no change to
 * this class.
 *
 * Configuration (YAML):
 *   GptActions\Controller\MCPController:
 *     server_name: 'My MCP Server'
 */
class MCPController extends Controller
{
    const MAX_BODY_BYTES = 1048576;

    private static $server_name = 'MCP Server';

    private static $allowed_actions = [
        'manifest',
        'call',
    ];
    private static $url_handlers = [
        'manifest' => 'manifest',
        'call' => 'call',
    ];

    public function manifest(): HTTPResponse
    {
        $tools = $this->buildToolList();
        $this->logger()->info('[MCP] Manifest served with ' . count($tools) . ' tools');

        return $this->json(200, ['tools' => $tools]);
    }

    public function call(HTTPRequest $request): HTTPResponse
    {
        $logger = $this->logger();

        if (!$request->isPOST()) {
            // No server-initiated stream, so a GET (SSE) or DELETE (session end) is not supported
            return $this->json(405, McpProtocol::error(-32600, 'Use POST with a JSON-RPC body.', null))
                ->addHeader('Allow', 'POST');
        }

        if (stripos($request->getHeader('Content-Type') ?? '', 'application/json') === false) {
            return $this->json(415, McpProtocol::error(-32600, 'Content-Type must be application/json.', null));
        }

        $raw = $request->getBody() ?: file_get_contents('php://input');
        if ($raw === '' || $raw === false) {
            return $this->json(400, McpProtocol::error(-32700, 'Request body is empty.', null));
        }
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            return $this->json(413, McpProtocol::error(-32600, 'Request body is too large.', null));
        }

        $body = json_decode($raw, true);
        if ($body === null && json_last_error() !== JSON_ERROR_NONE) {
            return $this->json(400, McpProtocol::error(-32700, 'Invalid JSON.', null, json_last_error_msg()));
        }

        // A browser page must not drive this endpoint (DNS rebinding); connectors send no Origin header
        $origin = $request->getHeader('Origin');
        $originHost = $origin ? parse_url($origin, PHP_URL_HOST) : null;
        $requestHost = $request->getHeader('Host');
        if ($origin && $originHost !== $requestHost && $originHost !== parse_url('//' . $requestHost, PHP_URL_HOST)) {
            return $this->json(403, McpProtocol::error(-32600, 'Origin not allowed.', null));
        }

        // Tools run anonymously unless GPTKeyAuthenticator.run_as_key_owner is on (see GPTKeyAuthenticator)
        $authenticated = GPTKeyAuthenticator::authenticate($request);
        GPTKeyAuthenticator::applyRunContext();

        $protocol = new McpProtocol(
            $this->buildToolList(),
            fn(string $name, array $args) => GPTActionRegistry::call($name, $args),
            ['name' => (string)static::config()->get('server_name'), 'version' => '2.0.0'],
            // Tool names and messages only: never arguments' values that may be private, and never the key
            fn(string $message, array $context) => $logger->warning('[MCP] ' . $message, $context)
        );

        try {
            $version = $request->getHeader('MCP-Protocol-Version') ?? null;
            [$status, $payload] = $protocol->handle($body, $authenticated, $version);
        } catch (Throwable $e) {
            $logger->error('[MCP] ' . get_class($e) . ': ' . $e->getMessage());
            return $this->json(500, McpProtocol::error(-32603, 'Internal error.', null));
        }

        if ($payload === null) {
            return HTTPResponse::create('', $status);
        }

        $response = $this->json($status, $payload);
        if ($status === 401) {
            $response->addHeader('WWW-Authenticate', 'Bearer realm="mcp"');
        }

        return $response;
    }

    protected function json(int $status, $payload): HTTPResponse
    {
        return HTTPResponse::create(
            json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR
            ),
            $status
        )->addHeader('Content-Type', 'application/json');
    }

    protected function logger(): LoggerInterface
    {
        return Injector::inst()->get(LoggerInterface::class);
    }

    protected function buildToolList(): array
    {
        $tools = [];
        foreach (GPTActionRegistry::manifest() as $action) {
            $tools[] = [
                'name' => $action['name'],
                'description' => $action['description'],
                'inputSchema' => $this->buildInputSchemaFromDescribe($action),
                // An action is read-only unless its describe() says 'readOnly' => false; clients skip confirmation
                // prompts for read-only tools, so a tool that changes data must declare it
                'annotations' => ['readOnlyHint' => $action['readOnly'] ?? true, 'openWorldHint' => false],
            ];
        }

        return $tools;
    }

    /**
     * Convert action['parameters'] from our describe() shape into valid JSON Schema: hoist per-property
     * 'required' => true into the top-level required[], default the type to string, and keep an empty
     * properties map an object ({}), not a list ([]).
     */
    private function buildInputSchemaFromDescribe(array $action): array
    {
        $props = [];
        $required = [];

        foreach (($action['parameters'] ?? []) as $name => $spec) {
            if (($spec['required'] ?? false) === true) {
                $required[] = $name;
            }
            unset($spec['required']);
            $spec['type'] = $spec['type'] ?? 'string';
            $props[$name] = $spec;
        }

        $schema = [
            'type' => 'object',
            'properties' => $props ?: new stdClass(),
            'additionalProperties' => false,
        ];
        if ($required) {
            $schema['required'] = array_values(array_unique($required));
        }

        return $schema;
    }
}
