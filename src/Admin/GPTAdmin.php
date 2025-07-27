<?php

namespace GptActions\Admin;

use GptActions\Model\GPTKey;
use SilverStripe\Admin\ModelAdmin;

class GPTAdmin extends ModelAdmin {

    private static $managed_models = [
        GPTKey::class
    ];
    private static $url_segment = 'gpt-keys';

    private static $menu_title = 'GPT Keys';
    private static $menu_icon_class = 'font-icon-lock';
}
