<?php

namespace halfpage\evergreentests\integration;

use Craft;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\web\View;
use halfpage\evergreen\elements\deletionblockers\UsageBlocker;
use craft\elements\ElementCollection;
use halfpage\evergreen\elements\Variable;
use halfpage\evergreen\Plugin;

class ContentTest extends TestCase
{
    public function testUsageCountsEachElementOnce(): void
    {
        $this->variable('tused', 'x');
        $this->variable('tused2', 'x');
        $usage = Plugin::getInstance()->usage;
        self::assertSame(0, $usage->count('tused'));

        // The entry is saved on two sites, and mentions the variable twice
        $page = $this->page('<p>{var:tused:value} {var:tused:link}</p>', 'Also {var:tused}');
        self::assertSame(1, $usage->count('tused'));
        self::assertSame(0, $usage->count('tused2'));
        self::assertSame($page->id, $usage->elements('tused')[0]->id);

        Craft::$app->getElements()->deleteElement($page);
        $usage->reset();
        self::assertSame(0, $usage->count('tused'));
    }

    public function testUsageByIdAndInOtherVariables(): void
    {
        $variable = $this->variable('tbyid', 'x');
        $this->variable('tparent', 'see {var:tbyid:value}');
        $this->page("<p>{var:$variable->id:value}</p>");
        self::assertSame(2, Plugin::getInstance()->usage->count('tbyid'));
    }

    public function testUsageInNestedEntriesShowsThePage(): void
    {
        $this->variable('tnested', 'x');
        $page = $this->pageWithBlock('<p>{var:tnested:value}</p>');

        $usage = Plugin::getInstance()->usage;
        self::assertSame(1, $usage->count('tnested'));
        self::assertSame($page->id, $usage->elements('tnested')[0]->id);
    }

    public function testFlatten(): void
    {
        $variable = $this->variable('tflat', 'A & B', ['linkUrl' => '/ab', 'perSite' => true]);
        $german = $this->reload($variable, $this->otherSite);
        $german->rawValue = 'C';
        $this->save($german);
        $this->variable('tkeep', 'kept');
        $mention = $this->variable('tmention', 'see {var:tflat:value}');

        $page = $this->page('<p>{var:tflat:value} {var:tflat:link} {var:tkeep:value}</p>', 'Sum {var:tflat:value}');
        $nested = $this->pageWithBlock('<p>{var:tflat:value}</p>');
        $draft = Craft::$app->getDrafts()->createDraft($page, 1);
        Plugin::getInstance()->usage->reset();

        $result = Plugin::getInstance()->flattener->flatten([$variable]);
        self::assertSame(0, $result['failed']);

        $page = $this->reload($page);
        self::assertSame('<p>A &amp; B <a href="/ab">A &amp; B</a> {var:tkeep:value}</p>', $page->body->getRawContent());
        self::assertSame('Sum A & B', $page->summary);
        self::assertSame('<p>C <a href="/ab">C</a> {var:tkeep:value}</p>', $this->reload($page, $this->otherSite)->body->getRawContent());
        self::assertSame('<p>A &amp; B</p>', $this->reload($nested)->blocks->one()->body->getRawContent());
        self::assertSame('Sum A & B', $this->reload($draft)->summary);
        self::assertSame('see A & B', $this->reload($mention)->rawValue);
    }

    public function testDeletionBlocker(): void
    {
        $variable = $this->variable('tblock', 'x');
        self::assertFalse((new UsageBlocker(ElementCollection::make([$variable]), false))->isActive());

        $this->page('<p>{var:tblock:value}</p>');
        $blocker = new UsageBlocker(ElementCollection::make([$variable]), false);
        self::assertTrue($blocker->isActive());
        self::assertSame('The variable is used in 1 place.', $blocker->getSummary());
    }

    public function testTwig(): void
    {
        $this->variable('ttwig', 'A & B', ['linkUrl' => '/ab']);

        self::assertSame('&lt;b&gt; A &amp; B', $this->render('{{ text|variables }}', ['text' => '<b> {var:ttwig}']));
        self::assertSame('"A &amp; B"', $this->render('"{{ text|variablesText }}"', ['text' => '{var:ttwig:link}']));
        self::assertSame('{"t":"A & B"}', $this->render('{{ {t: text|variablesText}|json_encode(constant("JSON_UNESCAPED_SLASHES"))|raw }}', ['text' => '{var:ttwig}']));
        self::assertSame('A &amp; B', $this->render("{{ craft.evergreen.get('ttwig').value }}"));
        self::assertSame('', $this->render("{{ craft.evergreen.get('missing').value ?? '' }}"));

        $page = $this->reload($this->page('<p>{var:ttwig:value}</p>'));
        self::assertSame('<p>A &amp; B</p>', $this->render('{{ body|variables }}', ['body' => $page->body]));
    }

    public function testTemplateCachesAreCleared(): void
    {
        $variable = $this->variable('tcache', 'old');
        $page = $this->page('<p>{var:tcache:value}</p>');
        $render = function() use ($page) {
            $elements = Craft::$app->getElements();
            $key = 'evergreen-test';
            $html = Craft::$app->getCache()->get($key);
            if ($html === false) {
                // What the {% cache %} tag does
                $elements->startCollectingCacheInfo();
                $html = (string)$this->reload($page)->body;
                [$dependency] = $elements->stopCollectingCacheInfo();
                Craft::$app->getCache()->set($key, $html, 60, $dependency);
            }
            return $html;
        };

        self::assertSame('<p>old</p>', $render());
        $variable->rawValue = 'new';
        $this->save($variable);
        self::assertSame('<p>new</p>', $render());
    }

    public function testPicker(): void
    {
        $this->variable('tpick', 'Value <b>', ['groupName' => 'Zgroup', 'linkUrl' => '/x']);
        $settings = Plugin::getInstance()->getSettings();
        $settings->globalSets = [GlobalSet::find()->handle('company')->one()->uid];

        $groups = array_column(Plugin::getInstance()->picker->groups($this->site->id), 'items', 'name');
        $item = $groups['Zgroup'][0];
        self::assertSame('{var:tpick:value}', $item['token']);
        self::assertSame('{var:tpick:link}', $item['linkToken']);
        self::assertSame('Value <b>', $item['preview']);
        self::assertTrue($item['editable']);

        $tokens = array_column($groups['Company'], 'preview', 'token');
        self::assertSame('+1 555 0100', $tokens['{globalset:company:companyPhone}']);
    }

    private function pageWithBlock(string $body): Entry
    {
        $page = $this->page('');
        $type = Craft::$app->getEntries()->getEntryTypeByHandle('textBlock');
        $page->setFieldValue('blocks', [
            'sortOrder' => ['new1'],
            'entries' => ['new1' => ['type' => $type->handle, 'title' => 'Block', 'enabled' => true, 'fields' => ['body' => $body]]],
        ]);
        $this->save($page);
        return $page;
    }

    private function render(string $template, array $variables = []): string
    {
        return Craft::$app->getView()->renderString($template, $variables, View::TEMPLATE_MODE_SITE, true);
    }
}
