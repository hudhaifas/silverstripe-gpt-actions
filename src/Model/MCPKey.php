<?php

namespace Hudhaifas\MCP\Model;

use Hudhaifas\MCP\ToolException;
use SilverStripe\Control\Controller;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DatetimeField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\Queries\SQLUpdate;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;

/**
 * Represents a key an assistant calls the MCP server with.
 *
 * Each key is optionally linked to a Member (Owner), has an activation flag,
 * and can have an expiration datetime. Keys are generated automatically if not set.
 */
class MCPKey extends DataObject {
    // The module's first name, kept so that keys and connections already made stay
    private static $table_name = 'GPTKey';
    private static $singular_name = 'MCP Key';
    private static $plural_name = 'MCP Keys';

    /**
     * @config
     * Database fields for the API key record.
     */
    private static $db = [
        'Title' => 'Varchar(255)',
        'Key' => 'Varchar(64)', // legacy plaintext, cleared on dev/build once hashed
        'KeyHash' => 'Varchar(64)',
        'KeyPrefix' => 'Varchar(8)',
        'IsActive' => 'Boolean',
        'Access' => "Enum('Read,Write','Read')", // over MCP: a Read key is never given a tool that changes data
        'ExpiresAt' => 'Datetime',

        // Only on a link: a key a member made by connecting an assistant (OAuthController), not one made in the CMS. Its
        // tokens are kept as hashes, and change only through swap()
        'OAuthClientID' => 'Text', // the assistant its tokens are for
        'OAuthCodeHash' => 'Varchar(64)',
        'OAuthCodeChallenge' => 'Varchar(128)',
        'OAuthRedirectURI' => 'Text',
        'OAuthCodeExpires' => 'Datetime',
        'OAuthRefreshHash' => 'Varchar(64)',
        'OAuthFamilyHash' => 'Varchar(64)', // of the part that all its refresh tokens share, to know a used one
        'OAuthAccessHash' => 'Varchar(64)',
        'OAuthExpires' => 'Datetime', // of the access token
        'OAuthLastUsed' => 'Datetime',
        'OAuthWriteCount' => 'Int', // the changes made in the hour that began at OAuthWriteSince
        'OAuthWriteSince' => 'Datetime'
    ];

    private static $indexes = [
        'OAuthCodeHash' => true,
        'OAuthRefreshHash' => true,
        'OAuthFamilyHash' => true,
        'OAuthAccessHash' => true
    ];

    /**
     * @config
     * How many changes a link may make in an hour, and one whose member is an administrator. A call of a tool that changes
     * data is one, or as many as the items of the list the tool names in describe()'s `counts`
     */
    private static $write_limit = 500;
    private static $admin_write_limit = 1500;

    /**
     * @config
     * Relationship to a SilverStripe Member (key owner).
     */
    private static $has_one = [
        'Owner' => Member::class
    ];

    /**
     * @config
     * Fields to show in the CMS summary table.
     */
    private static $summary_fields = [
        'Title' => 'Title',
        'KeyPrefix' => 'Key starts with',
        'IsActive' => 'Active?',
        'Access' => 'Access',
        'ExpiresAt' => 'Expires At',
        'Owner.Name' => 'Owner',
        'OAuthLastUsed' => 'Linked assistant last used'
    ];

    /**
     * @config
     * Sort by creation time descending (newest first).
     */
    private static $default_sort = 'Created DESC';

    /**
     * Generates a secure random key if not already set.
     */
    public function onBeforeWrite() {
        parent::onBeforeWrite();

        if (!$this->KeyHash) {
            // Only the hash is stored: the key is shown once, right after it is created
            // A key given when the record is made (an import or a test fixture) is hashed as is
            $plain = $this->Key ?: bin2hex(random_bytes(32));
            $given = (bool) $this->Key;
            $this->KeyHash = self::hashKey($plain);
            $this->KeyPrefix = substr($plain, 0, 8);
            $this->Key = null;
            self::$justCreated = $given ? null : $plain;
        }
    }

    public function onAfterWrite() {
        parent::onAfterWrite();

        if (self::$justCreated !== null) {
            $request = Controller::curr()?->getRequest();
            if ($request && $request->hasSession()) {
                $request->getSession()->set('MCPKey.new.' . $this->ID, self::$justCreated);
            }
            self::$justCreated = null;
        }
    }

    /**
     * The key made by the last write of a new record, for the one time the CMS shows it
     */
    private static $justCreated = null;

    public static function hashKey(string $key): string {
        return hash('sha256', $key);
    }

    /**
     * Hash the plaintext keys saved before keys were hashed, and clear them
     */
    public function requireDefaultRecords() {
        parent::requireDefaultRecords();

        foreach (self::get()->filter('Key:not', ['', null]) as $legacy) {
            if (!$legacy->KeyHash) {
                $legacy->KeyHash = self::hashKey($legacy->Key);
                $legacy->KeyPrefix = substr($legacy->Key, 0, 8);
            }
            $legacy->Key = null;
            $legacy->write();
            DB::alteration_message("MCP key {$legacy->ID} is now stored hashed", 'changed');
        }
    }

    /**
     * Customizes the CMS form fields for editing API key records.
     *
     * @return FieldList
     */
    public function getCMSFields() {
        $fields = parent::getCMSFields();

        $fields->replaceField('Title',
            TextField::create('Title', _t(self::class . '.TITLE_LABEL', 'Title'))
        );
        $fields->removeByName(['Key', 'KeyHash', 'KeyPrefix']);
        $fields->removeByName(array_filter(array_keys(self::config()->get('db')), fn($name) => str_starts_with($name, 'OAuth')));
        $fields->insertAfter('Title', ReadonlyField::create('KeyPrefix', _t(self::class . '.KEY_PREFIX_LABEL', 'Key starts with')));

        // A new key is shown here once; after that only its first characters are kept
        $request = Controller::curr()?->getRequest();
        $session = ($request && $request->hasSession()) ? $request->getSession() : null;
        $shown = $session ? $session->get('MCPKey.new.' . $this->ID) : null;
        if ($shown) {
            $session->clear('MCPKey.new.' . $this->ID);
            $fields->insertAfter('Title', ReadonlyField::create('NewKey', _t(self::class . '.NEW_KEY_LABEL', 'API Key (copy it now, it is not shown again)'), $shown));
        }
        $fields->replaceField('IsActive',
            CheckboxField::create('IsActive', _t(self::class . '.IS_ACTIVE_LABEL', 'Is Active'))
        );
        $fields->replaceField('ExpiresAt',
            DatetimeField::create('ExpiresAt', _t(self::class . '.EXPIRES_AT_LABEL', 'Expires At'))->setHTML5(true)
        );

        return $fields;
    }

    /**
     * Checks whether the API key is currently valid.
     *
     * @return bool True if the key is active and not expired
     */
    public function isValid(): bool {
        if (!$this->IsActive) {
            return false;
        }

        if ($this->ExpiresAt && $this->ExpiresAt <= DBDatetime::now()) {
            return false;
        }

        return true;
    }

    /** Made by a member who connected an assistant, not in the CMS */
    public function isLink(): bool {
        return (string) $this->OAuthClientID !== '';
    }

    /** The member it acts for, or null once they are deleted, or while Silverstripe wouldn't let them sign in */
    public function activeOwner(): ?Member {
        $owner = $this->Owner();

        return $owner->exists() && $owner->canLogin() ? $owner : null;
    }

    /**
     * Sets columns in one statement, and only while the $where columns still hold their values: of two requests with the
     * same code or refresh token, one changes the row. A write() of a key read a moment earlier could put back a token that
     * was just revoked.
     *
     * @return bool whether it changed
     */
    public function swap(array $set, array $where = []): bool {
        $assign = [];
        foreach ($set as $column => $value) {
            $assign["\"$column\""] = $value;
        }
        $conditions = [];
        foreach (['ID' => $this->ID] + $where as $column => $value) {
            $conditions["\"GPTKey\".\"$column\" = ?"] = $value;
        }
        SQLUpdate::create('"GPTKey"', $assign, $conditions)->execute();

        return DB::affected_rows() === 1;
    }

    /**
     * Counts a link's changes against its hour, before they are made.
     *
     * @throws ToolException when they would pass the limit
     */
    public function spend(int $cost): void {
        $limit = (int) self::config()->get(Permission::checkMember($this->Owner(), 'ADMIN') ? 'admin_write_limit' : 'write_limit');
        $hour = date('Y-m-d H:00:00', DBDatetime::now()->getTimestamp());
        // MySQL assigns left to right: the count is worked out against the hour as it was, then the hour is set
        DB::prepared_query(
            'UPDATE "GPTKey" SET "OAuthWriteCount" = CASE WHEN "OAuthWriteSince" = ? THEN "OAuthWriteCount" + ? ELSE ? END, "OAuthWriteSince" = ?'
            . ' WHERE "ID" = ? AND ? <= ? AND ("OAuthWriteSince" IS NULL OR "OAuthWriteSince" <> ? OR "OAuthWriteCount" + ? <= ?)',
            [$hour, $cost, $cost, $hour, $this->ID, $cost, $limit, $hour, $cost, $limit]
        );
        if (DB::affected_rows() !== 1) {
            throw new ToolException("This connection may make $limit changes an hour, and this would pass it. Nothing was saved: continue later, or on the site.");
        }
    }
}
