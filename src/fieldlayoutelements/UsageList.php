<?php

namespace smallhinge\evergreen\fieldlayoutelements;

use Craft;
use craft\base\ElementInterface;
use craft\fieldlayoutelements\BaseUiElement;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\Plugin;

/**
 * Lists the content that mentions a variable.
 */
class UsageList extends BaseUiElement
{
    protected function selectorLabel(): string
    {
        return Craft::t('evergreen-variables', 'Used in');
    }

    public function formHtml(?ElementInterface $element = null, bool $static = false): ?string
    {
        if (!$element instanceof Variable || !$element->id || !$element->handle) {
            return null;
        }

        $usage = Plugin::getInstance()->usage;

        return Craft::$app->getView()->renderTemplate('evergreen-variables/_usage.twig', [
            'count' => $usage->count($element->handle),
            'elements' => $usage->elements($element->handle, 50),
        ]);
    }
}
