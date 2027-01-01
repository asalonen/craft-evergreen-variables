<?php

namespace smallhinge\evergreen\services;

use Craft;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\ArrayHelper;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\helpers\Tokens;
use smallhinge\evergreen\migrations\Install;
use yii\base\Component;

/**
 * Finds the content that mentions variables.
 */
class Usage extends Component
{
    /** @var array<string,array<int,class-string<ElementInterface>>>|null Element types indexed by variable handle and element ID */
    private ?array $map = null;

    /**
     * Returns how many elements mention a variable. An element and its drafts count as one, and revisions aren’t counted.
     */
    public function count(string $handle): int
    {
        return count($this->map()[$handle] ?? []);
    }

    /**
     * Returns the elements that mention a variable. Nested entries are listed as the page they belong to.
     *
     * @return ElementInterface[]
     */
    public function elements(string $handle, ?int $limit = null): array
    {
        $elements = [];

        foreach ($this->map()[$handle] ?? [] as $elementId => $elementType) {
            $element = Craft::$app->getElements()->getElementById($elementId, $elementType, '*', [
                'preferSites' => [Craft::$app->getSites()->getCurrentSite()->id],
            ]);

            if ($element instanceof NestedElementInterface) {
                $element = $element->getRootOwner();
            }

            if ($element) {
                $elements[$element->getCanonicalId()] = $element;
            }

            if ($limit && count($elements) >= $limit) {
                break;
            }
        }

        return array_values($elements);
    }

    /**
     * Returns the places (element ID and site ID) whose own content mentions any of the given variables, or any variable
     * at all, whether it exists or not.
     *
     * @param string[]|null $refs Variable handles and/or IDs
     * @return array<int,array{elementId:int,siteId:int,type:class-string<ElementInterface>}>
     */
    public function places(?array $refs = null): array
    {
        $places = [];

        foreach ($this->contentQuery()->each() as $row) {
            $found = Tokens::findRefs($row['title'] . ' ' . $row['content']);
            if ($refs === null ? $found : array_intersect($found, $refs)) {
                $places[] = [
                    'elementId' => (int)$row['elementId'],
                    'siteId' => (int)$row['siteId'],
                    'type' => $row['type'],
                ];
            }
        }

        return $places;
    }

    public function reset(): void
    {
        $this->map = null;
    }

    private function map(): array
    {
        if ($this->map !== null) {
            return $this->map;
        }

        $this->map = [];

        // Tokens can also point to a variable by its ID
        $handles = ArrayHelper::map(
            (new Query())->select(['id', 'handle'])->from([Install::VARIABLES])->all(),
            'id',
            'handle',
        );

        foreach ([$this->contentQuery(), $this->variableQuery()] as $query) {
            foreach ($query->each() as $row) {
                foreach (Tokens::findRefs($row['title'] . ' ' . $row['content']) as $ref) {
                    $handle = $handles[$ref] ?? $ref;
                    $this->map[$handle][(int)($row['canonicalId'] ?? $row['elementId'])] = $row['type'];
                }
            }
        }

        return $this->map;
    }

    private function contentQuery(): Query
    {
        // JSON columns need to be cast before they can be searched as text
        $content = Craft::$app->getDb()->getIsPgsql()
            ? 'CAST([[es.content]] AS TEXT)'
            : 'CAST([[es.content]] AS CHAR)';
        $needle = '%{' . Tokens::REF_HANDLE . ':%';

        return (new Query())
            ->select(['es.elementId', 'es.siteId', 'es.title', 'content' => $content, 'e.type', 'e.canonicalId'])
            ->from(['es' => Table::ELEMENTS_SITES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[es.elementId]]')
            ->where(['e.dateDeleted' => null, 'e.revisionId' => null])
            ->andWhere(['or', "$content LIKE :needle", '[[es.title]] LIKE :needle'], ['needle' => $needle])
            ->orderBy(['es.elementId' => SORT_ASC, 'es.siteId' => SORT_ASC]);
    }

    /**
     * Variables can mention other variables.
     */
    private function variableQuery(): Query
    {
        $needle = '{' . Tokens::REF_HANDLE . ':';

        return (new Query())
            ->select([
                'elementId' => 'v.variableId',
                'title' => "CONCAT(COALESCE([[v.prefix]], ''), ' ', COALESCE([[v.suffix]], ''))",
                'content' => 'v.rawValue',
                'e.type',
            ])
            ->from(['v' => Install::VALUES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[v.variableId]]')
            ->where(['e.dateDeleted' => null, 'e.type' => Variable::class])
            ->andWhere(['or', ['like', 'v.rawValue', $needle], ['like', 'v.prefix', $needle], ['like', 'v.suffix', $needle]]);
    }
}
