<?php

namespace GptActions\Controller;

use GptActions\Mcp\Grant;
use GptActions\Security\GPTKeyAuthenticator;
use GptActions\Util\GPTActionRegistry;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Mcp\Schema\Icon;
use Mcp\Server\Server;
use Mcp\Server\Transport\CallbackStream;
use Mcp\Server\Transport\Http\Middleware\PassthroughMiddleware;
use Mcp\Server\Transport\StreamableHttpTransport;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;
use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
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

    public function index(HTTPRequest $request): HTTPResponse
    {
        return $this->call($request);
    }

    public function manifest(): HTTPResponse
    {
        $tools = array_map(fn($tool) => $tool->definition(), array_values(GPTActionRegistry::toolsFor(new Grant(null, true))));

        return $this->json(200, ['tools' => $tools]);
    }

    public function call(HTTPRequest $request): HTTPResponse
    {
        $started = microtime(true);
        $grant = null;
        try {
            if ($request->getHeader('Origin')) {
                // Only a browser page sends it, and none may drive this, its own site's included
                $response = $this->error(403, -32600, 'Not for browsers.');
            } elseif ($grant = GPTKeyAuthenticator::singleton()->grantFor($request)) {
                // Only the key decides who acts, never a session that came with the request
                $response = $grant->act(fn() => $this->serve($request, $grant));
            } else {
                $response = $this->error(401, -32001, 'Unauthorized. Send Authorization: Bearer <key>.')
                    ->addHeader('WWW-Authenticate', OAuthController::challenge($request));
            }
        } catch (Throwable $e) {
            self::log($e);
            $response = $this->error(500, -32603, 'Internal error.');
        }
        try {
            $this->extend('onAfterMcpRequest', $request, $response, $grant, $started);
        } catch (Throwable $e) {
            // The tool has run: a failure here must not read as its own, or the assistant would do it again
            self::log($e);
        }

        return $response;
    }

    private function serve(HTTPRequest $request, Grant $grant): HTTPResponse
    {
        $factory = new HttpFactory();
        $answer = $this->server($grant)->run(new StreamableHttpTransport(
            new ServerRequest(
                $request->httpMethod(),
                Director::absoluteURL('/' . $request->getURL()),
                $request->getHeaders(),
                $request->getBody() ?? ''
            ),
            $factory,
            $factory,
            // The SDK's own check is of the origin, done in call()
            middleware: [new PassthroughMiddleware()],
            maxBodyBytes: (int) static::config()->get('max_body_bytes')
        ));

        // A subscription to changes would hold a PHP process open with nothing to send
        return $answer->getBody() instanceof CallbackStream
            ? $this->error(404, -32601, 'Method not found.', json_decode($request->getBody(), true)['id'] ?? null)
            : $this->answer($answer);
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

    /** Where it failed, not what it says, which may hold a query or a key */
    public static function log(Throwable $e): void
    {
        Injector::inst()->get(LoggerInterface::class)
            ->error('[MCP] ' . get_class($e) . ' at ' . basename($e->getFile()) . ':' . $e->getLine());
    }

    private function error(int $status, int $code, string $message, int|string|null $id = null): HTTPResponse
    {
        return $this->json($status, ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]]);
    }

    private function json(int $status, array $body): HTTPResponse
    {
        return $this->answer(new Response($status, ['Content-Type' => 'application/json'], json_encode($body)));
    }

    private function answer(ResponseInterface $answer): HTTPResponse
    {
        $response = HTTPResponse::create((string) $answer->getBody(), $answer->getStatusCode());
        foreach (array_keys($answer->getHeaders()) as $name) {
            $response->addHeader($name, $answer->getHeaderLine($name));
        }

        // An answer is for its caller alone: never kept by a browser, a proxy or a CDN
        return $response->addHeader('Cache-Control', 'private, no-store')->addHeader('Vary', 'Authorization');
    }
}
