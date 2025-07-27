<?php

namespace GptActions\Extension;

use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldGroup;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\TextField;

/**
 * Adds GPT-related metadata fields (title and description) to SiteConfig.
 * These values are used in the generated OpenAPI document to define the
 * plugin's metadata for GPT integrations.
 */
class GPTSiteConfigExtension extends Extension {
    private static $db = [
        'GPTActionTitle' => 'Varchar(255)',
        'GPTActionDescription' => 'Text',
        'GPTAnalyticsMeasurementID' => 'Varchar(32)',
        'GPTAnalyticsAPISecret' => 'Varchar(64)',
    ];

    /**
     * Adds custom GPT API metadata fields to the CMS interface under "GPT Actions" tab.
     *
     * @param FieldList $fields
     */
    public function updateCMSFields(FieldList $fields) {
        $fields->addFieldsToTab('Root.GPT Actions', [
            FieldGroup::create(
                _t('GptActions.GPT_ACTION_SETTINGS', 'GPT Action Settings'),
                TextField::create('GPTActionTitle', _t('GptActions.GPT_ACTION_TITLE', 'GPT Action Title')),
                TextField::create('GPTActionDescription', _t('GptActions.GPT_ACTION_DESCRIPTION', 'GPT Action Description'))
            ),
            FieldGroup::create(
                _t('GptActions.GPT_ANALYTICS_SETTINGS', 'GPT Analytics Settings'),
                TextField::create('GPTAnalyticsMeasurementID', _t('GptActions.GA4_MEASUREMENT_ID', 'GA4 Measurement ID')),
                TextField::create('GPTAnalyticsAPISecret', _t('GptActions.GA4_API_SECRET', 'GA4 API Secret'))
            )

        ]);
    }
}
