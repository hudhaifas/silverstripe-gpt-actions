<?php

namespace GptActions\Controller;

use GptActions\Mcp\Arguments;
use GptActions\Mcp\Caller;
use GptActions\Mcp\McpProtocol;
use GptActions\Model\GPTKey;
use GptActions\Security\GPTKeyAuthenticator;
use GptActions\Util\GPTActionRegistry;
use Psr\Log\LoggerInterface;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Manifest\ModuleResourceLoader;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Security\Security;
use stdClass;
use Throwable;

/**
 * The Model Context Protocol server over the registered tools (Streamable HTTP, POST only, JSON responses), for ChatGPT,
 * Claude or any other MCP client.
 *
 *   POST /mcp           JSON-RPC 2.0; every request needs a key
 *   POST /mcp/call      the same
 *   GET  /mcp/manifest  the tool list, public for discovery, without the administrators' tools
 *
 * The protocol itself is McpProtocol. What a site says about itself is configuration:
 *
 *   GptActions\Controller\MCPController:
 *     server_name: 'my-site'
 *     server_title: 'My Site'
 *     instructions: 'What the site is and what its records are.'
 *
 * An extension may implement onAfterMcpRequest($body, $key, $tools, $request, $status, $payload, $started), to measure use.
 */
class MCPController extends Controller
{
    /** @config The server's name for programs */
    private static $server_name = 'silverstripe';

    /** @config The name and version people see, and the icons as [src, mimeType, sizes], src a URL or 'vendor/module: path' */
    private static $server_title = 'Silverstripe';
    private static $server_version = '1.0.0';
    private static $server_icons = [];

    /** @config What the site and its records are, sent to the assistant once when it connects */
    private static $instructions = '';

    /** @config The longest request taken; more only for tools that take files */
    private static $max_body_bytes = 1048576;

    private static $allowed_actions = [
        'index',
        'manifest',
        'call',
    ];

    private static $url_handlers = [
        'manifest' => 'manifest',
        'call' => 'call',
    ];

    public function index(HTTPRequest $request): HTTPResponse
    {
        return $this->call($request);
    }

    public function manifest(): HTTPResponse
    {
        return $this->json(200, ['tools' => $this->tools(null)]);
    }

    public function call(HTTPRequest $request): HTTPResponse
    {
        $started = microtime(true);
        [$body, $refused] = $this->body($request);
        if ($refused) {
            return $refused;
        }

        // Only the key decides who acts, never a session that came with the request
        Security::setCurrentUser(null);
        $key = null;
        $tools = [];
        try {
            $key = GPTKeyAuthenticator::keyFor($request);
            if (!$key) {
                $id = is_array($body) ? ($body['id'] ?? null) : null;
                [$status, $payload] = [401, McpProtocol::unauthorized(is_int($id) || is_string($id) ? $id : null)];
            } else {
                $member = GPTKeyAuthenticator::memberFor($key);
                Security::setCurrentUser($member);
                Caller::set($key);
                $tools = $this->tools($member);
                [$status, $payload] = $this->protocol($tools)
                    ->handle($body, true, $request->getHeader('MCP-Protocol-Version'));
            }
        } catch (Throwable $e) {
            $this->logger()->error('[MCP] ' . get_class($e) . ': ' . $e->getMessage());
            [$status, $payload] = [500, McpProtocol::error(-32603, 'Internal error.', null)];
        } finally {
            Caller::set(null);
            Security::setCurrentUser(null);
        }

        try {
            $this->extend('onAfterMcpRequest', $body, $key, $tools, $request, $status, $payload, $started);
        } catch (Throwable $e) {
            $this->logger()->warning('[MCP] onAfterMcpRequest failed', ['error' => get_class($e)]);
        }

        if ($payload === null) {
            return HTTPResponse::create('', $status)->addHeader('Cache-Control', 'private, no-store');
        }
        $response = $this->json($status, $payload);

        return $status === 401 ? $response->addHeader('WWW-Authenticate', 'Bearer realm="mcp"') : $response;
    }

    /**
     * Who may be given a tool: an administrators' tool (admin) only a member who is one. Any other is listed, and checks its
     * own records when it runs. A tool that isn't listed can't be called either.
     */
    protected function allowed(array $tool, ?Member $member): bool
    {
        return ($tool['admin'] ?? false) !== true || ($member && Permission::checkMember($member, 'ADMIN'));
    }

    /** The decoded JSON body, or the response that refuses it: [body, null] or [null, response] */
    private function body(HTTPRequest $request): array
    {
        $refuse = fn(int $status, int $code, string $message) => [null, $this->json($status, McpProtocol::error($code, $message, null))];

        if (!$request->isPOST()) {
            // No server-initiated stream, so a GET (SSE) or DELETE (session end) is not supported
            [, $response] = $refuse(405, -32600, 'Use POST with a JSON-RPC body.');
            return [null, $response->addHeader('Allow', 'POST')];
        }
        if (stripos($request->getHeader('Content-Type') ?? '', 'application/json') === false) {
            return $refuse(415, -32600, 'Content-Type must be application/json.');
        }

        // A browser page must not drive this endpoint (DNS rebinding); assistants send no Origin header
        $origin = $request->getHeader('Origin');
        $originHost = $origin ? parse_url($origin, PHP_URL_HOST) : null;
        $host = $request->getHeader('Host');
        if ($origin && $originHost !== $host && $originHost !== parse_url('//' . $host, PHP_URL_HOST)) {
            return $refuse(403, -32600, 'Origin not allowed.');
        }

        $max = (int) static::config()->get('max_body_bytes');
        if ((int) $request->getHeader('Content-Length') > $max) {
            return $refuse(413, -32600, 'Request body is too large.');
        }
        $raw = $request->getBody() ?: file_get_contents('php://input');
        if ($raw === '' || $raw === false) {
            return $refuse(400, -32700, 'Request body is empty.');
        }
        if (strlen($raw) > $max) {
            return $refuse(413, -32600, 'Request body is too large.');
        }
        $body = json_decode($raw, true);

        return $body === null && json_last_error() !== JSON_ERROR_NONE ? $refuse(400, -32700, 'Invalid JSON.') : [$body, null];
    }

    private function protocol(array $tools): McpProtocol
    {
        return new McpProtocol(
            $tools,
            // McpProtocol refuses a tool that isn't in $tools
            fn(string $name, array $args) => GPTActionRegistry::call(
                $name,
                Arguments::check(GPTActionRegistry::describe($name)['parameters'] ?? [], $args)
            ),
            $this->serverInfo(),
            // Tool names only: never the arguments, which may be private, and never the key
            fn(string $message, array $context) => $this->logger()->warning('[MCP] ' . $message, $context),
            (string) static::config()->get('instructions')
        );
    }

    private function serverInfo(): array
    {
        $config = static::config();
        $icons = array_map(
            fn($icon) => ['src' => Director::absoluteURL((string) ModuleResourceLoader::resourceURL($icon['src']))] + $icon,
            array_values($config->get('server_icons'))
        );

        return [
            'name' => $config->get('server_name'),
            'title' => $config->get('server_title'),
            'version' => $config->get('server_version'),
            'websiteUrl' => Director::absoluteBaseURL(),
        ] + ($icons ? ['icons' => $icons] : []);
    }

    /** The tools this member may be given, as MCP lists them */
    private function tools(?Member $member): array
    {
        $tools = [];
        foreach (GPTActionRegistry::manifest() as $tool) {
            if (!$this->allowed($tool, $member)) {
                continue;
            }
            $title = McpProtocol::title($tool);
            $tools[] = [
                'name' => $tool['name'],
                'title' => $title,
                'description' => $tool['description'],
                'inputSchema' => $this->inputSchema($tool['parameters'] ?? []),
                'annotations' => ['title' => $title] + $this->annotations($tool),
            ];
        }

        return $tools;
    }

    /** An assistant asks before a tool that changes data, so one that doesn't say readOnly => true is listed as one */
    private function annotations(array $tool): array
    {
        if (($tool['readOnly'] ?? null) === true) {
            return ['readOnlyHint' => true, 'openWorldHint' => false];
        }

        return [
            'readOnlyHint' => false,
            'destructiveHint' => ($tool['destructive'] ?? false) === true,
            'idempotentHint' => ($tool['idempotent'] ?? false) === true,
            'openWorldHint' => false,
        ];
    }

    /** describe()'s parameters as JSON Schema: 'required' => true on a parameter becomes the schema's own list */
    private function inputSchema(array $parameters): array
    {
        $required = [];
        foreach ($parameters as $name => $spec) {
            if (($spec['required'] ?? false) === true) {
                $required[] = $name;
            }
            // An object's own list of the properties it needs stays
            if (!is_array($spec['required'] ?? null)) {
                unset($spec['required']);
            }
            $parameters[$name] = $spec + ['type' => 'string'];
        }

        return [
            'type' => 'object',
            'properties' => $parameters ?: new stdClass(),
            'additionalProperties' => false,
        ] + ($required ? ['required' => $required] : []);
    }

    private function json(int $status, array $payload): HTTPResponse
    {
        return HTTPResponse::create(
            json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_PARTIAL_OUTPUT_ON_ERROR
            ),
            $status
        )->addHeader('Content-Type', 'application/json')
            // An answer is for its caller alone: never kept by a browser, a proxy or a CDN
            ->addHeader('Cache-Control', 'private, no-store')
            ->addHeader('Vary', 'Authorization');
    }

    private function logger(): LoggerInterface
    {
        return Injector::inst()->get(LoggerInterface::class);
    }
}
