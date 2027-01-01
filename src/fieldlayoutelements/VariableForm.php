<?php

namespace smallhinge\evergreen\fieldlayoutelements;

use Craft;
use craft\base\ElementInterface;
use craft\fieldlayoutelements\BaseUiElement;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\enums\DateFormat;
use smallhinge\evergreen\enums\VariableType;
use smallhinge\evergreen\helpers\ValueFormatter;

/**
 * The part of the variable edit form that depends on the variable’s type.
 */
class VariableForm extends BaseUiElement
{
    protected function selectorLabel(): string
    {
        return Variable::displayName();
    }

    public function formHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        if (!$element instanceof Variable) {
            return null;
        }

        $type = $element->getType();
        $number = $element->rawValue;
        if ($type === VariableType::Number && is_numeric($number)) {
            // Show the number the way the user types it, without grouping or rounding
            $decimal = Craft::$app->getFormattingLocale()->getNumberSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL);
            $number = str_replace('.', $decimal, $number);
        }

        return Craft::$app->getView()->renderTemplate('evergreen-variables/_form.twig', [
            'variable' => $element,
            'static' => $static,
            'type' => $type->value,
            'typeOptions' => array_map(fn(VariableType $case) => [
                'label' => $case->label(),
                'value' => $case->value,
            ], VariableType::cases()),
            'dateFormatOptions' => array_map(fn(DateFormat $case) => [
                'label' => sprintf('%s (%s)', $case->label(), $this->sampleDate($case, $element)),
                'value' => $case->value,
            ], DateFormat::cases()),
            'text' => $type === VariableType::Text ? $element->rawValue : null,
            'number' => $type === VariableType::Number ? $number : null,
            'date' => $type->usesDate()
                ? ValueFormatter::parseDate($element->rawValue, new \DateTimeZone(Craft::$app->getTimeZone()))
                : null,
            'groupNames' => Variable::groupNames(),
            'isMultiSite' => Craft::$app->getIsMultiSite(),
        ]);
    }

    private function sampleDate(DateFormat $format, Variable $variable): string
    {
        return ValueFormatter::format(
            VariableType::Today,
            null,
            Craft::$app->getI18n()->getLocaleById($variable->getSite()->language),
            Craft::$app->getTimeZone(),
            dateFormat: $format,
        );
    }
}
