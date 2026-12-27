<?php

namespace Hudhaifas\MCP\Tests\OAuthControllerTest;

use RuntimeException;
use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

class BrokenLinkMetrics extends Extension implements TestOnly
{
    protected function onAfterLink(): void
    {
        throw new RuntimeException('metrics are down');
    }

    protected function onAfterUnlink(): void
    {
        throw new RuntimeException('metrics are down');
    }
}
