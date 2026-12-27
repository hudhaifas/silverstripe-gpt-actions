<?php

namespace GptActions\Controller;

use GptActions\Mcp\Grant;
use GptActions\Mcp\ToolException;
use GptActions\Security\GPTKeyAuthenticator;
use GptActions\Util\GPTActionRegistry;
use GptActions\Util\GPTAnalytics;

use SilverStripe\Control\Controller;
use SilverStripe\Control\Director;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Environment;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * GPTController exposes endpoints for use in Custom GPT integrations via OpenAPI.
 *
 * Supported routes:
 * - GET /gpt/openapi: Returns the OpenAPI spec for available GPT actions
 * - GET /gpt/action/{ActionName}: Executes the registered GPT action
 *
 * Only tools that say readOnly => true and aren't for administrators, whatever the key: a GET must not change data.
 */
class GPTController extends Controller {
    private static $allowed_actions = [
        'openapi',
        'action',
    ];

    private static $url_handlers = [
        'action/$ActionName!' => 'action',
    ];

    public function init() {
        parent::init();

        $request = $this->getRequest();
        $actionName = $request->param('ActionName') ?? 'unknown';

        // Track all requests including unauthorized ones
        GPTAnalytics::trackEventOnShutdown('gpt_action_called', [
            'action_name' => $actionName,
            'success' => !$this->getResponse()->isError(),
        ]);
    }

    /**
     * Returns an OpenAPI 3.1-compliant JSON schema describing all available GPT actions.
     *
     * This endpoint is used by the ChatGPT interface to dynamically understand what actions
     * it can invoke, their required parameters, and response structures.
     *
     * Example URL: /gpt/openapi
     *
     * @return HTTPResponse
     */
    public function openapi(): HTTPResponse {
        $paths = [];
        $components = [
            'schemas' => []
        ];

        foreach (GPTActionRegistry::manifest() as $action) {
            if (!(new Grant())->allows($action)) {
                continue;
            }
            $actionName = $action['name'] ?? 'UnnamedAction';
            $parameters = [];

            // Build query parameters
            if (isset($action['parameters']) && is_array($action['parameters'])) {
                foreach ($action['parameters'] as $paramName => $paramSpec) {
                    $parameters[] = [
                        'name' => $paramName,
                        'in' => 'query',
                        'required' => (bool)($paramSpec['required'] ?? false),
                        'schema' => ['type' => $paramSpec['type'] ?? 'string'],
                        'description' => $paramSpec['description'] ?? '',
                    ];
                }
            }

            // Read response schema from action (fallback to generic)
            $responseSchema = $action['response'] ?? [
                'type' => 'object',
                'description' => 'Generic result wrapper',
            ];

            // Allow actions to register reusable components/schemas
            if (!empty($action['components']['schemas']) && is_array($action['components']['schemas'])) {
                // Merge schemas by name; last one wins
                foreach ($action['components']['schemas'] as $schemaName => $schema) {
                    $components['schemas'][$schemaName] = $schema;
                }
            }

            $paths["/gpt/action/{$actionName}"] = [
                'get' => [
                    'summary' => $action['description'] ?? '',
                    'operationId' => $actionName,
                    'parameters' => $parameters,
                    'responses' => [
                        '200' => [
                            'description' => 'Success',
                            'content' => [
                                'application/json' => [
                                    'schema' => [
                                        'type' => 'object',
                                        'properties' => [
                                            // Keep the top-level "result" envelope,
                                            // but let the action define its exact structure.
                                            'result' => $responseSchema
                                        ]
                                    ]
                                ]
                            ]
                        ]
                    ]
                ]
            ];
        }

        $config = SiteConfig::current_site_config();
        $baseUrl = Environment::getEnv('SS_BASE_URL') ?: Director::absoluteBaseURL();

        $openapi = [
            'openapi' => '3.1.0',
            'info' => [
                'title' => $config->GPTActionTitle ?? 'SilverStripe GPT Actions',
                'description' => $config->GPTActionDescription ?? 'SilverStripe actions API for custom GPT.',
                'version' => '1.0.0',
            ],
            'servers' => [
                ['url' => rtrim($baseUrl, '/')],
            ],
            'paths' => $paths,
        ];

        // Only add components if we have any
        if (!empty($components['schemas'])) {
            $openapi['components'] = $components;
        }

        return HTTPResponse::create(
            json_encode($openapi, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        )->addHeader('Content-Type', 'application/json');
    }


    /**
     * Executes a registered GPT Action via query parameters.
     * Called by ChatGPT when invoking a defined action.
     *
     * Example: /gpt/action/SearchPeople?Query=Ali
     */
    public function action(HTTPRequest $request): HTTPResponse {
        // Authenticate
        if (!GPTKeyAuthenticator::keyFor($request)) {
            return $this->httpError(401, 'Unauthorized GPT access. Missing or invalid API key.');
        }

        $actionName = $request->param('ActionName');

        if (!$actionName) {
            return $this->httpError(400, 'Action name missing in URL.');
        }

        // As an anonymous visitor, never as the key's owner
        $grant = new Grant();
        $tool = GPTActionRegistry::toolsFor($grant)[$actionName] ?? null;
        if (!$tool) {
            return $this->httpError(404, 'No such action.');
        }

        try {
            $result = $grant->act(fn() => $tool->checkAndRun($this->arguments($actionName, $request)));

            return HTTPResponse::create(json_encode(['result' => $result]))
                ->addHeader('Content-Type', 'application/json');
        } catch (ToolException $e) {
            return HTTPResponse::create(json_encode([
                'error' => [
                    'code' => -32000,
                    'message' => $e->getMessage()
                ]
            ]))
                ->addHeader('Content-Type', 'application/json')
                ->setStatusCode(500);
        }
    }

    /**
     * The action's own parameters from the query string, where everything is text, in the types they were declared with.
     */
    private function arguments(string $actionName, HTTPRequest $request): array {
        $parameters = GPTActionRegistry::describe($actionName)['parameters'] ?? [];
        $arguments = array_intersect_key($request->getVars(), $parameters);
        foreach ($arguments as $name => $value) {
            $filter = match (current(array_diff((array) ($parameters[$name]['type'] ?? 'string'), ['null']))) {
                'integer' => FILTER_VALIDATE_INT,
                'number' => FILTER_VALIDATE_FLOAT,
                'boolean' => FILTER_VALIDATE_BOOLEAN,
                default => null,
            };
            if ($filter && is_string($value)) {
                // What isn't one stays as it came, and is refused with the schema's own reason
                $arguments[$name] = filter_var($value, $filter, FILTER_NULL_ON_FAILURE) ?? $value;
            }
        }

        return $arguments;
    }
}
