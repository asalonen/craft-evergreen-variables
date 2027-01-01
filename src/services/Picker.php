<?php

namespace smallhinge\evergreen\services;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldInterface;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\fields\Dropdown;
use craft\fields\Email;
use craft\fields\Link;
use craft\fields\Number;
use craft\fields\PlainText;
use craft\helpers\StringHelper;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\helpers\Tokens;
use smallhinge\evergreen\Plugin;
use yii\base\Component;

/**
 * Provides the list of values that editors can insert.
 */
class Picker extends Component
{
    /** Field types whose value makes sense in the middle of a sentence */
    private const FIELD_TYPES = [PlainText::class, Number::class, Email::class, Dropdown::class, Link::class];

    /** @var array<string,string[]>|null */
    private ?array $contentFields = null;

    /**
     * @return array<int,array{name:string,items:array<int,array<string,mixed>>}>
     */
    public function groups(int $siteId): array
    {
        $groups = [];
        $user = Craft::$app->getUser()->getIdentity();

        /** @var Variable $variable */
        foreach (Variable::find()->siteId($siteId)->status(null)->all() as $variable) {
            $name = $variable->groupName ?? '';
            $groups[$name][] = [
                'id' => $variable->id,
                'label' => $variable->title,
                'token' => $variable->getToken(),
                'linkToken' => $variable->linkUrl ? $variable->getToken('link') : null,
                'preview' => $this->truncate($variable->getPlainText()),
                'editable' => $user && Craft::$app->getElements()->canSave($variable, $user),
            ];
        }

        // Ungrouped variables go first
        ksort($groups, SORT_NATURAL | SORT_FLAG_CASE);

        $result = [];
        foreach ($groups as $name => $items) {
            $result[] = ['name' => (string)$name, 'items' => $items];
        }

        foreach ($this->contentSources($siteId) as [$element, $ref]) {
            $items = $this->fieldItems($element, $ref, $siteId);
            if ($items) {
                $result[] = [
                    'name' => $element instanceof GlobalSet ? Craft::t('site', $element->name) : $element->getUiLabel(),
                    'items' => $items,
                ];
            }
        }

        return $result;
    }

    /**
     * Returns the global sets and Single entries chosen in the plugin settings.
     *
     * @return array<int,array{ElementInterface,string}>
     */
    private function contentSources(int $siteId): array
    {
        $settings = Plugin::getInstance()->getSettings();
        $sources = [];

        foreach (Craft::$app->getGlobals()->getAllSets() as $globalSet) {
            if (in_array($globalSet->uid, $settings->globalSets, true)) {
                $localized = GlobalSet::find()->id($globalSet->id)->siteId($siteId)->one();
                if ($localized) {
                    $sources[] = [$localized, "globalset:$localized->handle"];
                }
            }
        }

        foreach ($settings->singles as $uid) {
            $section = Craft::$app->getEntries()->getSectionByUid($uid);
            $entry = $section ? Entry::find()->sectionId($section->id)->siteId($siteId)->status(null)->one() : null;
            if ($entry) {
                $sources[] = [$entry, "entry:$entry->id"];
            }
        }

        return $sources;
    }

    /**
     * Returns the field handles that editors can insert from the chosen global sets and Singles, indexed by the start of
     * their reference tag, e.g. `globalset:company`.
     *
     * @return array<string,string[]>
     */
    public function contentFields(): array
    {
        if ($this->contentFields !== null) {
            return $this->contentFields;
        }

        $this->contentFields = [];

        foreach ($this->contentSources(Craft::$app->getSites()->getPrimarySite()->id) as [$element, $ref]) {
            $fields = array_filter($element->getFieldLayout()?->getCustomFields() ?? [], $this->isSupported(...));
            $this->contentFields[$ref] = array_values(array_map(fn(FieldInterface $field) => $field->handle, $fields));
        }

        return $this->contentFields;
    }

    private function fieldItems(ElementInterface $element, string $ref, int $siteId): array
    {
        $items = [];

        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            if (!$this->isSupported($field) || (string)$element->getFieldValue($field->handle) === '') {
                continue;
            }

            $token = sprintf('{%s:%s}', $ref, $field->handle);
            $items[] = [
                'id' => null,
                'label' => Craft::t('site', $field->name),
                'token' => $token,
                'linkToken' => null,
                'preview' => $this->truncate(Tokens::htmlToText(Craft::$app->getElements()->parseRefs($token, $siteId))),
                'editable' => false,
            ];
        }

        return $items;
    }

    private function isSupported(FieldInterface $field): bool
    {
        foreach (self::FIELD_TYPES as $type) {
            if ($field instanceof $type) {
                return true;
            }
        }

        return false;
    }

    private function truncate(string $text): string
    {
        return StringHelper::truncate(StringHelper::collapseWhitespace($text), 80);
    }
}
