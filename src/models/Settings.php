<?php

namespace smallhinge\evergreen\models;

use craft\base\Model;

class Settings extends Model
{
    /** @var string[] UIDs of the Plain Text fields that get an “Insert variable” button */
    public array $plainTextFields = [];

    /** @var string[] UIDs of the global sets whose fields are offered in the picker */
    public array $globalSets = [];

    /** @var string[] UIDs of the Single sections whose fields are offered in the picker */
    public array $singles = [];

    public function setAttributes($values, $safeOnly = true): void
    {
        // Empty checkbox groups are posted as an empty string
        foreach (['plainTextFields', 'globalSets', 'singles'] as $name) {
            if (isset($values[$name]) && !is_array($values[$name])) {
                $values[$name] = [];
            }
        }

        parent::setAttributes($values, $safeOnly);
    }

    protected function defineRules(): array
    {
        return [
            [['plainTextFields', 'globalSets', 'singles'], 'each', 'rule' => ['string']],
        ];
    }
}
