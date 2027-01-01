<?php

namespace halfpage\evergreen\helpers;

use Craft;
use craft\helpers\Html;
use craft\helpers\StringHelper;

/**
 * Helpers for the reference tags that variables are stored as, e.g. `{var:phone:value}`.
 */
class Tokens
{
    public const REF_HANDLE = 'var';

    private const PATTERN = '/\{var:(?P<ref>\w+)(?:@(?P<site>[\w-]+))?(?:\:(?P<attr>\w+))?(?:\|\|[^}]*)?\}/';

    public static function make(string $handle, string $attribute = 'value'): string
    {
        return sprintf('{%s:%s:%s}', self::REF_HANDLE, $handle, $attribute);
    }

    /**
     * Returns the handles (or IDs) of all variables mentioned in a string.
     *
     * @return string[]
     */
    public static function findRefs(string $content): array
    {
        if (!str_contains($content, '{' . self::REF_HANDLE . ':')) {
            return [];
        }

        preg_match_all(self::PATTERN, $content, $matches);
        return array_values(array_unique($matches['ref']));
    }

    /**
     * Replaces the tokens of the given variables using a callback that gets the full token.
     *
     * @param string[] $refs Handles and/or IDs
     * @param callable(string): string $callback
     */
    public static function replace(string $content, array $refs, callable $callback): string
    {
        return preg_replace_callback(
            self::PATTERN,
            fn(array $match) => in_array($match['ref'], $refs, true) ? $callback($match[0]) : $match[0],
            $content,
        );
    }

    /**
     * Adds the `value` attribute to tokens typed without one (`{var:phone}`).
     */
    public static function normalize(string $content): string
    {
        return preg_replace('/\{var:(\w+(?:@[\w-]+)?)(\|\|[^}]*)?\}/', '{var:$1:value$2}', $content);
    }

    /**
     * Resolves the tokens in plain text. Everything else in the text gets HTML-encoded.
     */
    public static function renderHtml(string $text, ?int $siteId = null): string
    {
        return Craft::$app->getElements()->parseRefs(self::normalize(Html::encode($text)), $siteId);
    }

    /**
     * Resolves the tokens in plain text, and returns plain text.
     */
    public static function renderText(string $text, ?int $siteId = null): string
    {
        return self::htmlToText(self::renderHtml($text, $siteId));
    }

    public static function htmlToText(string $html): string
    {
        $html = preg_replace('/<br\s*\/?>\n?/i', "\n", $html);
        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Returns whether a link URL is safe to output.
     */
    public static function isAllowedUrl(string $url): bool
    {
        $url = StringHelper::trim($url);

        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url, $match)) {
            return in_array(strtolower($match[0]), ['http:', 'https:', 'mailto:', 'tel:', 'sms:'], true);
        }

        return (bool)preg_match('/^[\/#?]/', $url);
    }
}
