<?php

namespace smallhinge\evergreen\services;

use Craft;
use craft\base\ElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use craft\htmlfield\HtmlFieldData;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\helpers\Tokens;
use smallhinge\evergreen\migrations\Install;
use smallhinge\evergreen\Plugin;
use RuntimeException;
use Throwable;
use yii\base\Component;

/**
 * Replaces tokens in content with the variable’s current value, so that the variable can be safely removed.
 */
class Flattener extends Component
{
    /** @var array<string,string|null> */
    private array $resolved = [];

    /** @var string[] */
    private array $separated = [];

    /**
     * @param Variable[] $variables
     * @param User|null $user Only update the content that this user can edit
     * @return array{replaced:int,failed:int,separated:string[]} The number of elements (per site) that were updated, and
     * that still mention the variables, and the names of other variables that now have a different value on each site
     */
    public function flatten(array $variables, ?User $user = null): array
    {
        $refs = [];
        foreach ($variables as $variable) {
            $refs[] = (string)$variable->handle;
            $refs[] = (string)$variable->id;
        }
        $refs = array_values(array_unique($refs));

        $this->resolved = [];
        $this->separated = [];
        $usage = Plugin::getInstance()->usage;
        $replaced = 0;

        foreach ($usage->places($refs) as $place) {
            try {
                if ($this->flattenElement($place['elementId'], $place['siteId'], $place['type'], $refs, $user)) {
                    $replaced++;
                }
            } catch (Throwable $e) {
                Craft::error("Couldn’t replace variables in element {$place['elementId']}: {$e->getMessage()}", __METHOD__);
            }
        }

        $failed = $this->flattenVariables($refs);
        $usage->reset();

        return [
            'replaced' => $replaced,
            'failed' => $failed + count($usage->places($refs)),
            'separated' => $this->separated,
        ];
    }

    /**
     * @param class-string<ElementInterface> $elementType
     * @param string[] $refs
     */
    private function flattenElement(int $elementId, int $siteId, string $elementType, array $refs, ?User $user): bool
    {
        $elements = Craft::$app->getElements();
        $element = $elementType::find()
            ->id($elementId)
            ->siteId($siteId)
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->one();

        if (!$element || ($user && !$elements->canSave($element, $user))) {
            return false;
        }

        $changed = false;
        $toHtml = fn(string $token) => $this->resolve($token, $siteId);
        $toText = fn(string $token) => $this->resolveText($token, $siteId);

        if ($element->title) {
            $title = Tokens::replace($element->title, $refs, $toText);
            if ($title !== $element->title) {
                if (mb_strlen($title) > 255) {
                    throw new RuntimeException('The title would be too long.');
                }
                $element->title = $title;
                $changed = true;
            }
        }

        foreach ($element->getFieldLayout()?->getCustomFields() ?? [] as $field) {
            $value = $element->getFieldValue($field->handle);

            if ($value instanceof HtmlFieldData) {
                $old = $value->getRawContent();
                $new = Tokens::replace($old, $refs, $toHtml);
            } elseif (is_string($value)) {
                $old = $value;
                $new = Tokens::replace($old, $refs, $toText);
            } else {
                continue;
            }

            if ($new !== $old) {
                $element->setFieldValue($field->handle, $new);
                $changed = true;
            }
        }

        if (!$changed) {
            return false;
        }

        // Each site is handled on its own, because the value may differ between them
        $save = fn() => $elements->saveElement($element, false, false);
        return $element->getIsCanonical() ? $save() : $this->withoutTrackingChanges($element, $save);
    }

    /**
     * Saves a draft without marking anything as changed by its author. Otherwise, applying the draft later would
     * overwrite newer content with what the draft happened to contain.
     */
    private function withoutTrackingChanges(ElementInterface $element, callable $save): bool
    {
        $condition = ['elementId' => $element->id, 'siteId' => $element->siteId];
        $fields = (new Query())->select(['layoutElementUid'])->from([Table::CHANGEDFIELDS])->where($condition)->column();
        $attributes = (new Query())->select(['attribute'])->from([Table::CHANGEDATTRIBUTES])->where($condition)->column();

        $success = $save();

        Db::delete(Table::CHANGEDFIELDS, ['and', $condition, ['not', ['layoutElementUid' => $fields]]]);
        Db::delete(Table::CHANGEDATTRIBUTES, ['and', $condition, ['not', ['attribute' => $attributes]]]);

        return $success;
    }

    /**
     * Variables can mention other variables.
     *
     * @param string[] $refs
     * @return int The number of variables that couldn’t be updated
     */
    private function flattenVariables(array $refs): int
    {
        $failed = 0;
        $variables = [];
        foreach (Variable::find()->site('*')->status(null)->all() as $variable) {
            $variables[$variable->id][] = $variable;
        }

        foreach ($variables as $id => $localized) {
            $updates = [];
            $changed = false;
            $incomplete = false;

            foreach ($localized as $variable) {
                $old = ['prefix' => $variable->prefix, 'rawValue' => $variable->rawValue, 'suffix' => $variable->suffix];
                $new = array_map(
                    fn(?string $text) => $text === null
                        ? null
                        : Tokens::replace($text, $refs, fn(string $token) => $this->resolveText($token, $variable->siteId)),
                    $old,
                );
                $changed = $changed || $new !== $old;
                $incomplete = $incomplete || array_intersect(Tokens::findRefs(implode(' ', $new)), $refs);
                $updates[$variable->siteId] = $new;
            }

            if ($incomplete) {
                $failed++;
            }

            if (!$changed) {
                continue;
            }

            foreach ($updates as $update) {
                if (max(mb_strlen((string)$update['prefix']), mb_strlen((string)$update['suffix'])) > 255) {
                    $failed++;
                    continue 2;
                }
            }

            // These are written directly, because saving the element would copy one site’s text to the others
            foreach ($updates as $siteId => $update) {
                Db::update(Install::VALUES, $update, ['variableId' => $id, 'siteId' => $siteId]);
            }
            if (!$localized[0]->perSite && count(array_unique($updates, SORT_REGULAR)) > 1) {
                $this->separated[] = (string)$localized[0]->title;
                Db::update(Install::VARIABLES, ['perSite' => true], ['id' => $id]);
            }
            Craft::$app->getElements()->invalidateCachesForElement($localized[0]);
        }

        return $failed;
    }

    /**
     * Returns the HTML for a token, or null if it can’t be replaced.
     */
    private function resolve(string $token, int $siteId): ?string
    {
        $key = "$siteId:$token";

        if (!array_key_exists($key, $this->resolved)) {
            $resolved = Tokens::resolve($token, $siteId);
            // A value such as “{user:1:email}” is only text in a variable, but would come alive in the content
            $this->resolved[$key] = $resolved && !Tokens::hasReferenceTags($resolved[0]->getPlainText())
                ? (string)($resolved[1] ? $resolved[0]->getLink() : $resolved[0]->getValue())
                : null;
        }

        return $this->resolved[$key];
    }

    private function resolveText(string $token, int $siteId): ?string
    {
        $html = $this->resolve($token, $siteId);
        return $html === null ? null : Tokens::htmlToText($html);
    }
}
