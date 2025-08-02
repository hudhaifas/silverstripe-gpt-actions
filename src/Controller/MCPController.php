<?php

namespace GptActions\Controller;

use Exception;
use GptActions\Security\GPTKeyAuthenticator;
use GptActions\Util\GPTActionRegistry;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPResponse;

/**
 * MCPController exposes endpoints compatible with the Model Context Protocol (MCP).
 * This version uses JSON-RPC 2.0 for tool execution.
 *
 * Supported routes:
 * - GET /mcp/manifest: Returns the tool manifest (public for discovery)
 * - POST /mcp/call: Executes a registered tool (action) via JSON-RPC 2.0 (private, requires auth)
 */
class MCPController
    extends Controller {

    private static $allowed_actions = [
        'manifest',
        'call',
    ];

    private static $url_handlers = [
        'manifest' => 'manifest',
        'call' => 'call',
    ];

    /**
     * Returns a JSON tool manifest in the MCP format.
     * This endpoint is PUBLIC for client discovery.
     *
     * Example URL: /mcp/manifest
     *
     * @return HTTPResponse
     */
    public function manifest(): HTTPResponse {
        // This endpoint should be public so clients can discover tools.
        // The real security is on the `call` endpoint.

        $tools = [];
        foreach (GPTActionRegistry::manifest() as $action) {
            $tools[] = [
                'name' => $action['name'],
                'description' => $action['description'],
                'input_schema' => [
                    'type' => 'object',
                    'properties' => $action['parameters'] ?? [],
                ],
            ];
        }

        return HTTPResponse::create(json_encode([
            'tools' => $tools,
        ], JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT))
            ->addHeader('Content-Type', 'application/json');
    }

    /**
     * Executes a registered tool (action) based on a JSON-RPC 2.0 request.
     * This endpoint is PRIVATE and requires authentication.
     *
     * Example: POST /mcp/call
     *
     * @return HTTPResponse
     */
    public function call(): HTTPResponse {
        // Authenticate - this is the critical security check
        if (!GPTKeyAuthenticator::authenticate($this->getRequest())) {
            return $this->httpError(401, 'Unauthorized MCP access. Missing or invalid API key.');
        }

        $body = json_decode($this->getRequest()->getBody(), true);

        // Basic JSON-RPC 2.0 validation
        if (
            !isset($body['jsonrpc']) || $body['jsonrpc'] !== '2.0' ||
            !isset($body['method']) ||
            !isset($body['id'])
        ) {
            return $this->jsonRpcError(
                -32600, // Invalid Request
                'Invalid JSON-RPC 2.0 request format.',
                null,
                $body['id'] ?? null
            );
        }

        $toolName = $body['method'];
        $params = $body['params'] ?? [];
        $requestId = $body['id'];

        try {
            // Use your existing registry to call the action
            $result = GPTActionRegistry::call($toolName, $params);

            // Success response
            return HTTPResponse::create(json_encode([
                'jsonrpc' => '2.0',
                'result' => $result,
                'id' => $requestId,
            ]))
                ->addHeader('Content-Type', 'application/json');
        } catch (Exception $e) {
            // Error response
            return $this->jsonRpcError(
                -32000,
                $e->getMessage(),
                null,
                $requestId
            );
        }
    }

    /**
     * Helper to create a JSON-RPC 2.0 error response.
     * @param int $code
     * @param string $message
     * @param mixed $data
     * @param string|int|null $id
     * @return HTTPResponse
     */
    protected function jsonRpcError(int $code, string $message, $data, $id): HTTPResponse {
        $errorResponse = [
            'jsonrpc' => '2.0',
            'error' => [
                'code' => $code,
                'message' => $message,
                'data' => $data,
            ],
            'id' => $id,
        ];

        return HTTPResponse::create(json_encode($errorResponse))
            ->addHeader('Content-Type', 'application/json')
            ->setStatusCode(500);
    }
}
