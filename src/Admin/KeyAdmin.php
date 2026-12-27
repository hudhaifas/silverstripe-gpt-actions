<?php

namespace Hudhaifas\MCP\Admin;

use Hudhaifas\MCP\Model\MCPKey;
use SilverStripe\Admin\ModelAdmin;

class KeyAdmin extends ModelAdmin {

    private static $managed_models = [
        MCPKey::class
    ];
    private static $url_segment = 'mcp-keys';

    private static $menu_title = 'MCP Keys';
    private static $menu_icon_class = 'font-icon-lock';
}
