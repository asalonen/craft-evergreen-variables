<?php

namespace halfpage\evergreen\services;

use Craft;
use craft\base\ElementInterface;
use craft\base\NestedElementInterface;
use craft\db\Query;
use craft\db\Table;
use craft\helpers\ArrayHelper;
use halfpage\evergreen\elements\Variable;
use halfpage\evergreen\helpers\Tokens;
use halfpage\evergreen\migrations\Install;
use yii\base\Component;

/**
 * Finds the content that mentions variables.
 */
class Usage extends Component
{
    /** @var array<string,array<int,class-string<ElementInterface>>>|null Element types indexed by variable handle and element ID */
    private ?array $map = null;

    /**
     * Returns how many elements mention a variable. Drafts and revisions aren’t counted.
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
     * Returns the places (element ID and site ID) whose own content mentions any of the given variables.
     *
     * @param string[] $refs Variable handles and/or IDs
     * @return array<int,array{elementId:int,siteId:int,type:class-string<ElementInterface>}>
     */
    public function places(array $refs, bool $withDrafts = false): array
    {
        $places = [];

        foreach ($this->contentQuery($withDrafts)->each() as $row) {
            if (array_intersect(Tokens::findRefs($row['title'] . ' ' . $row['content']), $refs)) {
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
                    $this->map[$handle][(int)$row['elementId']] = $row['type'];
                }
            }
        }

        return $this->map;
    }

    private function contentQuery(bool $withDrafts = false): Query
    {
        // JSON columns need to be cast before they can be searched as text
        $content = Craft::$app->getDb()->getIsPgsql()
            ? 'CAST([[es.content]] AS TEXT)'
            : 'CAST([[es.content]] AS CHAR)';
        $needle = '%{' . Tokens::REF_HANDLE . ':%';

        $query = (new Query())
            ->select(['es.elementId', 'es.siteId', 'es.title', 'content' => $content, 'e.type'])
            ->from(['es' => Table::ELEMENTS_SITES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[es.elementId]]')
            ->where(['e.dateDeleted' => null, 'e.revisionId' => null])
            ->andWhere(['or', "$content LIKE :needle", '[[es.title]] LIKE :needle'], ['needle' => $needle])
            ->orderBy(['es.elementId' => SORT_ASC, 'es.siteId' => SORT_ASC]);

        if (!$withDrafts) {
            $query->andWhere(['e.draftId' => null]);
        }

        return $query;
    }

    /**
     * Variables can mention other variables.
     */
    private function variableQuery(): Query
    {
        return (new Query())
            ->select(['elementId' => 'v.variableId', 'title' => 'v.prefix', 'content' => 'v.rawValue', 'e.type'])
            ->from(['v' => Install::VALUES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[v.variableId]]')
            ->where(['e.dateDeleted' => null, 'e.type' => Variable::class])
            ->andWhere(['like', 'v.rawValue', '{' . Tokens::REF_HANDLE . ':']);
    }
}
