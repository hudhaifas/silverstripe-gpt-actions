<?php

namespace Hudhaifas\MCP\Tests\MCPControllerTest;

use Hudhaifas\MCP\Tool;
use SilverStripe\Dev\TestOnly;

class AdminTool extends Tool implements TestOnly
{
    public static function describe(): array
    {
        return ['name' => 'AdminOnly', 'readOnly' => true, 'admin' => true, 'description' => 'For administrators.'];
    }

    public static function run(array $params)
    {
        return 'done';
    }
}
