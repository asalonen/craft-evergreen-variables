<?php

namespace smallhinge\evergreen\web\twig;

use craft\helpers\Db;
use smallhinge\evergreen\elements\db\VariableQuery;
use smallhinge\evergreen\elements\Variable;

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
        $query = Variable::find()->handle(Db::escapeParam($handle));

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
