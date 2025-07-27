<?php

namespace GptActions\Model;

use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DatetimeField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Forms\TextField;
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
        'Key' => 'Varchar(64)',
        'IsActive' => 'Boolean',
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
        'Key' => 'Key',
        'IsActive' => 'Active?',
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

        if (!$this->Key) {
            $this->Key = bin2hex(random_bytes(32));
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
        $fields->replaceField('Key',
            ReadonlyField::create('Key', _t('GptActions.KEY_LABEL', 'API Key'))
        );
        $fields->replaceField('IsActive',
            CheckboxField::create('IsActive', _t('GptActions.IS_ACTIVE_LABEL', 'Is Active'))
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
