<?php

namespace smallhinge\evergreen\enums;

use Craft;

enum DateFormat: string
{
    case Short = 'short';
    case Medium = 'medium';
    case Long = 'long';
    case MonthYear = 'monthYear';
    case Year = 'year';

    public function label(): string
    {
        return match ($this) {
            self::Short => Craft::t('evergreen-variables', 'Short'),
            self::Medium => Craft::t('evergreen-variables', 'Medium'),
            self::Long => Craft::t('evergreen-variables', 'Long'),
            self::MonthYear => Craft::t('evergreen-variables', 'Month and year'),
            self::Year => Craft::t('evergreen-variables', 'Year only'),
        };
    }

    /**
     * Returns the format in the form Craft’s formatter expects it.
     */
    public function pattern(): string
    {
        return match ($this) {
            self::MonthYear => 'LLLL y',
            self::Year => 'y',
            default => $this->value,
        };
    }
}
