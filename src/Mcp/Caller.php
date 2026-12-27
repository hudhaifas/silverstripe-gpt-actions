<?php

namespace GptActions\Mcp;

use GptActions\Model\GPTKey;

/**
 * The key that made the current MCP request, for a tool whose permission is on the key itself. The member it acts for, if
 * any, is Security::getCurrentUser(). Null outside an MCP request.
 */
class Caller
{
    private static ?GPTKey $key = null;

    public static function set(?GPTKey $key): void
    {
        self::$key = $key;
    }

    public static function key(): ?GPTKey
    {
        return self::$key;
    }
}
