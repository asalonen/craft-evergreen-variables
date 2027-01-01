<?php

namespace smallhinge\evergreen;

use Craft;
use craft\base\Model;
use craft\base\Plugin as BasePlugin;
use craft\ckeditor\Plugin as Ckeditor;
use craft\events\DefineFieldHtmlEvent;
use craft\events\RegisterComponentTypesEvent;
use craft\events\RegisterGqlDirectivesEvent;
use craft\events\RegisterUrlRulesEvent;
use craft\events\RegisterUserPermissionsEvent;
use craft\events\SiteEvent;
use craft\fields\PlainText;
use craft\helpers\Queue;
use craft\models\Section;
use craft\queue\jobs\PropagateElements;
use craft\services\Elements;
use craft\services\Gql;
use craft\services\Sites;
use craft\services\UserPermissions;
use craft\web\twig\variables\CraftVariable;
use craft\web\UrlManager;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\gql\VariablesDirective;
use smallhinge\evergreen\models\Settings;
use smallhinge\evergreen\services\Flattener;
use smallhinge\evergreen\services\Picker;
use smallhinge\evergreen\services\Usage;
use smallhinge\evergreen\web\assets\ckeditor\CkeditorVariablesAsset;
use smallhinge\evergreen\web\assets\picker\PickerAsset;
use smallhinge\evergreen\web\twig\EvergreenVariable;
use smallhinge\evergreen\web\twig\Extension;
use yii\base\Event;

/**
 * Evergreen Variables plugin.
 *
 * @method static Plugin getInstance()
 * @method Settings getSettings()
 * @property-read Flattener $flattener
 * @property-read Picker $picker
 * @property-read Usage $usage
 */
class Plugin extends BasePlugin
{
    public const PERMISSION_SAVE = 'evergreen-variables:save';
    public const PERMISSION_CREATE = 'evergreen-variables:create';
    public const PERMISSION_DELETE = 'evergreen-variables:delete';

    public string $schemaVersion = '1.0.0';
    public bool $hasCpSettings = true;
    public bool $hasCpSection = true;

    public static function config(): array
    {
        return [
            'components' => [
                'flattener' => Flattener::class,
                'picker' => Picker::class,
                'usage' => Usage::class,
            ],
        ];
    }

    public function init(): void
    {
        parent::init();

        Craft::$app->getView()->registerTwigExtension(new Extension());

        Event::on(Elements::class, Elements::EVENT_REGISTER_ELEMENT_TYPES, function(RegisterComponentTypesEvent $event) {
            $event->types[] = Variable::class;
        });

        Event::on(CraftVariable::class, CraftVariable::EVENT_INIT, function(Event $event) {
            /** @var CraftVariable $craft */
            $craft = $event->sender;
            $craft->set('evergreen', EvergreenVariable::class);
        });

        if (Craft::$app->getRequest()->getIsCpRequest()) {
            $this->registerCpRoutes();
            $this->registerPlainTextPicker();
        }

        $this->registerPermissions();

        // Craft only does this for its own element types
        Event::on(Sites::class, Sites::EVENT_AFTER_SAVE_SITE, function(SiteEvent $event) {
            if ($event->isNew && $event->oldPrimarySiteId) {
                Queue::push(new PropagateElements([
                    'elementType' => Variable::class,
                    'criteria' => ['siteId' => $event->oldPrimarySiteId],
                    'siteId' => $event->site->id,
                    'isNewSite' => true,
                ]));
            }
        });

        Event::on(Gql::class, Gql::EVENT_REGISTER_GQL_DIRECTIVES, function(RegisterGqlDirectivesEvent $event) {
            $event->directives[] = VariablesDirective::class;
        });

        if (class_exists(Ckeditor::class)) {
            Ckeditor::registerCkeditorPackage(CkeditorVariablesAsset::class, 'evergreen.js');
        }
    }

    public function getCpNavItem(): ?array
    {
        $item = parent::getCpNavItem();
        $item['label'] = Craft::t('evergreen-variables', 'Variables');
        return $item;
    }

    protected function createSettingsModel(): ?Model
    {
        return new Settings();
    }

    protected function settingsHtml(): ?string
    {
        $fieldOptions = [];
        foreach (Craft::$app->getFields()->getAllFields() as $field) {
            if ($field instanceof PlainText) {
                $fieldOptions[] = ['label' => $field->name, 'value' => $field->uid];
            }
        }

        $globalSetOptions = [];
        foreach (Craft::$app->getGlobals()->getAllSets() as $globalSet) {
            $globalSetOptions[] = ['label' => $globalSet->name, 'value' => $globalSet->uid];
        }

        $singleOptions = [];
        foreach (Craft::$app->getEntries()->getSectionsByType(Section::TYPE_SINGLE) as $section) {
            $singleOptions[] = ['label' => $section->name, 'value' => $section->uid];
        }

        return Craft::$app->getView()->renderTemplate('evergreen-variables/_settings.twig', [
            'settings' => $this->getSettings(),
            'fieldOptions' => $fieldOptions,
            'globalSetOptions' => $globalSetOptions,
            'singleOptions' => $singleOptions,
            'readOnly' => !Craft::$app->getConfig()->getGeneral()->allowAdminChanges,
            'hasCkeditor' => Craft::$app->getPlugins()->isPluginEnabled('ckeditor'),
        ]);
    }

    private function registerCpRoutes(): void
    {
        Event::on(UrlManager::class, UrlManager::EVENT_REGISTER_CP_URL_RULES, function(RegisterUrlRulesEvent $event) {
            $event->rules['evergreen-variables'] = 'evergreen-variables/variables/index';
            $event->rules['evergreen-variables/new'] = 'evergreen-variables/variables/create';
            $event->rules['evergreen-variables/<elementId:\d+>'] = 'elements/edit';
        });
    }

    private function registerPermissions(): void
    {
        Event::on(UserPermissions::class, UserPermissions::EVENT_REGISTER_PERMISSIONS, function(RegisterUserPermissionsEvent $event) {
            $event->permissions[] = [
                'heading' => Craft::t('evergreen-variables', 'Evergreen Variables'),
                'permissions' => [
                    self::PERMISSION_SAVE => [
                        'label' => Craft::t('evergreen-variables', 'Edit variables'),
                        'nested' => [
                            self::PERMISSION_CREATE => [
                                'label' => Craft::t('evergreen-variables', 'Create variables'),
                            ],
                            self::PERMISSION_DELETE => [
                                'label' => Craft::t('evergreen-variables', 'Delete variables'),
                            ],
                        ],
                    ],
                ],
            ];
        });
    }

    /**
     * Adds the “Insert variable” button to the Plain Text fields chosen in the plugin settings.
     */
    private function registerPlainTextPicker(): void
    {
        Event::on(PlainText::class, PlainText::EVENT_DEFINE_INPUT_HTML, function(DefineFieldHtmlEvent $event) {
            /** @var PlainText $field */
            $field = $event->sender;

            if ($event->static || !in_array($field->uid, $this->getSettings()->plainTextFields, true)) {
                return;
            }

            $view = Craft::$app->getView();
            $view->registerAssetBundle(PickerAsset::class);
            $event->html = $view->renderTemplate('evergreen-variables/_plain-text-input.twig', [
                'input' => $event->html,
                'siteId' => $event->element?->siteId,
            ]);
        });
    }
}
