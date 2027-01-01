<?php

namespace smallhinge\evergreen\web\assets\ckeditor;

use craft\ckeditor\web\assets\BaseCkeditorPackageAsset;
use smallhinge\evergreen\web\assets\picker\PickerAsset;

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
    public string $namespace = '@smallhinge/ckeditor5-evergreen-variables';
    public array $pluginNames = ['EvergreenVariables'];
    public array $toolbarItems = ['evergreenVariable'];
}
