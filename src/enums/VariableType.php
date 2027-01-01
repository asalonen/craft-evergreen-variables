<?php

namespace smallhinge\evergreen\enums;

use Craft;

enum VariableType: string
{
    case Text = 'text';
    case Number = 'number';
    case Date = 'date';
    case YearsSince = 'yearsSince';
    case Today = 'today';

    public function label(): string
    {
        return match ($this) {
            self::Text => Craft::t('evergreen-variables', 'Text'),
            self::Number => Craft::t('evergreen-variables', 'Number'),
            self::Date => Craft::t('evergreen-variables', 'Date'),
            self::YearsSince => Craft::t('evergreen-variables', 'Years since a date'),
            self::Today => Craft::t('evergreen-variables', 'Today’s date'),
        };
    }

    public function usesDate(): bool
    {
        return $this === self::Date || $this === self::YearsSince;
    }
}
