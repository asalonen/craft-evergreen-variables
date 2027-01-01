<?php

namespace halfpage\evergreen\services;

use Craft;
use craft\base\ElementInterface;
use craft\htmlfield\HtmlFieldData;
use halfpage\evergreen\elements\Variable;
use halfpage\evergreen\helpers\Tokens;
use halfpage\evergreen\Plugin;
use Throwable;
use yii\base\Component;

/**
 * Replaces tokens in content with the variable’s current value, so that the variable can be safely removed.
 */
class Flattener extends Component
{
    /**
     * @param Variable[] $variables
     * @return array{replaced:int,failed:int} The number of elements (per site) that were updated, and that still
     * mention the variables
     */
    public function flatten(array $variables): array
    {
        $refs = [];
        foreach ($variables as $variable) {
            $refs[] = (string)$variable->handle;
            $refs[] = (string)$variable->id;
        }
        $refs = array_values(array_unique($refs));

        $usage = Plugin::getInstance()->usage;
        $replaced = 0;

        foreach ($usage->places($refs, true) as $place) {
            try {
                if ($this->flattenElement($place['elementId'], $place['siteId'], $place['type'], $refs)) {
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
            'failed' => $failed + count($usage->places($refs, true)),
        ];
    }

    /**
     * @param class-string<ElementInterface> $elementType
     * @param string[] $refs
     */
    private function flattenElement(int $elementId, int $siteId, string $elementType, array $refs): bool
    {
        $element = $elementType::find()
            ->id($elementId)
            ->siteId($siteId)
            ->status(null)
            ->drafts(null)
            ->provisionalDrafts(null)
            ->one();

        if (!$element) {
            return false;
        }

        $changed = false;
        $toHtml = fn(string $token) => Craft::$app->getElements()->parseRefs($token, $siteId);
        $toText = fn(string $token) => Tokens::htmlToText($toHtml($token));

        if ($element->title) {
            $title = Tokens::replace($element->title, $refs, $toText);
            if ($title !== $element->title) {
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

        // Each site is handled on its own, because the value may differ between them
        return $changed && Craft::$app->getElements()->saveElement($element, false, false);
    }

    /**
     * @param string[] $refs
     * @return int The number of variables that couldn’t be updated
     */
    private function flattenVariables(array $refs): int
    {
        $failed = 0;

        foreach (Variable::find()->site('*')->status(null)->all() as $variable) {
            $value = Tokens::replace(
                (string)$variable->rawValue,
                $refs,
                fn(string $token) => Tokens::htmlToText(Craft::$app->getElements()->parseRefs($token, $variable->siteId)),
            );

            if ($value !== (string)$variable->rawValue) {
                $variable->rawValue = $value;
                if (!Craft::$app->getElements()->saveElement($variable, false, false)) {
                    $failed++;
                }
            }
        }

        return $failed;
    }
}
