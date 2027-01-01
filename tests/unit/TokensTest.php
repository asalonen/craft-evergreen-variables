<?php

namespace smallhinge\evergreentests\unit;

use smallhinge\evergreen\helpers\Tokens;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TokensTest extends TestCase
{
    public function testFindRefs(): void
    {
        $content = '<p>{var:price:value} {var:price@2:value} {var:phone} {var:12:link||call us} {entry:1:title} {variable:x} {var:}</p>';
        self::assertSame(['price', 'phone', '12'], Tokens::findRefs($content));
        self::assertSame([], Tokens::findRefs('no tokens'));
    }

    public function testFindRefsInJson(): void
    {
        $json = json_encode(['a' => '<p>"{var:my_price:value||"n/a"}"</p>']);
        self::assertSame(['my_price'], Tokens::findRefs($json));
    }

    public function testReplaceOnlyTouchesTheGivenVariables(): void
    {
        $result = Tokens::replace('{var:a:value} {var:ab:value} {var:a@3:link}', ['a'], fn(string $token) => "[$token]");
        self::assertSame('[{var:a:value}] {var:ab:value} [{var:a@3:link}]', $result);
    }

    public function testNormalize(): void
    {
        self::assertSame(
            '{var:a:value} {var:a@de:value||x} {var:a:link} {entry:1}',
            Tokens::normalize('{var:a} {var:a@de||x} {var:a:link} {entry:1}'),
        );
    }

    public static function urls(): array
    {
        return [
            ['https://example.com', true],
            ['tel:+358101234', true],
            ['mailto:a@example.com', true],
            ['/contact', true],
            ['#prices', true],
            ['javascript:alert(1)', false],
            [' JavaScript:alert(1)', false],
            ["java\nscript:alert(1)", false],
            ['data:text/html,x', false],
            ['example.com', false],
        ];
    }

    #[DataProvider('urls')]
    public function testIsAllowedUrl(string $url, bool $allowed): void
    {
        self::assertSame($allowed, Tokens::isAllowedUrl($url));
    }

    public function testHtmlToText(): void
    {
        self::assertSame("A & B\nC", Tokens::htmlToText('<a href="#">A &amp; B</a><br />' . "\n" . 'C'));
    }
}
