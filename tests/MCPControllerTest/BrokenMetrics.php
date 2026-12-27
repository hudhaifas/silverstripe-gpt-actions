<?php

namespace GptActions\Tests\MCPControllerTest;

use RuntimeException;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class BrokenMetrics extends Extension implements TestOnly
{
    protected function onAfterMcpRequest(): void
    {
        throw new RuntimeException('metrics are down');
    }
}
