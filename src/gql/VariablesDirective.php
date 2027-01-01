<?php

namespace smallhinge\evergreen\gql;

use craft\base\ElementInterface;
use craft\gql\base\Directive;
use craft\gql\GqlEntityRegistry;
use GraphQL\Language\DirectiveLocation;
use GraphQL\Type\Definition\Directive as GqlDirective;
use GraphQL\Type\Definition\FieldArgument;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use smallhinge\evergreen\helpers\Tokens;

/**
 * Resolves the variables in Plain Text fields. Unlike Craft’s `@parseRefs`, this uses the site of the queried element.
 */
class VariablesDirective extends Directive
{
    public static function create(): GqlDirective
    {
        return GqlEntityRegistry::getOrCreate(static::name(), fn() => new self([
            'name' => static::name(),
            'locations' => [DirectiveLocation::FIELD],
            'description' => 'Resolves the variables in plain text.',
            'args' => [
                new FieldArgument([
                    'name' => 'html',
                    'type' => Type::boolean(),
                    'defaultValue' => false,
                    'description' => 'Whether to return HTML, with the text encoded and the links in place.',
                ]),
            ],
        ]));
    }

    public static function name(): string
    {
        return 'variables';
    }

    public static function apply(mixed $source, mixed $value, array $arguments, ResolveInfo $resolveInfo): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        $siteId = $source instanceof ElementInterface ? $source->siteId : null;

        return ($arguments['html'] ?? false) ? Tokens::renderHtml($value, $siteId) : Tokens::renderText($value, $siteId);
    }
}
