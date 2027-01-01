<?php

namespace smallhinge\evergreen\helpers;

use craft\i18n\Locale;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use smallhinge\evergreen\enums\DateFormat;
use smallhinge\evergreen\enums\VariableType;

/**
 * Turns a stored value into the plain text that visitors see.
 */
class ValueFormatter
{
    public static function format(
        VariableType $type,
        ?string $value,
        Locale $locale,
        string $timeZone,
        ?int $decimals = null,
        DateFormat $dateFormat = DateFormat::Long,
        string $prefix = '',
        string $suffix = '',
        ?DateTimeInterface $now = null,
    ): string {
        $tz = new DateTimeZone($timeZone);
        $today = $now ? DateTimeImmutable::createFromInterface($now) : new DateTimeImmutable('now');
        $today = $today->setTimezone($tz);

        $text = match ($type) {
            VariableType::Text => (string)$value,
            VariableType::Number => self::number($value, $locale, $decimals),
            VariableType::Date => self::date(self::parseDate($value, $tz), $dateFormat, $locale, $timeZone),
            VariableType::YearsSince => self::yearsSince(self::parseDate($value, $tz), $today),
            VariableType::Today => self::date($today, $dateFormat, $locale, $timeZone),
        };

        return $text === '' ? '' : $prefix . $text . $suffix;
    }

    public static function parseDate(?string $value, DateTimeZone $tz): ?DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        return DateTimeImmutable::createFromFormat('!Y-m-d', $value, $tz) ?: null;
    }

    private static function number(?string $value, Locale $locale, ?int $decimals): string
    {
        if ($value === null || !is_numeric($value)) {
            return '';
        }

        // Keep the decimals that were typed in, unless told otherwise
        $decimals ??= strlen(explode('.', $value)[1] ?? '');

        // The locale formatter rounds halves to the nearest even digit, which isn’t what people expect of prices
        $rounded = number_format(round((float)$value, $decimals), $decimals, '.', '');

        return $locale->getFormatter()->asDecimal($rounded, $decimals);
    }

    private static function date(?DateTimeImmutable $date, DateFormat $format, Locale $locale, string $timeZone): string
    {
        if (!$date) {
            return '';
        }

        $formatter = $locale->getFormatter();
        $formatter->timeZone = $timeZone;

        return $formatter->asDate(DateTime::createFromImmutable($date), $format->pattern());
    }

    private static function yearsSince(?DateTimeImmutable $date, DateTimeImmutable $today): string
    {
        if (!$date) {
            return '';
        }

        return $date > $today ? '0' : (string)$date->diff($today)->y;
    }
}
