<?php

namespace smallhinge\evergreen\web\assets\picker;

use craft\web\AssetBundle;
use craft\web\assets\cp\CpAsset;
use craft\web\View;
use smallhinge\evergreen\elements\Variable;

/**
 * The list of variables shared by rich text and plain text fields.
 */
class PickerAsset extends AssetBundle
{
    public $sourcePath = __DIR__ . '/dist';
    public $depends = [CpAsset::class];
    public $js = ['picker.js'];
    public $css = ['picker.css'];

    public function registerAssetFiles($view): void
    {
        parent::registerAssetFiles($view);

        if ($view instanceof View) {
            $view->registerTranslations('evergreen-variables', [
                'as link',
                'Couldn’t load the variables.',
                'Double-click to edit.',
                'Insert variable',
                'Insert {name} as a link',
                'Nothing matches your search.',
                'Search variables',
                'There are no variables yet.',
                'This variable doesn’t exist.',
            ]);
            $view->registerJsWithVars(
                fn($elementType) => "EvergreenVariables.elementType = $elementType;",
                [Variable::class],
                View::POS_END,
            );
        }
    }
}
