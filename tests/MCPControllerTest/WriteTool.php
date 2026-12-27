<?php

namespace Hudhaifas\MCP\Tests\MCPControllerTest;

use Hudhaifas\MCP\Grant;
use Hudhaifas\MCP\Tool;
use SilverStripe\Dev\TestOnly;

/** Changes data, for administrators or not, as the test registers it */
class WriteTool extends Tool implements TestOnly
{
    public static int $runs = 0;

    public static function describe(): array
    {
        return ['description' => 'Changes something.', 'readOnly' => false, 'destructive' => false, 'openWorld' => true,
            'parameters' => ['Items' => ['type' => 'array', 'items' => ['type' => 'integer']]], 'counts' => 'Items'];
    }

    public static function run(array $params)
    {
        self::$runs++;

        return ['Key' => Grant::current()->key->Title];
    }
}
