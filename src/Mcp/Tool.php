<?php

namespace GptActions\Mcp;

/**
 * A tool an assistant may call. Extend it, and register the class by its name:
 *
 *   GptActions\Util\GPTActionRegistry:
 *     available_actions:
 *       GetArticle: MyArticleTool
 *
 * The server checks the tool's level (readOnly, admin) and the arguments before run(). Whether this member may see or change
 * this record is the tool's own check, with canView() and canEdit() as anywhere in Silverstripe.
 */
abstract class Tool
{
    /**
     * What the tool is:
     *
     *   name         as registered
     *   description  what it does and answers, for the assistant to choose by
     *   title        the name people see; made from the name when left out
     *   readOnly     true: only reads. Anything else, or left out, is a tool that changes data: only a key that may write has it
     *   admin        true: listed and run only for an administrator
     *   destructive  true: overwrites or removes what was there
     *   idempotent   true: the same call again changes nothing more
     *   openWorld    true: reaches out of the site (sends an email, asks another service); false: it doesn't
     *   counts       the parameter whose items each change a record, to count against a connection's hourly limit
     *   parameters   name => JSON Schema of the value, with 'required' => true on the ones it needs
     */
    abstract public static function describe(): array;

    /**
     * Does it, with the arguments as checked against describe(). The answer is an array or a string; a failure the
     * person should read is a ToolException.
     */
    abstract public static function run(array $params);
}
