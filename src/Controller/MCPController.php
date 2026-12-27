<?php

namespace GptActions\Controller;

use GptActions\Mcp\Grant;
use GptActions\Security\GPTKeyAuthenticator;
use GptActions\Util\GPTActionRegistry;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use Mcp\Schema\Icon;
use Mcp\Server\Server;
use Mcp\Server\Transport\CallbackStream;
use Mcp\Server\Transport\Http\Middleware\PassthroughMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Log\LoggerInterface;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Middleware\AllowedHostsMiddleware;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Manifest\ModuleResourceLoader;
use Throwable;

/**
 * The Model Context Protocol server over the registered tools, for ChatGPT, Claude or any other MCP client. The protocol is
 * the official PHP SDK's (mcp/sdk); this gives it the tools the request's key may use, and the site's name.
 *
 *   POST /mcp           every request needs a key
 *   POST /mcp/call      the same
 *   GET  /mcp/manifest  the tool list, public for discovery, without the administrators' tools
 *
 * Each request has one JSON answer: no sessions, and no streams of progress.
 *
 * A site turns it on with a route, and says what it is in configuration:
 *
 *   SilverStripe\Control\Director:
 *     rules:
 *       'mcp//$Action': 'GptActions\Controller\MCPController'
 *   GptActions\Controller\MCPController:
 *     server_name: 'my-site'
 *     server_title: 'My Site'
 *     instructions: 'What the site is and what its records are.'
 *
 * An extension may implement onAfterMcpRequest($request, $response, $grant, $started), to measure use.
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
        $tools = array_map(fn($tool) => $tool->definition(), array_values(GPTActionRegistry::toolsFor(new Grant(null, true))));

        return $this->answer(200, json_encode(['tools' => $tools], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function call(HTTPRequest $request): HTTPResponse
    {
        $started = microtime(true);
        $grant = null;
        try {
            if (!$this->originAllowed($request)) {
                $response = $this->error(403, -32600, 'Origin not allowed.');
            } else {
                // Only the key decides who acts, never a session that came with the request
                $grant = GPTKeyAuthenticator::singleton()->grantFor($request);
                $response = $grant
                    ? $grant->act(fn() => $this->serve($request, $grant))
                    : $this->error(401, -32001, 'Unauthorized. Send Authorization: Bearer <key>.')
                        ->addHeader('WWW-Authenticate', 'Bearer realm="mcp"');
            }
        } catch (Throwable $e) {
            // Where, not what it says, which may hold a query or a key
            $this->logger()->error('[MCP] ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
            $response = $this->error(500, -32603, 'Internal error.');
        }

        try {
            $this->extend('onAfterMcpRequest', $request, $response, $grant, $started);
        } catch (Throwable $e) {
            $this->logger()->warning('[MCP] onAfterMcpRequest failed', ['error' => get_class($e)]);
        }

        return $response;
    }

    /**
     * A browser page on another site must not drive it, with a key or without; assistants send no Origin. The page must be
     * the site's own, at a host Silverstripe was told to trust (SS_ALLOWED_HOSTS): any host can be claimed in a request.
     */
    private function originAllowed(HTTPRequest $request): bool
    {
        $origin = $request->getHeader('Origin');

        return !$origin || (
            strcasecmp(rtrim($origin, '/'), rtrim(Director::protocolAndHost(), '/')) === 0
            && in_array(Director::host(), Injector::inst()->get(AllowedHostsMiddleware::class)->getAllowedHosts(), true)
        );
    }

    private function serve(HTTPRequest $request, Grant $grant): HTTPResponse
    {
        $factory = new HttpFactory();
        $psrRequest = new ServerRequest(
            $request->httpMethod(),
            Director::absoluteURL('/' . $request->getURL()),
            $request->getHeaders(),
            $request->getBody() ?? ''
        );
        $transport = new StreamableHttpTransport(
            $psrRequest,
            $factory,
            $factory,
            // The origin is checked in originAllowed(), and the host is Silverstripe's to check (SS_ALLOWED_HOSTS)
            middleware: [new PassthroughMiddleware()],
            maxBodyBytes: (int) static::config()->get('max_body_bytes')
        );
        $answer = $this->server($grant)->run($transport);

        if ($answer->getBody() instanceof CallbackStream) {
            // A subscription to changes, which would hold a PHP process open with nothing to send
            return $this->error(404, -32601, 'Method not found.', json_decode($request->getBody(), true)['id'] ?? null);
        }
        $response = $this->answer($answer->getStatusCode(), (string) $answer->getBody(), $answer->getHeaderLine('Content-Type'));
        if ($answer->hasHeader('Allow')) {
            $response->addHeader('Allow', $answer->getHeaderLine('Allow'));
        }

        return $response;
    }

    /** The server for one request: only the tools its grant allows, so any other can't be seen or called */
    private function server(Grant $grant): Server
    {
        $config = static::config();
        $icons = array_map(fn($icon) => new Icon(
            Director::absoluteURL((string) ModuleResourceLoader::resourceURL($icon['src'])),
            $icon['mimeType'] ?? null,
            $icon['sizes'] ?? null
        ), array_values($config->get('server_icons')));

        $server = Server::builder()
            ->setServerInfo(
                $config->get('server_name'),
                $config->get('server_version'),
                icons: $icons ?: null,
                websiteUrl: Director::absoluteBaseURL(),
                title: $config->get('server_title')
            )
            ->setInstructions($config->get('instructions') ?: null)
            // All the tools in one page
            ->setPaginationLimit(1000);
        foreach (GPTActionRegistry::toolsFor($grant) as $tool) {
            $server->add($tool->definition(), $tool);
        }

        return $server->build();
    }

    private function error(int $status, int $code, string $message, int|string|null $id = null): HTTPResponse
    {
        return $this->answer($status, json_encode(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]));
    }

    private function answer(int $status, string $body, string $type = 'application/json'): HTTPResponse
    {
        $response = HTTPResponse::create($body, $status)
            // An answer is for its caller alone: never kept by a browser, a proxy or a CDN
            ->addHeader('Cache-Control', 'private, no-store')
            ->addHeader('Vary', 'Authorization');

        return $type ? $response->addHeader('Content-Type', $type) : $response;
    }

    private function logger(): LoggerInterface
    {
        return Injector::inst()->get(LoggerInterface::class);
    }
}
