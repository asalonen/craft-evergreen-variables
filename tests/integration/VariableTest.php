<?php

namespace smallhinge\evergreentests\integration;

use Craft;
use craft\enums\CmsEdition;
use craft\helpers\StringHelper;
use craft\elements\User;
use craft\models\Site;
use craft\queue\jobs\PropagateElements;
use craft\queue\Queue;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\enums\VariableType;
use smallhinge\evergreen\Plugin;
use yii\base\Event;
use yii\queue\PushEvent;

class VariableTest extends TestCase
{
    public function testRichTextFollowsTheVariable(): void
    {
        $variable = $this->variable('tprice', '10');
        $page = $this->page('<p>Only {var:tprice:value}!</p>');
        self::assertSame('<p>Only 10!</p>', (string)$this->reload($page)->body);

        $variable->rawValue = '12';
        $this->save($variable);
        self::assertSame('<p>Only 12!</p>', (string)$this->reload($page)->body);
        self::assertSame('<p>Only {var:tprice:value}!</p>', $this->reload($page)->body->getRawContent());
    }

    public function testValuesAreEncoded(): void
    {
        $this->variable('tunsafe', "<script>alert(1)</script> & co\nline 2");
        $page = $this->page('<p>{var:tunsafe:value}</p>');
        self::assertSame(
            "<p>&lt;script&gt;alert(1)&lt;/script&gt; &amp; co<br />\nline 2</p>",
            (string)$this->reload($page)->body,
        );
    }

    public function testLink(): void
    {
        $variable = $this->variable('tphone', '555 & 1', ['linkUrl' => 'tel:+1555']);
        self::assertSame('<a href="tel:+1555">555 &amp; 1</a>', (string)$variable->getLink());

        $variable->linkUrl = 'javascript:alert(1)';
        self::assertFalse($variable->validate());
        self::assertSame('555 &amp; 1', (string)$variable->getLink());
    }

    public function testSharedValueFollowsOnEverySite(): void
    {
        $variable = $this->variable('tshared', '1234.5', ['variableType' => 'number']);
        self::assertSame('1,234.5', $variable->getPlainText());
        self::assertSame('1.234,5', $this->reload($variable, $this->otherSite)->getPlainText());

        // Saving it on the other site updates the first one too
        $other = $this->reload($variable, $this->otherSite);
        $other->rawValue = '2';
        $other->title = 'Renamed';
        $this->save($other);
        self::assertSame('2', $this->reload($variable)->getPlainText());
        self::assertSame('Renamed', $this->reload($variable)->title);
    }

    public function testValuePerSite(): void
    {
        $variable = $this->variable('tpersite', 'Hello', ['perSite' => true]);
        $other = $this->reload($variable, $this->otherSite);
        self::assertSame('Hello', $other->getPlainText());

        $other->rawValue = 'Hallo';
        $this->save($other);
        self::assertSame('Hello', $this->reload($variable)->getPlainText());
        self::assertSame('Hallo', $this->reload($variable, $this->otherSite)->getPlainText());

        $page = $this->page('<p>{var:tpersite:value}</p>');
        self::assertSame('<p>Hallo</p>', (string)$this->reload($page, $this->otherSite)->body);
    }

    public function testVariablesCanMentionVariables(): void
    {
        $this->variable('tinner', 'A & B');
        $this->variable('touter', 'by {var:tinner:value}');
        $page = $this->page('<p>{var:touter:value}</p>');
        self::assertSame('<p>by A &amp; B</p>', (string)$this->reload($page)->body);
    }

    public function testNestedVariablesUseTheRightSite(): void
    {
        $inner = $this->variable('tinner', 'Hello', ['perSite' => true]);
        $german = $this->reload($inner, $this->otherSite);
        $german->rawValue = 'Hallo';
        $this->save($german);
        $this->variable('touter', 'Anna', ['prefix' => '{var:tinner:value} ']);

        $page = $this->page('<p>{var:touter:value}</p>');
        self::assertSame('<p>Hello Anna</p>', (string)$this->reload($page)->body);
        self::assertSame('<p>Hallo Anna</p>', (string)$this->reload($page, $this->otherSite)->body);
    }

    public function testVariablesCannotMentionThemselves(): void
    {
        $a = $this->variable('tloopa', 'a');
        $this->variable('tloopb', 'b', ['suffix' => '{var:tloopa:value}']);
        $a->rawValue = 'a{var:tloopb:value}';
        self::assertFalse($a->validate());
        self::assertArrayHasKey('rawValue', $a->getErrors());

        // Saved some other way, it still must not bring the site down
        self::assertTrue(Craft::$app->getElements()->saveElement($a, false));
        $page = $this->page('<p>{var:tloopa:value}</p>');
        self::assertSame('<p>aba&#123;var:tloopb:value}</p>', (string)$this->reload($page)->body);
    }

    public function testBracesInValuesAreNotParsed(): void
    {
        $this->variable('tbraces', '{user:1:email}');
        $page = $this->page('<p>{var:tbraces:value}</p>');
        self::assertSame('<p>&#123;user:1:email}</p>', (string)$this->reload($page)->body);
    }

    /**
     * @param string|null $expected The German value after the change, or null if the change isn’t allowed
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('typeChanges')]
    public function testChangingTheTypeKeepsTheValuesOfOtherSites(string $from, string $german, string $to, string $new, ?string $expected, string $shown = ''): void
    {
        $values = ['text' => 'x', 'number' => '1', 'date' => '2027-01-01', 'yearsSince' => '2000-01-01'];
        $variable = $this->variable('ttype', $values[$from], ['perSite' => true, 'variableType' => $from]);
        $localized = $this->reload($variable, $this->otherSite);
        $localized->rawValue = $german;
        $this->save($localized);

        $variable = $this->reload($variable);
        $variable->variableType = $to;
        $variable->rawValue = $new;

        if ($expected === null) {
            self::assertFalse($variable->validate());
            self::assertStringContainsString($this->otherSite->getName(), $variable->getFirstError('variableType'));
            $variable->perSite = false;
            self::assertTrue($variable->validate());
            self::assertSame($german, $this->reload($variable, $this->otherSite)->rawValue);
            return;
        }

        $this->save($variable);
        $localized = $this->reload($variable, $this->otherSite);
        self::assertSame($expected, $localized->rawValue);
        if ($shown !== '') {
            self::assertSame($shown, $localized->getPlainText());
        }
        self::assertSame($new === '' ? null : $new, $this->reload($variable)->rawValue);
    }

    public static function typeChanges(): array
    {
        return [
            ['text', '7.50', 'number', '9.90', '7.50', '7,50'],
            ['text', '7,50', 'number', '9.90', '7.50', '7,50'],
            ['text', '1.234', 'number', '9.90', '1234', '1.234'],
            ['text', 'Hallo', 'number', '5', null],
            ['text', 'Hallo', 'date', '2027-01-01', null],
            ['text', 'Hallo', 'today', '', 'Hallo'],
            ['number', '1234.5', 'text', 'y', '1.234,5', '1.234,5'],
            ['number', '5', 'date', '2027-01-01', null],
            ['date', '2027-06-30', 'text', 'y', '30. Juni 2027', '30. Juni 2027'],
            ['date', '2027-06-30', 'yearsSince', '2000-01-01', '2027-06-30'],
            ['date', '2027-06-30', 'number', '5', null],
        ];
    }

    public function testValueLeftFromAnEarlierTypeSurvives(): void
    {
        $variable = $this->variable('ttoday', 'Hello', ['perSite' => true]);
        $german = $this->reload($variable, $this->otherSite);
        $german->rawValue = 'Hallo';
        $this->save($german);

        foreach ([['today', null], ['text', 'Hello again']] as [$type, $value]) {
            $variable = $this->reload($variable);
            $variable->variableType = $type;
            $variable->rawValue = $value;
            $this->save($variable);
        }
        self::assertSame('Hallo', $this->reload($variable, $this->otherSite)->getPlainText());
    }

    public function testLinkUrlCannotContainVariables(): void
    {
        $variable = $this->variable('tlink', 'x');
        $variable->linkUrl = 'tel:{var:tlink:value}';
        self::assertFalse($variable->validate());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('numbers')]
    public function testNumberInput(string $language, string $input, ?string $expected): void
    {
        $app = Craft::$app;
        $original = $app->getFormattingLocale();
        $app->set('formattingLocale', $app->getI18n()->getLocaleById($language));

        try {
            $variable = new Variable(['title' => 'N', 'handle' => 'tnumber', 'variableType' => 'number', 'siteId' => $this->site->id]);
            $variable->setPostedValues(['number' => $input]);
            self::assertSame($expected !== null, $variable->validate());
            if ($expected !== null) {
                self::assertSame($expected, $variable->rawValue);
            }
        } finally {
            $app->set('formattingLocale', $original);
        }
    }

    public static function numbers(): array
    {
        return [
            ['en-US', '1,234,567.50', '1234567.50'],
            ['en-US', '12.50', '12.50'],
            ['en-US', '-3', '-3'],
            ['en-US', '12,50', null],
            ['en-US', '1,5', null],
            ['en-US', '1.234,50', null],
            ['de-DE', '1.234,5', '1234.5'],
            ['de-DE', '12.50', null],
            ['de-DE', '12,50', '12.50'],
            ['de-DE', '99.999.999.999.999,99', '99999999999999.99'],
            ['de-DE', '0,12345678901234567', '0.12345678901234567'],
            ['de-DE', '-1.000', '-1000'],
            ['de-DE', '1,234.5', null],
            ['fi-FI', '1 234,5', '1234.5'],
            ['fi-FI', '1 2', null],
        ];
    }

    public function testBlankHandleMatchesNothing(): void
    {
        $this->variable('tany', 'x');
        self::assertNull(Variable::find()->handle('')->one());
        self::assertSame(0, (int)Variable::find()->ref('')->count());
    }

    public function testNewSitesGetTheVariables(): void
    {
        $variable = $this->variable('tnewsite', 'x');
        $site = new Site(['groupId' => $this->site->groupId, 'name' => 'French', 'handle' => 'tfrench', 'language' => 'fr-FR', 'hasUrls' => false]);
        $jobs = [];
        $listener = function(PushEvent $event) use (&$jobs) {
            $jobs[] = $event->job;
        };
        Event::on(Queue::class, Queue::EVENT_BEFORE_PUSH, $listener);
        $config = Craft::$app->getProjectConfig();

        try {
            self::assertTrue(Craft::$app->getSites()->saveSite($site));
            $jobs = array_values(array_filter($jobs, fn($job) => $job instanceof PropagateElements && $job->elementType === Variable::class));
            self::assertCount(1, $jobs);
            Craft::$app->getElements()->propagateElement($this->reload($variable), $site->id, false);
            self::assertSame('x', $this->reload($variable, $site)?->getPlainText());
        } finally {
            Event::off(Queue::class, Queue::EVENT_BEFORE_PUSH, $listener);
            $this->tearDown();
            Craft::$app->getSites()->refreshSites();
            $config->reset();
        }
    }

    public function testHandleRules(): void
    {
        $variable = $this->variable('tunique', 'x');

        $duplicate = new Variable(['title' => 'B', 'handle' => 'tunique', 'rawValue' => 'x', 'siteId' => $this->site->id]);
        self::assertFalse($duplicate->validate());
        self::assertArrayHasKey('handle', $duplicate->getErrors());

        $variable->handle = 'trenamed';
        $this->save($variable);

        $this->page('<p>{var:trenamed:value}</p>');
        $variable->handle = 'tagain';
        self::assertFalse($variable->validate());
        self::assertSame('trenamed', $this->reload($variable)->handle);
    }

    public function testPostedValues(): void
    {
        $variable = new Variable(['siteId' => $this->site->id]);
        $variable->setAttributesFromRequest([
            'title' => 'Posted',
            'handle' => 'tposted',
            'variableType' => 'number',
            'decimals' => '',
            'postedValues' => ['text' => 'ignored', 'number' => '1,234.50', 'date' => ['date' => '']],
        ]);
        $this->save($variable);
        self::assertSame('1234.50', $variable->rawValue);

        $variable->setAttributesFromRequest(['postedValues' => ['number' => 'a lot']]);
        self::assertFalse($variable->validate());
        self::assertSame(['Value must be a number, such as 1,234.5.'], $variable->getErrors('rawValue'));

        $variable->setAttributesFromRequest([
            'variableType' => 'date',
            'postedValues' => ['date' => ['date' => '6/30/2027', 'timezone' => 'America/Los_Angeles', 'locale' => 'en-US']],
        ]);
        $this->save($variable);
        self::assertSame('2027-06-30', $this->reload($variable)->rawValue);

        $variable->setAttributesFromRequest(['variableType' => 'today', 'postedValues' => []]);
        $this->save($variable);
        self::assertSame(VariableType::Today, $this->reload($variable)->getType());
    }

    public function testBlankValueIsRejected(): void
    {
        $variable = new Variable(['title' => 'Blank', 'handle' => 'tblank', 'rawValue' => '', 'siteId' => $this->site->id]);
        self::assertFalse($variable->validate());
        self::assertArrayHasKey('rawValue', $variable->getErrors());

        $variable->rawValue = '0';
        self::assertTrue($variable->validate());
    }

    public function testTrashAndRestore(): void
    {
        $elements = Craft::$app->getElements();
        $variable = $this->variable('ttrash', 'x');
        self::assertTrue($elements->deleteElement($variable));

        // The handle is free again, and the old one can’t come back while it’s taken
        $replacement = $this->variable('ttrash', 'y');
        $trashed = Variable::find()->id($variable->id)->trashed()->status(null)->one();
        self::assertFalse($elements->restoreElement($trashed));

        $elements->deleteElement($replacement, true);
        $trashed = Variable::find()->id($variable->id)->trashed()->status(null)->one();
        self::assertTrue($elements->restoreElement($trashed));
        self::assertSame('x', $this->reload($variable)->getPlainText());
    }

    public function testPermissions(): void
    {
        if (Craft::$app->edition->value < CmsEdition::Pro->value) {
            self::markTestSkipped('User permissions need Craft Pro.');
        }

        $user = new User(['username' => 'editor' . StringHelper::randomString(5), 'email' => 'editor@example.test', 'active' => true]);
        $this->save($user);
        $variable = $this->variable('tperm', 'x');

        self::assertTrue($variable->canView($user));
        self::assertFalse($variable->canSave($user));
        self::assertFalse($variable->canDelete($user));
        self::assertFalse((new Variable())->canSave($user));

        Craft::$app->getUserPermissions()->saveUserPermissions($user->id, ['accessCp', Plugin::PERMISSION_SAVE]);
        $user = User::find()->id($user->id)->one();
        self::assertTrue($variable->canSave($user));
        self::assertFalse((new Variable())->canSave($user));
        self::assertFalse($variable->canDelete($user));
    }
}
