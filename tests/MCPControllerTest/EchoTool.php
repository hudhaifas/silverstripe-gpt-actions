<?php

namespace Hudhaifas\MCP\Tests\MCPControllerTest;

use Hudhaifas\MCP\Tool;
use Hudhaifas\MCP\ToolException;
use RuntimeException;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Security\Security;

class EchoTool extends Tool implements TestOnly
{
    public static function describe(): array
    {
        return [
            'name' => 'Echo',
            'readOnly' => true,
            'description' => 'Answers with what it was given.',
            'parameters' => [
                'Text' => ['type' => 'string', 'required' => true],
                'Times' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 5],
                'Code' => ['type' => ['integer', 'string'], 'pattern' => '^[A-Z]+$'],
                'Any' => ['oneOf' => [['type' => 'integer'], ['type' => 'boolean']]],
                'Size' => ['description' => 'In inches', 'enum' => [1, 2]],
                'Note' => ['description' => 'Only described'],
                'Place' => ['type' => 'object', 'properties' => [
                    'City' => ['type' => 'string', 'required' => true],
                    'Floor' => ['oneOf' => [['type' => 'integer'], ['enum' => ['ground']]]],
                    'Tags' => ['type' => 'array', 'items' => ['type' => 'string']],
                ]],
            ],
        ];
    }

    public static function run(array $params)
    {
        return match ($params['Text']) {
            'refuse' => throw new ToolException('You may not see this record.'),
            'bytes' => "\xB1\x31",
            'break' => throw new RuntimeException('https://secret.example/path'),
            default => $params + ['Member' => Security::getCurrentUser()?->ID],
        };
    }
}
