<?php

namespace Hudhaifas\MCP\Tests\OAuthControllerTest;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/** A choice of the site's own on the page where a member agrees */
class ConsentExtension extends Extension implements TestOnly
{
    private static $db = ['MayMeasure' => 'Boolean'];
}
