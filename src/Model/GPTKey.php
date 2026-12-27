<?php

namespace GptActions\Model;

use SilverStripe\Control\Controller;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DatetimeField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;

/**
 * Represents an API key that can be used to authenticate GPT actions.
 *
 * Each API key is optionally linked to a Member (Owner), has an activation flag,
 * and can have an expiration datetime. Keys are generated automatically if not set.
 */
class GPTKey extends DataObject {
    private static $table_name = 'GPTKey';
    private static $singular_name = 'GPT Key';
    private static $plural_name = 'GPT Keys';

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
        'ExpiresAt' => 'Datetime'
    ];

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
        'Owner.Name' => 'Owner'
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
                $request->getSession()->set('GPTKey.new.' . $this->ID, self::$justCreated);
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
            DB::alteration_message("GPT key {$legacy->ID} is now stored hashed", 'changed');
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
            TextField::create('Title', _t('GptActions.TITLE_LABEL', 'Title'))
        );
        $fields->removeByName(['Key', 'KeyHash', 'KeyPrefix']);
        $fields->insertAfter('Title', ReadonlyField::create('KeyPrefix', _t('GptActions.KEY_PREFIX_LABEL', 'Key starts with')));

        // A new key is shown here once; after that only its first characters are kept
        $request = Controller::curr()?->getRequest();
        $session = ($request && $request->hasSession()) ? $request->getSession() : null;
        $shown = $session ? $session->get('GPTKey.new.' . $this->ID) : null;
        if ($shown) {
            $session->clear('GPTKey.new.' . $this->ID);
            $fields->insertAfter('Title', ReadonlyField::create('NewKey', _t('GptActions.NEW_KEY_LABEL', 'API Key (copy it now, it is not shown again)'), $shown));
        }
        $fields->replaceField('IsActive',
            CheckboxField::create('IsActive', _t('GptActions.IS_ACTIVE_LABEL', 'Is Active'))
        );
        $fields->replaceField('Access',
            DropdownField::create('Access', _t('GptActions.ACCESS_LABEL', 'Access'), [
                'Read' => _t('GptActions.ACCESS_READ', 'Read only'),
                'Write' => _t('GptActions.ACCESS_WRITE', 'Read and change'),
            ])
        );
        $fields->replaceField('ExpiresAt',
            DatetimeField::create('ExpiresAt', _t('GptActions.EXPIRES_AT_LABEL', 'Expires At'))->setHTML5(true)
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
}
