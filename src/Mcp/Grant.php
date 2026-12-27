<?php

namespace GptActions\Mcp;

use GptActions\Model\GPTKey;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * What one request may do: the member it acts for, if any, and whether it may change data. It comes from the credential the
 * request carried (GPTKeyAuthenticator::grantFor()), never from the browser's session.
 */
class Grant
{
    private static ?Grant $current = null;

    public function __construct(
        public readonly ?Member $member = null,
        public readonly bool $write = false,
        public readonly ?GPTKey $key = null
    ) {
    }

    /**
     * Whether it may be given a tool, by the tool's level. A tool that doesn't say readOnly => true changes data, so a read
     * only grant never has it, not even an administrator's. One for administrators needs a member who is one.
     */
    public function allows(array $tool): bool
    {
        return (($tool['readOnly'] ?? false) === true || $this->write)
            && (($tool['admin'] ?? false) !== true || ($this->member && Permission::checkMember($this->member, 'ADMIN')));
    }

    /** Runs $callback as this grant's member, or as no one, and puts back who was there before */
    public function act(callable $callback): mixed
    {
        $before = self::$current;
        self::$current = $this;
        try {
            return Member::actAs($this->member, $callback);
        } finally {
            self::$current = $before;
        }
    }

    /** The grant of the call being answered, for a tool whose permission is on the key itself. Null outside one. */
    public static function current(): ?Grant
    {
        return self::$current;
    }
}
