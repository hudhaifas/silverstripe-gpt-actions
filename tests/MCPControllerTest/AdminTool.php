<?php

namespace GptActions\Tests\MCPControllerTest;

use GptActions\Mcp\Tool;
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
