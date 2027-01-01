<?php

namespace smallhinge\evergreen\helpers;

use Craft;
use craft\fieldlayoutelements\TitleField;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\fieldlayoutelements\UsageList;
use smallhinge\evergreen\fieldlayoutelements\VariableForm;

/**
 * Builds the fixed field layout of the variable edit screen.
 */
class EditLayout
{
    private static ?FieldLayout $layout = null;

    public static function get(): FieldLayout
    {
        if (self::$layout) {
            return self::$layout;
        }

        $layout = new FieldLayout(['type' => Variable::class]);
        $nameField = new TitleField([
            'label' => Craft::t('app', 'Name'),
            'uid' => '5d0b8c5e-5b0e-4a55-9a55-0d5f4c1f0a02',
        ]);
        $nameField->translatable = false;

        $tab = new FieldLayoutTab([
            'name' => Craft::t('evergreen-variables', 'Variable'),
            'layout' => $layout,
            'uid' => '5d0b8c5e-5b0e-4a55-9a55-0d5f4c1f0a01',
        ]);
        $tab->setElements([
            $nameField,
            new VariableForm(['uid' => '5d0b8c5e-5b0e-4a55-9a55-0d5f4c1f0a03']),
            new UsageList(['uid' => '5d0b8c5e-5b0e-4a55-9a55-0d5f4c1f0a04']),
        ]);
        $layout->setTabs([$tab]);

        return self::$layout = $layout;
    }
}
