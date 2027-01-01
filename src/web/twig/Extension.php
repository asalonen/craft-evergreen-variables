<?php

namespace smallhinge\evergreen\web\twig;

use craft\htmlfield\HtmlFieldData;
use smallhinge\evergreen\helpers\Tokens;
use Twig\Extension\AbstractExtension;
use Twig\Markup;
use Twig\TwigFilter;

class Extension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('variables', $this->variables(...), ['is_safe' => ['html']]),
            new TwigFilter('variablesText', $this->variablesText(...)),
        ];
    }

    /**
     * Resolves variables in plain text for output in HTML. The rest of the text gets encoded.
     */
    public function variables(mixed $text, ?int $siteId = null): string
    {
        // Rich text fields have already resolved theirs
        if ($text instanceof HtmlFieldData || $text instanceof Markup) {
            return (string)$text;
        }

        return Tokens::renderHtml((string)$text, $siteId);
    }

    /**
     * Resolves variables in plain text, for use outside of HTML (emails, JSON, meta tags).
     */
    public function variablesText(mixed $text, ?int $siteId = null): string
    {
        return Tokens::renderText((string)$text, $siteId);
    }
}
