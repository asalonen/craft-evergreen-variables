<?php

namespace smallhinge\evergreentests\unit;

use craft\i18n\Locale;
use DateTimeImmutable;
use smallhinge\evergreen\enums\DateFormat;
use smallhinge\evergreen\enums\VariableType;
use smallhinge\evergreen\helpers\ValueFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ValueFormatterTest extends TestCase
{
    public static function numbers(): array
    {
        return [
            'typed decimals are kept' => ['3.50', 'en-US', null, '3.50'],
            'grouping' => ['1234567', 'en-US', null, '1,234,567'],
            'German separators' => ['1234.5', 'de-DE', null, '1.234,5'],
            'rounded' => ['2.345', 'en-US', 2, '2.35'],
            'rounded up to the next digit' => ['-9.995', 'en-US', 2, '-10.00'],
            'rounded to nothing' => ['-0.4', 'en-US', 0, '0'],
            'rounded to an integer' => ['0.5', 'en-US', 0, '1'],
            'more digits than a float holds' => ['99999999999999.99', 'en-US', null, '99,999,999,999,999.99'],
            'long integer' => ['-9007199254740993', 'de-DE', null, '-9.007.199.254.740.993'],
            'long integer, German separators' => ['1234567890123456', 'de-DE', null, '1.234.567.890.123.456'],
            'many decimals' => ['0.12345678901234567', 'de-DE', null, '0,12345678901234567'],
            'padded' => ['5', 'en-US', 2, '5.00'],
            'negative' => ['-4', 'en-US', null, '-4'],
            'not a number' => ['abc', 'en-US', null, ''],
            'empty' => [null, 'en-US', null, ''],
        ];
    }

    #[DataProvider('numbers')]
    public function testNumber(?string $value, string $locale, ?int $decimals, string $expected): void
    {
        self::assertSame($expected, $this->format(VariableType::Number, $value, $locale, decimals: $decimals));
    }

    public static function dates(): array
    {
        return [
            ['en-US', DateFormat::Long, 'June 30, 2027'],
            ['de-DE', DateFormat::Long, '30. Juni 2027'],
            ['en-US', DateFormat::Year, '2027'],
            ['en-US', DateFormat::MonthYear, 'June 2027'],
            ['de-DE', DateFormat::MonthYear, 'Juni 2027'],
            ['en-US', DateFormat::Short, '6/30/2027'],
        ];
    }

    #[DataProvider('dates')]
    public function testDate(string $locale, DateFormat $format, string $expected): void
    {
        self::assertSame($expected, $this->format(VariableType::Date, '2027-06-30', $locale, dateFormat: $format));
    }

    public function testDateDoesNotShiftBetweenTimeZones(): void
    {
        foreach (['Pacific/Kiritimati', 'America/Los_Angeles', 'UTC'] as $timeZone) {
            self::assertSame('June 30, 2027', $this->format(VariableType::Date, '2027-06-30', timeZone: $timeZone), $timeZone);
        }
    }

    public function testTodayUsesTheSiteTimeZone(): void
    {
        $now = new DateTimeImmutable('2026-12-31 23:30:00 UTC');
        self::assertSame('2026', $this->format(VariableType::Today, null, dateFormat: DateFormat::Year, now: $now));
        self::assertSame('2027', $this->format(VariableType::Today, null, dateFormat: DateFormat::Year, timeZone: 'Europe/Helsinki', now: $now));
    }

    public function testYearsSince(): void
    {
        $now = new DateTimeImmutable('2027-04-01 00:00:00 UTC');
        self::assertSame('29', $this->format(VariableType::YearsSince, '1998-04-01', now: $now));
        self::assertSame('28', $this->format(VariableType::YearsSince, '1998-04-02', now: $now));
        self::assertSame('0', $this->format(VariableType::YearsSince, '2030-01-01', now: $now));
        self::assertSame('', $this->format(VariableType::YearsSince, 'nonsense', now: $now));
    }

    public function testPrefixAndSuffixOnlySurroundAValue(): void
    {
        self::assertSame('$5 each', $this->format(VariableType::Number, '5', prefix: '$', suffix: ' each'));
        self::assertSame('', $this->format(VariableType::Number, null, prefix: '$', suffix: ' each'));
        self::assertSame('0%', $this->format(VariableType::Number, '0', suffix: '%'));
    }

    private function format(VariableType $type, ?string $value, string $locale = 'en-US', string $timeZone = 'UTC', mixed ...$options): string
    {
        return ValueFormatter::format($type, $value, new Locale($locale), $timeZone, ...$options);
    }
}
