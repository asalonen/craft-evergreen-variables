<?php

namespace halfpage\evergreen\web\assets\ckeditor;

use craft\ckeditor\web\assets\BaseCkeditorPackageAsset;
use halfpage\evergreen\web\assets\picker\PickerAsset;

/**
 * Adds the “Insert variable” button to CKEditor fields.
 */
class CkeditorVariablesAsset extends BaseCkeditorPackageAsset
{
    public $sourcePath = __DIR__ . '/dist';
    public $depends = [PickerAsset::class];
    public $js = [
        ['evergreen.js', 'type' => 'module'],
    ];
    public string $namespace = '@halfpage/ckeditor5-evergreen-variables';
    public array $pluginNames = ['EvergreenVariables'];
    public array $toolbarItems = ['evergreenVariable'];
}
