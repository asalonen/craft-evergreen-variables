<?php

namespace smallhinge\evergreen\helpers;

use Craft;
use craft\helpers\ArrayHelper;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\services\Elements;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\Plugin;

/**
 * Helpers for the reference tags that variables are stored as, e.g. `{var:phone:value}`.
 */
class Tokens
{
    public const REF_HANDLE = 'var';

    /** What tokens can output. These are HTML-encoded, unlike the other attributes of a variable. */
    private const ATTRIBUTES = ['value', 'link'];

    /** The `var` subset of Craft’s own pattern, [[\craft\services\Elements::REF_TAG_PATTERN]] */
    private const PATTERN = '/\{var:(?P<ref>\w+)(?:@(?P<site>[^:}|]+))?(?::(?P<attr>[^}| ]+))?(?: *\|\| *(?P<fallback>[^}]+))?\}/';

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
     * @param callable(string): ?string $callback The token is kept if this returns null
     */
    public static function replace(string $content, array $refs, callable $callback): string
    {
        return preg_replace_callback(
            self::PATTERN,
            fn(array $match) => in_array($match['ref'], $refs, true) ? ($callback($match[0]) ?? $match[0]) : $match[0],
            $content,
        );
    }

    /**
     * Returns the variable that a token points to, and whether it should be linked. Returns null if there’s no such
     * variable, or if the token asks for something else than its value.
     *
     * @return array{Variable,bool}|null
     */
    public static function resolve(string $token, int $siteId): ?array
    {
        if (!preg_match(self::PATTERN, $token, $match, PREG_UNMATCHED_AS_NULL)) {
            return null;
        }

        $attribute = $match['attr'] ?? 'value';
        if (!in_array($attribute, self::ATTRIBUTES, true)) {
            return null;
        }

        if ($match['site'] !== null) {
            $sites = Craft::$app->getSites();
            $site = match (true) {
                ctype_digit($match['site']) => $sites->getSiteById((int)$match['site']),
                StringHelper::isUUID($match['site']) => ArrayHelper::firstWhere($sites->getAllSites(), 'uid', $match['site']),
                default => $sites->getSiteByHandle($match['site']),
            };
            if (!$site) {
                return null;
            }
            $siteId = $site->id;
        }

        $variable = Variable::findByRef($match['ref'], $siteId);
        return $variable ? [$variable, $attribute === 'link'] : null;
    }

    /**
     * Resolves the tokens inside a variable’s own text.
     *
     * Craft would do this too, but without knowing the site, and older versions don’t notice variables that mention
     * each other.
     */
    public static function resolveNested(string $text, int $siteId): string
    {
        return preg_replace_callback(self::PATTERN, function(array $match) use ($siteId) {
            $resolved = self::resolve($match[0], $siteId);
            return $resolved ? $resolved[0]->getPlainText() : ($match['fallback'] ?? $match[0]);
        }, $text, flags: PREG_UNMATCHED_AS_NULL);
    }

    /**
     * Returns whether Craft would replace some part of a text with something else.
     */
    public static function hasReferenceTags(string $text): bool
    {
        preg_match_all(Elements::REF_TAG_PATTERN, $text, $matches);

        foreach ($matches['elementType'] as $type) {
            if (Craft::$app->getElements()->getElementTypeByRefHandle($type) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keeps Craft from treating curly braces in HTML as reference tags.
     */
    public static function escapeBraces(string $html): string
    {
        return str_replace('{', '&#123;', $html);
    }

    /**
     * Adds the `value` attribute to tokens typed without one (`{var:phone}`).
     */
    public static function normalize(string $content): string
    {
        return preg_replace('/\{var:(\w+(?:@[^:}|]+?)?)( *\|\|[^}]*)?\}/', '{var:$1:value$2}', $content);
    }

    /**
     * Resolves the tokens in plain text. Everything else in the text gets HTML-encoded.
     *
     * Only variables and the global sets and Singles chosen in the plugin settings are resolved. The text may come from
     * visitors, so it must not be able to get at other elements.
     */
    public static function renderHtml(string $text, ?int $siteId = null): string
    {
        $html = self::normalize(Html::encode($text));

        if (!str_contains($html, '{')) {
            return $html;
        }

        $html = preg_replace_callback(
            Elements::REF_TAG_PATTERN,
            fn(array $match) => self::isAllowed($match['elementType'], $match['ref'], $match['attr'] ?? '')
                ? $match[0]
                : self::escapeBraces($match[0]),
            $html,
        );

        // Line breaks are treated like the ones in the text around the variable, so `|variables|nl2br` works for both
        return str_replace("<br />\n", "\n", Craft::$app->getElements()->parseRefs($html, $siteId));
    }

    private static function isAllowed(string $type, string $ref, string $attribute): bool
    {
        if ($type === self::REF_HANDLE) {
            return in_array($attribute, self::ATTRIBUTES, true);
        }

        return in_array($attribute, Plugin::getInstance()->picker->contentFields()["$type:$ref"] ?? [], true);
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
        $html = preg_replace('/<br\s*\/?>(\r\n|\r|\n)?/i', "\n", $html);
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
