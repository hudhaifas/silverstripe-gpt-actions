<?php

namespace GptActions\Util;

use Exception;
use SilverStripe\Core\Config\Config;

/**
 * GPTActionRegistry is a utility class that manages registration and execution
 * of custom GPT-compatible actions configured via YAML.
 *
 * Each action must be a class with (extend GptActions\Mcp\Tool, which says what goes in each):
 *   - a static `run(array $params)` method to perform the logic.
 *   - a static `describe()` method to return its name, description, level and parameters.
 */
class GPTActionRegistry {

    /**
     * @config
     * Names of tools this site keeps for administrators over MCP, whatever the tools say of themselves. It can only
     * restrict: a tool that is for administrators stays so.
     */
    private static $admin_only = [];

    /**
     * Retrieves the list of available actions defined in YAML config.
     *
     * @return array Associative array of method name => class reference.
     */
    protected static function getActions(): array {
        return Config::inst()->get(self::class, 'available_actions') ?? [];
    }

    /**
     * Executes a registered action by its method name, passing given parameters.
     *
     * @param string $method  The action method name (e.g., "SearchPeople").
     * @param array  $params  Parameters to pass to the action's run method.
     * @return mixed          The result returned from the action's run method.
     *
     * @throws Exception If the method is not registered or lacks a `run` method.
     */
    public static function call(string $method, array $params) {
        $actions = self::getActions();

        if (!isset($actions[$method])) {
            throw new Exception("Unknown method: $method");
        }

        $actionClass = $actions[$method];

        if (!method_exists($actionClass, 'run')) {
            throw new Exception("Action '$method' is invalid: missing 'run' method.");
        }

        return call_user_func([$actionClass, 'run'], $params);
    }

    /**
     * Returns metadata for all available actions, useful for OpenAPI generation.
     * Each action must implement a static `describe()` method that returns:
     *   [
     *     'name' => 'ActionName',
     *     'description' => 'Description...',
     *     'params' => [
     *       'paramName' => ['type' => 'string', 'description' => '...']
     *     ]
     *   ]
     *
     * @return array Array of metadata entries for each registered action.
     */
    public static function manifest(): array {
        $manifest = [];

        foreach (array_keys(self::getActions()) as $method) {
            if ($description = self::describe($method)) {
                $manifest[] = $description;
            }
        }

        return $manifest;
    }

    /**
     * One action's describe(), under the name it is registered with, or null when there is none.
     */
    public static function describe(string $method): ?array {
        $actionClass = self::getActions()[$method] ?? null;

        if (!$actionClass || !method_exists($actionClass, 'describe')) {
            return null;
        }

        $description = ['name' => $method] + $actionClass::describe();
        if (in_array($method, Config::inst()->get(self::class, 'admin_only') ?? [], true)) {
            $description['admin'] = true;
        }

        return $description;
    }
}
