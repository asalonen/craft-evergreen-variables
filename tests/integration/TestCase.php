<?php

namespace smallhinge\evergreentests\integration;

use Craft;
use craft\base\Element;
use craft\elements\Entry;
use craft\elements\User;
use craft\models\Section;
use craft\models\Site;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\Plugin;
use yii\db\Transaction;

/**
 * Expects the install to have at least two sites, and a `pages` section whose entries have a CKEditor field called
 * `body`, a Plain Text field called `summary`, and a Matrix field called `blocks` with `textBlock` entries.
 */
abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    private ?Transaction $transaction = null;
    protected Site $site;
    protected Site $otherSite;

    protected function setUp(): void
    {
        $this->transaction = Craft::$app->getDb()->beginTransaction();
        $this->site = Craft::$app->getSites()->getPrimarySite();
        $this->otherSite = Craft::$app->getSites()->getSiteByHandle('german');
        Craft::$app->getUser()->setIdentity(User::find()->admin()->one());
        Plugin::getInstance()->usage->reset();
    }

    protected function tearDown(): void
    {
        $this->transaction?->rollBack();
        Craft::$app->getElements()->invalidateAllCaches();
    }

    protected function variable(string $handle, string $value, array $attributes = []): Variable
    {
        $variable = new Variable($attributes + [
            'title' => ucfirst($handle),
            'handle' => $handle,
            'rawValue' => $value,
            'siteId' => $this->site->id,
        ]);
        $this->save($variable);
        return $variable;
    }

    protected function page(string $body, string $summary = '', array $attributes = []): Entry
    {
        /** @var Section $section */
        $section = Craft::$app->getEntries()->getSectionByHandle('pages');
        $entry = new Entry($attributes + [
            'sectionId' => $section->id,
            'typeId' => $section->getEntryTypes()[0]->id,
            'siteId' => $this->site->id,
            'title' => 'Test page',
        ]);
        $entry->setFieldValues(['body' => $body, 'summary' => $summary]);
        $this->save($entry);
        return $entry;
    }

    protected function save(Element $element): void
    {
        self::assertTrue(Craft::$app->getElements()->saveElement($element), json_encode($element->getErrors()));
        Plugin::getInstance()->usage->reset();
    }

    protected function reload(Element $element, ?Site $site = null): Element
    {
        return $element::find()
            ->id($element->id)
            ->siteId(($site ?? $this->site)->id)
            ->status(null)
            ->drafts(null)
            ->one();
    }
}
