<?php

namespace Hudhaifas\MCP;

use Exception;
use SilverStripe\Core\Config\Configurable;

/**
 * The tools of the site and its modules, each registered in the configuration of the module it belongs to, by its name.
 */
class ToolRegistry
{
    use Configurable;

    /** @config Name => class, a Tool */
    private static $available_actions = [];

    /**
     * @config
     * Names of tools this site keeps for administrators, whatever the tools say of themselves. It can only restrict: a tool
     * that is for administrators stays so.
     */
    private static $admin_only = [];

    /**
     * The tools a request may be given, by name: the one place where the levels are applied. Whatever answers a request
     * lists and runs these only.
     *
     * @return RegisteredTool[]
     */
    public static function toolsFor(Grant $grant): array
    {
        $tools = [];
        foreach (self::manifest() as $tool) {
            if ($grant->allows($tool)) {
                $tools[$tool['name']] = new RegisteredTool($tool);
            }
        }

        return $tools;
    }

    /** What each tool's describe() says, under the name it is registered with */
    public static function manifest(): array
    {
        $manifest = [];
        foreach (self::config()->get('available_actions') as $name => $class) {
            if (!$class || !method_exists($class, 'describe')) {
                continue;
            }
            $tool = ['name' => $name] + $class::describe();
            if (in_array($name, self::config()->get('admin_only'), true)) {
                $tool['admin'] = true;
            }
            $manifest[] = $tool;
        }

        return $manifest;
    }

    /** Runs a tool. It checks nothing: a request goes through toolsFor() */
    public static function call(string $name, array $params): mixed
    {
        $class = self::config()->get('available_actions')[$name] ?? null;
        if (!$class || !method_exists($class, 'run')) {
            throw new Exception("No tool '$name'.");
        }

        return $class::run($params);
    }
}
