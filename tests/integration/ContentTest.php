<?php

namespace smallhinge\evergreentests\integration;

use Craft;
use craft\elements\Entry;
use craft\elements\GlobalSet;
use craft\elements\User;
use craft\web\View;
use smallhinge\evergreen\elements\deletionblockers\UsageBlocker;
use craft\elements\ElementCollection;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\gql\VariablesDirective;
use smallhinge\evergreen\Plugin;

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

    public function testFlattenOnlyTouchesKnownAttributes(): void
    {
        $variable = $this->variable('tattr', 'x');
        $page = $this->page('<p>{var:tattr} {var:tattr:value || us}</p>', 'A {var:tattr} B {var:tattr:nope}');
        $result = Plugin::getInstance()->flattener->flatten([$variable]);

        // The unknown attribute is left alone and reported
        $page = $this->reload($page);
        self::assertSame('<p>x x</p>', $page->body->getRawContent());
        self::assertSame('A x B {var:tattr:nope}', $page->summary);
        self::assertGreaterThan(0, $result['failed']);
    }

    public function testFlattenSharedVariableWithDifferentTextPerSite(): void
    {
        $inner = $this->variable('tinner', 'Hello', ['perSite' => true]);
        $german = $this->reload($inner, $this->otherSite);
        $german->rawValue = 'Hallo';
        $this->save($german);
        $outer = $this->variable('touter', '{var:tinner:value} you', ['suffix' => ' {var:tinner:value}']);
        $page = $this->page('<p>{var:touter:value}</p>');

        $result = Plugin::getInstance()->flattener->flatten([$inner]);
        self::assertSame(0, $result['failed']);
        self::assertSame(['Touter'], $result['separated']);
        self::assertSame('Hello you Hello', $this->reload($outer)->getPlainText());
        self::assertSame('Hallo you Hallo', $this->reload($outer, $this->otherSite)->getPlainText());
        self::assertSame('<p>Hallo you Hallo</p>', (string)$this->reload($page, $this->otherSite)->body);
    }

    public function testFlattenDoesNotMarkDraftsAsChanged(): void
    {
        $variable = $this->variable('tdraft', 'x');
        $page = $this->page('<p>{var:tdraft:value}</p>');
        $draft = Craft::$app->getDrafts()->createDraft($page, 1);
        $draft = $this->reload($draft);
        $draft->title = 'New title';
        $this->save($draft);

        self::assertSame(0, Plugin::getInstance()->flattener->flatten([$variable])['failed']);
        $page = $this->reload($page);
        $page->setFieldValue('body', '<p>Newer</p>');
        $this->save($page);

        Craft::$app->getDrafts()->applyDraft($this->reload($draft));
        $page = $this->reload($page);
        self::assertSame('New title', $page->title);
        self::assertSame('<p>Newer</p>', $page->body->getRawContent());
    }

    public function testFlattenRespectsPermissions(): void
    {
        $user = new User(['username' => 'tlimited', 'email' => 'limited@example.test', 'active' => true]);
        $this->save($user);
        $variable = $this->variable('tlimited', 'x');
        $page = $this->page('<p>{var:tlimited:value}</p>');

        $result = Plugin::getInstance()->flattener->flatten([$variable], $user);
        self::assertSame(0, $result['replaced']);
        self::assertGreaterThan(0, $result['failed']);
        self::assertSame('<p>{var:tlimited:value}</p>', $this->reload($page)->body->getRawContent());
    }

    public function testLineBreaksStayAsTheyAre(): void
    {
        $variable = $this->variable('tlines', "Line 1\r\nLine 2\n\nLine 4");
        $expected = "Line 1\nLine 2\n\nLine 4";
        self::assertSame($expected, $this->reload($variable)->rawValue);
        self::assertSame($expected, $this->render('{{ text|variablesText|raw }}', ['text' => '{var:tlines:value}']));

        $page = $this->page('<p>{var:tlines:value}</p>', '{var:tlines:value}');
        $html = (string)$this->reload($page)->body;
        $plain = $this->render('{{ text|variables|nl2br }}', ['text' => $page->summary]);
        self::assertSame("Line 1<br />\nLine 2<br />\n<br />\nLine 4", $plain);
        self::assertSame(0, Plugin::getInstance()->flattener->flatten([$variable])['failed']);
        self::assertSame($expected, $this->reload($page)->summary);
        self::assertSame($html, (string)$this->reload($page)->body);
        self::assertSame($plain, $this->render('{{ text|variables|nl2br }}', ['text' => $this->reload($page)->summary]));
    }

    public function testFlattenDoesNotCreateReferenceTags(): void
    {
        $variable = $this->variable('tref', 'Write {user:1:email}');
        $harmless = $this->variable('tharmless', 'A {b} {c:d:e}');
        $outer = $this->variable('touter', 'x {var:tref:value}');
        $page = $this->page('<p>{var:tref:value} {var:tharmless:value}</p>', '{var:tref:value}');

        // The content is left alone, and reported
        self::assertSame(3, Plugin::getInstance()->flattener->flatten([$variable])['failed']);
        self::assertSame('<p>{var:tref:value} {var:tharmless:value}</p>', $this->reload($page)->body->getRawContent());
        self::assertSame('x {var:tref:value}', $this->reload($outer)->rawValue);

        Plugin::getInstance()->flattener->flatten([$harmless]);
        self::assertSame('<p>Write &#123;user:1:email} A {b} {c:d:e}</p>', (string)$this->reload($page)->body);
    }

    public function testFlattenSkipsTitlesThatWouldBeTooLong(): void
    {
        $variable = $this->variable('tlong', str_repeat('x', 300));
        $page = $this->page('', '', ['title' => 'T {var:tlong:value}']);
        self::assertGreaterThan(0, Plugin::getInstance()->flattener->flatten([$variable])['failed']);
        self::assertSame('T {var:tlong:value}', $this->reload($page)->title);
    }

    public function testDraftsCountAsUsage(): void
    {
        $this->variable('tunpublished', 'x');
        $page = $this->page('');
        $draft = Craft::$app->getDrafts()->createDraft($page, 1);
        $draft->setFieldValue('body', '<p>{var:tunpublished:value || fallback}</p>');
        $this->save($draft);

        $usage = Plugin::getInstance()->usage;
        self::assertSame(1, $usage->count('tunpublished'));
        self::assertSame($page->id, $usage->elements('tunpublished')[0]->id);
    }

    public function testFiltersResolveNothingElse(): void
    {
        $this->variable('tsafe', '<img src=x>');
        $settings = Plugin::getInstance()->getSettings();
        $settings->globalSets = [GlobalSet::find()->handle('company')->one()->uid];

        self::assertSame('&#123;user:1:email}', $this->render('{{ text|variables }}', ['text' => '{user:1:email}']));
        self::assertSame('{user:1:email}', $this->render('{{ text|variablesText }}', ['text' => '{user:1:email}']));
        self::assertSame('&#123;var:tsafe:rawValue}', $this->render('{{ text|variables }}', ['text' => '{var:tsafe:rawValue}']));
        self::assertSame('+1 555 0100', $this->render('{{ text|variables }}', ['text' => '{globalset:company:companyPhone}']));
    }

    public function testGraphqlDirectiveUsesTheSiteOfTheElement(): void
    {
        $variable = $this->variable('tgql', 'A & B', ['perSite' => true]);
        $german = $this->reload($variable, $this->otherSite);
        $german->rawValue = 'C & D';
        $this->save($german);
        $page = $this->reload($this->page('', '{var:tgql:value}'), $this->otherSite);

        $info = $this->createStub(\GraphQL\Type\Definition\ResolveInfo::class);
        self::assertSame('C & D', VariablesDirective::apply($page, $page->summary, [], $info));
        self::assertSame('C &amp; D', VariablesDirective::apply($page, $page->summary, ['html' => true], $info));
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
