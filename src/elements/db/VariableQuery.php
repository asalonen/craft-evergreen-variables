<?php

namespace smallhinge\evergreen\elements\db;

use craft\elements\db\ElementQuery;
use craft\helpers\Db;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\migrations\Install;

/**
 * @method Variable|array|null one($db = null)
 * @method Variable[]|array[] all($db = null)
 * @extends ElementQuery<int,Variable>
 */
class VariableQuery extends ElementQuery
{
    protected array $defaultOrderBy = ['elements_sites.title' => SORT_ASC];

    public mixed $handle = null;
    public mixed $groupName = null;
    public mixed $variableType = null;

    public function handle(mixed $value): static
    {
        $this->handle = $value;
        return $this;
    }

    public function groupName(mixed $value): static
    {
        $this->groupName = $value;
        return $this;
    }

    public function variableType(mixed $value): static
    {
        $this->variableType = $value;
        return $this;
    }

    protected function beforePrepare(): bool
    {
        if (!parent::beforePrepare()) {
            return false;
        }

        $this->joinElementTable(Install::VARIABLES);

        $this->query->addSelect([
            'evergreen_variables.handle',
            'evergreen_variables.groupName',
            'evergreen_variables.type AS variableType',
            'evergreen_variables.decimals',
            'evergreen_variables.dateFormat',
            'evergreen_variables.perSite',
            'evergreen_values.rawValue',
            'evergreen_values.prefix',
            'evergreen_values.suffix',
            'evergreen_values.linkUrl',
        ]);

        foreach (['handle' => 'handle', 'ref' => 'handle', 'groupName' => 'groupName', 'variableType' => 'type'] as $param => $column) {
            // A blank handle must not match everything
            if ($column === 'handle' && $this->$param === '') {
                return false;
            }
            if ($this->$param) {
                $this->subQuery->andWhere(Db::parseParam("evergreen_variables.$column", $this->$param));
            }
        }

        return true;
    }

    protected function afterPrepare(): bool
    {
        // The values are stored per site, so this join depends on the one Craft has just added
        $this->query->leftJoin(
            ['evergreen_values' => Install::VALUES],
            '[[evergreen_values.variableId]] = [[elements.id]] and [[evergreen_values.siteId]] = [[elements_sites.siteId]]',
        );

        return parent::afterPrepare();
    }
}
