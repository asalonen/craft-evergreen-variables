<?php

namespace halfpage\evergreen\web\twig;

use halfpage\evergreen\elements\db\VariableQuery;
use halfpage\evergreen\elements\Variable;

/**
 * Available in templates as `craft.evergreen`.
 */
class EvergreenVariable
{
    /**
     * Returns a variable by its handle, or null if there isn’t one.
     */
    public function get(string $handle, ?int $siteId = null): ?Variable
    {
        $query = Variable::find()->handle($handle);

        if ($siteId !== null) {
            $query->siteId($siteId);
        }

        return $query->one();
    }

    public function variables(): VariableQuery
    {
        return Variable::find();
    }
}
