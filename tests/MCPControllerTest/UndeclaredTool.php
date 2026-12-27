<?php

namespace Hudhaifas\MCP\Tests\MCPControllerTest;

use SilverStripe\Dev\TestOnly;

/** A tool from before the base class, which doesn't say whether it changes data */
class UndeclaredTool implements TestOnly
{
    public static function describe(): array
    {
        return ['name' => 'Undeclared', 'description' => 'Says nothing of its level.'];
    }

    public static function run(array $params)
    {
        return [];
    }
}
