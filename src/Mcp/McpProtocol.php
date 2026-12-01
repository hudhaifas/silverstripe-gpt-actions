<?php

namespace GptActions\Mcp;

use ErrorException;
use Exception;
use stdClass;
use Throwable;

/**
 * The Model Context Protocol (JSON-RPC 2.0) message handling, with no Silverstripe dependency so it can be tested
 * with plain PHP (tests/Mcp/run.php). MCPController does the HTTP, authentication and logging around it.
 *
 * Follows the 2025-06-18 specification: initialize negotiates the version, tools/list returns JSON Schema tools,
 * tools/call returns result.content[] (and structuredContent for an object), and a failing tool is a result with
 * isError, not a protocol error.
 */
class McpProtocol
{
    const LATEST_VERSION = '2025-06-18';
    const MAX_BATCH = 20;
    const LEGACY_VERSION = '2025-03-26';
    const SUPPORTED_VERSIONS = [self::LATEST_VERSION, self::LEGACY_VERSION];

    /** @var array[] tools as {name, description, inputSchema} */
    private $tools;
    /** @var callable fn(string $name, array $arguments): mixed, throws Exception on failure */
    private $caller;
    /** @var callable|null fn(string $message, array $context): void */
    private $logger;
    /** @var string[] */
    private $toolNames;
    private $serverInfo;

    public function __construct(array $tools, callable $caller, array $serverInfo, ?callable $logger = null)
    {
        $this->tools = $tools;
        $this->toolNames = array_column($tools, 'name');
        $this->caller = $caller;
        $this->serverInfo = $serverInfo;
        $this->logger = $logger;
    }

    /**
     * Handles one decoded JSON body (a single message or a batch).
     *
     * @return array [int httpStatus, array|null payload]; null payload means HTTP 202 for notifications
     */
    public function handle($body, bool $authenticated, ?string $version = null): array
    {
        // Stateless HTTP: absent version header means 2025-03-26 per the transport spec.
        $version = $version ?? self::LEGACY_VERSION;
        if (!in_array($version, self::SUPPORTED_VERSIONS, true)) {
            return [400, self::error(-32600, 'Unsupported MCP-Protocol-Version.', null)];
        }
        if (!is_array($body) || $body === []) {
            return [400, self::error(-32600, 'Invalid Request', null)];
        }

        if (!self::isList($body)) {
            return $this->handleOne($body, $authenticated);
        }

        if ($version !== self::LEGACY_VERSION) {
            return [400, self::error(-32600, 'Batch requests are not supported by this protocol version.', null)];
        }

        if (count($body) > self::MAX_BATCH) {
            return [400, self::error(-32600, 'Batch too large (max ' . self::MAX_BATCH . ').', null)];
        }

        $responses = [];
        $status = 200;
        foreach ($body as $message) {
            [$s, $payload] = is_array($message) && !self::isList($message)
                ? $this->handleOne($message, $authenticated)
                : [400, self::error(-32600, 'Invalid Request', null)];
            if ($s === 401) {
                return [401, $payload];
            }
            if ($payload !== null) {
                $responses[] = $payload;
            }
        }

        return $responses ? [$status, $responses] : [202, null];
    }

    private function handleOne(array $msg, bool $authenticated): array
    {
        $method = $msg['method'] ?? null;
        $hasId = array_key_exists('id', $msg);
        $id = $hasId ? $msg['id'] : null;
        $params = $msg['params'] ?? [];

        if (($msg['jsonrpc'] ?? null) !== '2.0' || !is_string($method) || $method === '' || !is_array($params)
            || ($hasId && !is_int($id) && !is_string($id))) {
            $errorId = $hasId && (is_int($id) || is_string($id)) ? $id : null;
            return [400, self::error(-32600, 'Invalid Request', $errorId)];
        }

        // A client's reply to a server request, or a notification: nothing to answer
        if (!$hasId && str_starts_with($method, 'notifications/')) {
            return $authenticated || $method === 'notifications/initialized'
                ? [202, null] : [401, self::unauthorized()];
        }
        if (!$hasId) {
            return $authenticated ? [202, null] : [401, self::unauthorized()];
        }

        // initialize and ping carry no data, so they stay open for connection checks; everything else needs the key
        if (!$authenticated && !in_array($method, ['initialize', 'ping'], true)) {
            return [401, self::unauthorized($id)];
        }

        switch ($method) {
            case 'initialize':
                return [200, self::result($id, $this->initialize($params))];
            case 'ping':
                return [200, self::result($id, new stdClass())];
            case 'tools/list':
                return [200, self::result($id, ['tools' => $this->tools])];
            case 'tools/call':
                return $this->callTool($id, $params);
            case 'resources/list':
                return [200, self::result($id, ['resources' => []])];
            case 'resources/templates/list':
                return [200, self::result($id, ['resourceTemplates' => []])];
            case 'prompts/list':
                return [200, self::result($id, ['prompts' => []])];
        }

        // Deprecated: the method name used directly as a tool name (the original, non-standard call style)
        if (in_array($method, $this->toolNames, true)) {
            try {
                return [200, self::result($id, call_user_func($this->caller, $method, $params))];
            } catch (Throwable $e) {
                $this->log('Legacy call failed', ['tool' => $method, 'error' => get_class($e)]);
                return [200, self::error(-32000, self::safeMessage($e), $id)];
            }
        }

        return [200, self::error(-32601, 'Method not found: ' . $method, $id)];
    }

    private function initialize(array $params): array
    {
        $asked = $params['protocolVersion'] ?? null;

        return [
            'protocolVersion' => in_array($asked, self::SUPPORTED_VERSIONS, true) ? $asked : self::LATEST_VERSION,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => $this->serverInfo,
        ];
    }

    private function callTool($id, array $params): array
    {
        $name = $params['name'] ?? null;
        $args = $params['arguments'] ?? [];
        if ($args === null) {
            $args = [];
        }

        if (!is_string($name) || $name === '') {
            return [200, self::error(-32602, 'Missing tool name in params.', $id)];
        }
        if (!in_array($name, $this->toolNames, true)) {
            return [200, self::error(-32602, 'Unknown tool: ' . $name, $id)];
        }
        if (!is_array($args) || ($args && self::isList($args))) {
            return [200, self::error(-32602, 'Tool arguments must be an object.', $id)];
        }

        try {
            $result = call_user_func($this->caller, $name, $args);
        } catch (Throwable $e) {
            $this->log('Tool failed', ['tool' => $name, 'error' => get_class($e)]);
            return [200, self::result($id, [
                'content' => [['type' => 'text', 'text' => self::safeMessage($e)]],
                'isError' => true,
            ])];
        }

        $text = is_string($result) ? $result : json_encode(
            $result,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT
        );
        if ($text === false || ($text === '' && $result !== '')) {
            $this->log('Tool result could not be encoded', ['tool' => $name]);
            return [200, self::result($id, [
                'content' => [['type' => 'text', 'text' => 'The result could not be encoded.']],
                'isError' => true,
            ])];
        }
        $out = ['content' => [['type' => 'text', 'text' => $text]], 'isError' => false];
        if (is_array($result) && $result && !self::isList($result)) {
            $out['structuredContent'] = $result;
        }

        return [200, self::result($id, $out)];
    }

    /** A tool's own Exception text is meant for the caller; anything else (a PHP Error, a TypeError) is not. */
    private static function safeMessage(Throwable $e): string
    {
        return get_class($e) === 'Exception' || $e instanceof Exception && !($e instanceof ErrorException)
            ? mb_substr($e->getMessage(), 0, 300)
            : 'The tool failed.';
    }

    public static function isList(array $a): bool
    {
        return $a === [] || array_keys($a) === range(0, count($a) - 1);
    }

    public static function result($id, $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    public static function error(int $code, string $message, $id, $data = null): array
    {
        $e = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $e['data'] = $data;
        }

        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => $e];
    }

    public static function unauthorized($id = null): array
    {
        return self::error(-32001, 'Unauthorized MCP access. Send Authorization: Bearer <key>.', $id);
    }

    private function log(string $message, array $context): void
    {
        if ($this->logger) {
            call_user_func($this->logger, $message, $context);
        }
    }
}
