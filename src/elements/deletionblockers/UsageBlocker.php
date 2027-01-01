<?php

namespace smallhinge\evergreen\elements\deletionblockers;

use Craft;
use craft\elements\deletionblockers\BaseDeletionBlocker;
use craft\helpers\Html;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\Plugin;

/**
 * Warns before deleting variables that content still uses.
 */
class UsageBlocker extends BaseDeletionBlocker
{
    private int $count = 0;

    public function init(): void
    {
        parent::init();

        /** @var Variable $variable */
        foreach ($this->elements as $variable) {
            $this->count += Plugin::getInstance()->usage->count((string)$variable->handle);
        }
    }

    public function isActive(): bool
    {
        return $this->count > 0;
    }

    public function getSummary(): string
    {
        return Craft::t('evergreen-variables', '{numVariables, plural, =1{The variable is} other{The variables are}} used in {count, plural, =1{# place} other{# places}}.', [
            'numVariables' => $this->elements->count(),
            'count' => $this->count,
        ]);
    }

    public function getActions(): array
    {
        return [
            [
                'icon' => 'swap',
                'label' => Craft::t('evergreen-variables', 'Replace with the current text'),
                // A callback rather than an `action`, so that a failure is shown to the user
                'callback' => Html::jsWithVars(fn($elementIds) => <<<JS
const buttons = $(blocker.buttons).map((i, button) => $(button).get());
buttons.addClass('disabled');
buttons.first().addClass('loading');
Craft.sendActionRequest('POST', 'evergreen-variables/variables/flatten', {data: {elementIds: $elementIds}})
  .then(({data}) => resolve(data.message))
  .catch((e) => {
    Craft.cp.displayError(e?.response?.data?.message);
    buttons.removeClass('disabled');
    reject();
  })
  .finally(() => buttons.removeClass('loading'));
JS, [$this->elements->ids()->all()]),
            ],
            [
                'icon' => 'xmark',
                'label' => Craft::t('evergreen-variables', 'Leave the tokens, which visitors will see'),
                'callback' => Html::jsWithVars(fn($message) => "resolve($message);", [
                    Craft::t('evergreen-variables', 'Visitors will see the raw tokens, such as {token}.', [
                        'token' => $this->elements->first()->getToken(),
                    ]),
                ]),
                'destructive' => true,
            ],
        ];
    }
}
