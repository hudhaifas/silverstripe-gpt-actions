<?php

namespace Hudhaifas\MCP\Tests\MCPControllerTest;

use Hudhaifas\MCP\Tool;
use Hudhaifas\MCP\ToolException;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Security\Group;

/** A tool as a site writes one: a record it already has, with that record's own permissions */
class RenameGroupTool extends Tool implements TestOnly
{
    public static function describe(): array
    {
        return ['description' => 'Renames a group.', 'parameters' => [
            'ID' => ['type' => 'integer', 'required' => true],
            'Title' => ['type' => 'string', 'required' => true, 'maxLength' => 255],
        ]];
    }

    public static function run(array $params)
    {
        $group = Group::get()->byID($params['ID']);
        if (!$group || !$group->canEdit()) {
            throw new ToolException('No such group, or you may not change it.');
        }
        $group->Title = $params['Title'];
        $group->write();

        return ['ID' => $group->ID, 'Title' => $group->Title];
    }
}
