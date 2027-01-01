<?php

namespace halfpage\evergreentests\integration;

use Craft;
use craft\enums\CmsEdition;
use craft\helpers\StringHelper;
use craft\elements\User;
use halfpage\evergreen\elements\Variable;
use halfpage\evergreen\enums\VariableType;
use halfpage\evergreen\Plugin;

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
        $this->variable('tloop', 'x{var:tloop:value}');
        $page = $this->page('<p>{var:touter:value}</p><p>{var:tloop:value}</p>');
        self::assertSame('<p>by A &amp; B</p><p>x{var:tloop:value}</p>', (string)$this->reload($page)->body);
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
        self::assertSame(['Value must be a number.'], $variable->getErrors('rawValue'));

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
