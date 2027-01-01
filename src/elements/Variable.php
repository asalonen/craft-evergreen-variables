<?php

namespace smallhinge\evergreen\elements;

use Craft;
use craft\base\Element;
use craft\db\Query;
use craft\elements\actions\Delete;
use craft\elements\actions\Edit;
use craft\elements\actions\Restore;
use craft\elements\ElementCollection;
use craft\elements\User;
use craft\helpers\Cp;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\helpers\UrlHelper;
use craft\i18n\Locale;
use craft\models\FieldLayout;
use craft\validators\HandleValidator;
use smallhinge\evergreen\elements\db\VariableQuery;
use smallhinge\evergreen\elements\deletionblockers\UsageBlocker;
use smallhinge\evergreen\enums\DateFormat;
use smallhinge\evergreen\enums\VariableType;
use smallhinge\evergreen\helpers\EditLayout;
use smallhinge\evergreen\helpers\Tokens;
use smallhinge\evergreen\helpers\ValueFormatter;
use smallhinge\evergreen\migrations\Install;
use smallhinge\evergreen\Plugin;
use Twig\Markup;

/**
 * A reusable value.
 *
 * Content refers to variables with Craft’s own reference tags: `{var:handle:value}` outputs [[getValue()]], and
 * `{var:handle:link}` outputs [[getLink()]].
 *
 * @property-read Markup $value The formatted value, HTML-encoded
 * @property-read string $plainText The formatted value as plain text
 */
class Variable extends Element
{
    public ?string $handle = null;
    public ?string $groupName = null;
    public string $variableType = VariableType::Text->value;
    public ?int $decimals = null;
    public string $dateFormat = DateFormat::Long->value;

    /** @var bool Whether each site has its own value */
    public bool $perSite = false;

    /** @var string|null The stored value: text, a plain number (`1234.5`), or a date (`2027-01-31`) */
    public ?string $rawValue = null;
    public ?string $prefix = null;
    public ?string $suffix = null;
    public ?string $linkUrl = null;

    /** @var array<string,mixed>|null Values posted from the edit form, indexed by variable type */
    private ?array $postedValues = null;
    private bool $invalidValue = false;

    /** @var array{type:string,decimals:?int,dateFormat:string}|null The saved settings, if the type is being changed */
    private ?array $previousSettings = null;

    /** @var array<int,true> The variables whose text is being resolved, so that they can’t go around in circles */
    private static array $resolving = [];

    public static function displayName(): string
    {
        return Craft::t('evergreen-variables', 'Variable');
    }

    public static function lowerDisplayName(): string
    {
        return Craft::t('evergreen-variables', 'variable');
    }

    public static function pluralDisplayName(): string
    {
        return Craft::t('evergreen-variables', 'Variables');
    }

    public static function pluralLowerDisplayName(): string
    {
        return Craft::t('evergreen-variables', 'variables');
    }

    public static function refHandle(): ?string
    {
        return Tokens::REF_HANDLE;
    }

    public static function hasTitles(): bool
    {
        return true;
    }

    public static function isLocalized(): bool
    {
        return true;
    }

    public static function find(): VariableQuery
    {
        return new VariableQuery(static::class);
    }

    /**
     * Returns the variable with the given handle or ID.
     */
    public static function findByRef(string $ref, int $siteId): ?self
    {
        $query = static::find()->siteId($siteId)->status(null);
        ctype_digit($ref) ? $query->id((int)$ref) : $query->handle(Db::escapeParam($ref));
        return $query->one();
    }

    public static function deletionBlockers(ElementCollection $elements, bool $hardDelete): array
    {
        return [
            ...parent::deletionBlockers($elements, $hardDelete),
            new UsageBlocker($elements, $hardDelete),
        ];
    }

    /**
     * Returns the names of all variable groups.
     *
     * @return string[]
     */
    public static function groupNames(): array
    {
        return (new Query())
            ->select(['v.groupName'])
            ->distinct()
            ->from(['v' => Install::VARIABLES])
            ->innerJoin(['e' => '{{%elements}}'], '[[e.id]] = [[v.id]]')
            ->where(['e.dateDeleted' => null])
            ->andWhere(['not', ['v.groupName' => null]])
            ->orderBy(['v.groupName' => SORT_ASC])
            ->column();
    }

    protected static function defineSources(string $context): array
    {
        $sources = [
            [
                'key' => '*',
                'label' => Craft::t('evergreen-variables', 'All variables'),
                'defaultSort' => ['title', 'asc'],
            ],
        ];

        $groups = static::groupNames();
        if ($groups) {
            $sources[] = ['heading' => Craft::t('evergreen-variables', 'Groups')];
            foreach ($groups as $group) {
                $sources[] = [
                    'key' => 'group:' . md5($group),
                    'label' => $group,
                    'criteria' => ['groupName' => Db::escapeParam($group)],
                    'defaultSort' => ['title', 'asc'],
                ];
            }
        }

        return $sources;
    }

    protected static function defineActions(string $source): array
    {
        return [Edit::class, Delete::class, Restore::class];
    }

    protected static function defineSortOptions(): array
    {
        return [
            'title' => Craft::t('app', 'Title'),
            'handle' => Craft::t('app', 'Handle'),
            [
                'label' => Craft::t('app', 'Date Updated'),
                'orderBy' => 'dateUpdated',
                'attribute' => 'dateUpdated',
                'defaultDir' => 'desc',
            ],
        ];
    }

    protected static function defineTableAttributes(): array
    {
        return [
            'currentValue' => ['label' => Craft::t('evergreen-variables', 'Value')],
            'token' => ['label' => Craft::t('evergreen-variables', 'Token')],
            'usage' => ['label' => Craft::t('evergreen-variables', 'Used in')],
            'variableType' => ['label' => Craft::t('app', 'Type')],
            'groupName' => ['label' => Craft::t('evergreen-variables', 'Group')],
            'dateUpdated' => ['label' => Craft::t('app', 'Date Updated')],
        ];
    }

    protected static function defineDefaultTableAttributes(string $source): array
    {
        return ['currentValue', 'token', 'usage', 'dateUpdated'];
    }

    protected static function defineSearchableAttributes(): array
    {
        return ['handle', 'groupName', 'rawValue'];
    }

    public function getType(): VariableType
    {
        return VariableType::tryFrom($this->variableType) ?? VariableType::Text;
    }

    /**
     * Returns the formatted value as plain text.
     */
    public function getPlainText(): string
    {
        $text = ValueFormatter::format(
            $this->getType(),
            $this->rawValue,
            $this->locale(),
            Craft::$app->getTimeZone(),
            $this->decimals,
            DateFormat::tryFrom($this->dateFormat) ?? DateFormat::Long,
            (string)$this->prefix,
            (string)$this->suffix,
        );

        if (!str_contains($text, '{' . Tokens::REF_HANDLE . ':') || isset(self::$resolving[$this->id ?? 0])) {
            return $text;
        }

        self::$resolving[$this->id ?? 0] = true;
        try {
            return Tokens::resolveNested($text, $this->siteId);
        } finally {
            unset(self::$resolving[$this->id ?? 0]);
        }
    }

    /**
     * Returns the formatted value, safe for output in HTML.
     */
    public function getValue(): Markup
    {
        return new Markup(Tokens::escapeBraces(nl2br(Html::encode($this->getPlainText()))), Craft::$app->charset);
    }

    /**
     * Returns the formatted value, linked if the variable has a link URL.
     */
    public function getLink(): ?Markup
    {
        $value = $this->getValue();

        if (!$this->linkUrl || !Tokens::isAllowedUrl($this->linkUrl)) {
            return $value;
        }

        return new Markup(Tokens::escapeBraces(Html::a((string)$value, $this->linkUrl)), Craft::$app->charset);
    }

    public function getToken(string $attribute = 'value'): string
    {
        return Tokens::make((string)$this->handle, $attribute);
    }

    public function getRef(): ?string
    {
        return $this->handle;
    }

    public function getSupportedSites(): array
    {
        return Craft::$app->getSites()->getAllSiteIds(true);
    }

    public function getFieldLayout(): ?FieldLayout
    {
        return EditLayout::get();
    }

    /**
     * Variable names are for editors, so they’re the same on every site.
     */
    public function getTitleTranslationKey(): string
    {
        return '';
    }

    public function getIsTitleTranslatable(): bool
    {
        return false;
    }

    /**
     * Sets the values posted from the edit form, where each variable type has its own input.
     */
    public function setPostedValues(mixed $values): void
    {
        $this->postedValues = is_array($values) ? $values : null;
    }

    public function beforeValidate(): bool
    {
        $this->applyPostedValues();

        foreach (['groupName', 'prefix', 'suffix', 'linkUrl', 'rawValue'] as $attribute) {
            if ($this->$attribute === '') {
                $this->$attribute = null;
            }
        }

        return parent::beforeValidate();
    }

    protected function defineRules(): array
    {
        return [
            ...parent::defineRules(),
            [['title', 'handle', 'variableType', 'dateFormat'], 'required'],
            [['handle'], 'string', 'max' => 64],
            [['handle'], HandleValidator::class],
            [['handle'], 'validateHandle'],
            [['variableType'], 'validateTypeChange'],
            [['variableType'], 'in', 'range' => array_column(VariableType::cases(), 'value')],
            [['dateFormat'], 'in', 'range' => array_column(DateFormat::cases(), 'value')],
            [['decimals'], 'integer', 'min' => 0, 'max' => 10],
            [['groupName', 'prefix', 'suffix'], 'string', 'max' => 255],
            [['linkUrl'], 'string', 'max' => 1024],
            [['linkUrl'], 'validateLinkUrl'],
            [['rawValue'], 'validateRawValue', 'skipOnEmpty' => false],
            [['perSite'], 'boolean'],
            [['postedValues'], 'safe'],
        ];
    }

    public function attributeLabels(): array
    {
        return [
            ...parent::attributeLabels(),
            'title' => Craft::t('app', 'Name'),
            'handle' => Craft::t('app', 'Handle'),
            'rawValue' => Craft::t('evergreen-variables', 'Value'),
            'linkUrl' => Craft::t('evergreen-variables', 'Link URL'),
            'decimals' => Craft::t('evergreen-variables', 'Decimals'),
        ];
    }

    public function validateHandle(): void
    {
        $conflict = static::find()
            ->handle(Db::escapeParam($this->handle))
            ->site('*')
            ->status(null)
            ->andWhere(['not', ['elements.id' => $this->id ?: 0]])
            ->exists();

        if ($conflict) {
            $this->addError('handle', Craft::t('evergreen-variables', 'Another variable already uses this handle.'));
            return;
        }

        // Content points to variables by handle, so renaming one that’s in use would break that content
        $savedHandle = $this->savedAttribute('handle');
        if (
            $savedHandle !== null &&
            $savedHandle !== $this->handle &&
            Plugin::getInstance()->usage->count($savedHandle) > 0
        ) {
            $this->addError('handle', Craft::t('evergreen-variables', 'The handle can’t be changed from “{handle}” while content uses this variable.', [
                'handle' => $savedHandle,
            ]));
        }
    }

    /**
     * Sites with a value of their own keep it when the type changes, so it has to make sense as the new type.
     */
    public function validateTypeChange(): void
    {
        $previous = $this->perSite ? $this->changedSettings() : null;
        if (!$previous) {
            return;
        }

        $values = (new Query())
            ->select(['siteId', 'rawValue'])
            ->from([Install::VALUES])
            ->where(['variableId' => $this->id])
            ->andWhere(['not', ['siteId' => $this->siteId]])
            ->andWhere(['not', ['rawValue' => null]])
            ->all();
        $names = [];

        foreach ($values as $row) {
            $site = Craft::$app->getSites()->getSiteById((int)$row['siteId'], true);
            if ($site && $this->convertValue($row['rawValue'], $previous, Craft::$app->getI18n()->getLocaleById($site->language)) === null) {
                $names[] = $site->getName();
            }
        }

        if ($names) {
            $this->addError('variableType', Craft::t('evergreen-variables', 'The value on these sites doesn’t fit this type: {sites}. Change it there first, or turn off “Different value on each site” to replace it.', [
                'sites' => implode(', ', $names),
            ]));
        }
    }

    public function validateLinkUrl(): void
    {
        if (str_contains((string)$this->linkUrl, '{' . Tokens::REF_HANDLE . ':')) {
            $this->addError('linkUrl', Craft::t('evergreen-variables', 'The link can’t contain other variables.'));
            return;
        }

        if (!Tokens::isAllowedUrl((string)$this->linkUrl)) {
            $this->addError('linkUrl', Craft::t('evergreen-variables', 'Start the link with https://, mailto:, tel:, sms: or a slash.'));
        }
    }

    public function validateRawValue(): void
    {
        $type = $this->getType();

        if ($this->mentionsItself()) {
            $this->addError('rawValue', Craft::t('evergreen-variables', 'A variable can’t mention itself, directly or through other variables.'));
            return;
        }

        if ($type === VariableType::Today) {
            return;
        }

        if ($this->invalidValue) {
            $this->addError('rawValue', $type === VariableType::Number
                ? Craft::t('evergreen-variables', 'Value must be a number, such as {example}.', [
                    'example' => Craft::$app->getFormattingLocale()->getFormatter()->asDecimal(1234.5, 1),
                ])
                : Craft::t('evergreen-variables', 'Enter a date.'));
            return;
        }

        // The database column holds 64 KB
        if (strlen((string)$this->rawValue) > 65000) {
            $this->addError('rawValue', Craft::t('evergreen-variables', 'Value is too long.'));
            return;
        }

        if ($this->rawValue === null) {
            $this->addError('rawValue', Craft::t('yii', '{attribute} cannot be blank.', [
                'attribute' => $this->getAttributeLabel('rawValue'),
            ]));
            return;
        }

        $valid = match (true) {
            $type === VariableType::Number => is_numeric($this->rawValue),
            $type->usesDate() => ValueFormatter::parseDate($this->rawValue, new \DateTimeZone('UTC')) !== null,
            default => true,
        };

        if (!$valid) {
            $this->addError('rawValue', $type === VariableType::Number
                ? Craft::t('evergreen-variables', 'Value must be a number.')
                : Craft::t('evergreen-variables', 'Enter a date.'));
        }
    }

    public function canView(User $user): bool
    {
        // Values are shown in the editor to everyone who can write content, and to visitors on the site
        return true;
    }

    public function canSave(User $user): bool
    {
        return $user->can($this->id ? Plugin::PERMISSION_SAVE : Plugin::PERMISSION_CREATE);
    }

    public function canDelete(User $user): bool
    {
        return $user->can(Plugin::PERMISSION_DELETE);
    }

    public function canDuplicate(User $user): bool
    {
        return false;
    }

    public function canCreateDrafts(User $user): bool
    {
        return false;
    }

    protected function cpEditUrl(): ?string
    {
        return UrlHelper::cpUrl("evergreen-variables/$this->id");
    }

    public function getPostEditUrl(): ?string
    {
        return UrlHelper::cpUrl('evergreen-variables');
    }

    protected function crumbs(): array
    {
        return [
            [
                'label' => static::pluralDisplayName(),
                'url' => UrlHelper::cpUrl('evergreen-variables'),
            ],
        ];
    }

    protected function metadata(): array
    {
        return [
            Craft::t('evergreen-variables', 'Current value') => fn() => Html::encode(StringHelper::truncate($this->getPlainText(), 80)),
            Craft::t('evergreen-variables', 'Token') => fn() => Html::tag('code', Html::encode($this->getToken())),
        ];
    }

    protected function attributeHtml(string $attribute): string
    {
        return match ($attribute) {
            'currentValue' => Html::tag('span', Html::encode(StringHelper::truncate($this->getPlainText(), 60)), [
                'style' => ['overflow-wrap' => 'anywhere'],
            ]),
            'token' => Cp::renderTemplate('_includes/forms/copytextbtn.twig', [
                'id' => 'token-' . $this->id . '-' . StringHelper::randomString(5),
                'class' => ['code', 'small', 'light'],
                'value' => $this->getToken(),
            ]),
            'usage' => $this->usageHtml(),
            'variableType' => Html::encode($this->getType()->label()),
            'groupName' => Html::encode((string)$this->groupName),
            default => parent::attributeHtml($attribute),
        };
    }

    public function beforeRestore(): bool
    {
        $taken = static::find()->handle(Db::escapeParam($this->handle))->site('*')->status(null)->exists();
        return !$taken && parent::beforeRestore();
    }

    public function beforeSave(bool $isNew): bool
    {
        $this->applyPostedValues();

        // Unless each site has its own value, all sites follow the one being saved
        if ($this->propagating && $this->propagatingFrom instanceof self) {
            $source = $this->propagatingFrom;
            foreach (['handle', 'groupName', 'variableType', 'decimals', 'dateFormat', 'perSite'] as $attribute) {
                $this->$attribute = $source->$attribute;
            }
            if (!$source->perSite || $this->isNewForSite) {
                foreach (['rawValue', 'prefix', 'suffix', 'linkUrl'] as $attribute) {
                    $this->$attribute = $source->$attribute;
                }
            } elseif ($source->previousSettings) {
                // Validation has made sure that there’s something to convert to
                $this->rawValue = $this->rawValue === null
                    ? $source->rawValue
                    : $source->convertValue($this->rawValue, $source->previousSettings, $this->locale()) ?? $this->rawValue;
            }
        } elseif (!$this->propagating) {
            $this->rawValue = $this->rawValue === null ? null : preg_replace('/\r\n?/', "\n", $this->rawValue);
            $this->previousSettings = $this->changedSettings();
        }

        return parent::beforeSave($isNew);
    }

    public function afterSave(bool $isNew): void
    {
        if (!$this->propagating) {
            Db::upsert(Install::VARIABLES, [
                'id' => $this->id,
                'handle' => $this->handle,
                'groupName' => $this->groupName,
                'type' => $this->variableType,
                'decimals' => $this->decimals,
                'dateFormat' => $this->dateFormat,
                'perSite' => $this->perSite,
            ]);
        }

        Db::upsert(Install::VALUES, [
            'variableId' => $this->id,
            'siteId' => $this->siteId,
            'rawValue' => $this->rawValue,
            'prefix' => $this->prefix,
            'suffix' => $this->suffix,
            'linkUrl' => $this->linkUrl,
        ]);

        parent::afterSave($isNew);
    }

    private function applyPostedValues(): void
    {
        if ($this->postedValues === null) {
            return;
        }

        $type = $this->getType();
        $posted = $this->postedValues[$type->value] ?? null;
        $this->postedValues = null;
        $this->invalidValue = false;

        if ($type->usesDate()) {
            $isBlank = !$posted || (is_array($posted) && empty($posted['date']));
            $date = $isBlank ? null : DateTimeHelper::toDateTime($posted, true);
            $this->invalidValue = !$isBlank && !$date;
            $this->rawValue = $date ? $date->format('Y-m-d') : null;
            return;
        }

        $posted = is_scalar($posted) ? trim((string)$posted) : '';

        if ($type === VariableType::Number && $posted !== '') {
            $number = self::normalizeNumber($posted, Craft::$app->getFormattingLocale());
            $this->invalidValue = $number === null;
            $this->rawValue = $number ?? $posted;
            return;
        }

        $this->rawValue = $posted === '' ? null : $posted;
    }

    /**
     * Converts a number typed in a locale’s format to a plain one, e.g. `1 234,5` to `1234.5`.
     */
    private static function normalizeNumber(string $number, Locale $locale): ?string
    {
        $decimal = $locale->getNumberSymbol(Locale::SYMBOL_DECIMAL_SEPARATOR);
        $group = $locale->getNumberSymbol(Locale::SYMBOL_GROUPING_SEPARATOR);

        // Separators in unexpected places are rejected rather than ignored, or `12,50` could become 1250
        $group = '[\s' . preg_quote($group, '/') . ']';
        $pattern = sprintf('/^(-?(?:\d+|\d{1,3}(?:%s\d{3})+))(?:%s(\d+))?$/u', $group, preg_quote($decimal, '/'));

        if (!preg_match($pattern, $number, $match)) {
            return null;
        }

        return preg_replace("/$group/u", '', $match[1]) . (isset($match[2]) ? ".$match[2]" : '');
    }

    /**
     * Returns the saved settings if the type is about to change.
     */
    private function changedSettings(): ?array
    {
        $saved = $this->id ? (new Query())
            ->select(['type', 'decimals', 'dateFormat'])
            ->from([Install::VARIABLES])
            ->where(['id' => $this->id])
            ->one() : null;

        return $saved && $saved['type'] !== $this->variableType ? $saved : null;
    }

    /**
     * Converts another site’s value to this variable’s type, or returns null if that’s not possible.
     */
    private function convertValue(string $value, array $previous, Locale $locale): ?string
    {
        $from = VariableType::tryFrom($previous['type']) ?? VariableType::Text;
        $to = $this->getType();

        if ($to === VariableType::Today) {
            // Not shown, but it’s there if the type gets changed back
            return $value;
        }

        if ($to === VariableType::Text) {
            // What visitors saw until now. The value of a “Today’s date” variable is left from its earlier type.
            return $from === VariableType::Today ? $value : ValueFormatter::format(
                $from,
                $value,
                $locale,
                Craft::$app->getTimeZone(),
                $previous['decimals'] === null ? null : (int)$previous['decimals'],
                DateFormat::tryFrom($previous['dateFormat']) ?? DateFormat::Long,
            );
        }

        if ($to === VariableType::Number) {
            // In German text, 1.234 is more than a thousand
            return ($from === VariableType::Number ? null : self::normalizeNumber(trim($value), $locale))
                ?? (is_numeric($value) ? $value : null);
        }

        return ValueFormatter::parseDate($value, new \DateTimeZone('UTC')) ? $value : null;
    }

    private function mentionsItself(): bool
    {
        $queue = Tokens::findRefs("$this->prefix $this->rawValue $this->suffix");
        $seen = [];

        while ($queue) {
            $ref = array_shift($queue);
            if ($ref === $this->handle || $ref === (string)$this->id) {
                return true;
            }
            if (isset($seen[$ref])) {
                continue;
            }
            $seen[$ref] = true;

            $rows = (new Query())
                ->select(['values.prefix', 'values.rawValue', 'values.suffix'])
                ->from(['values' => Install::VALUES])
                ->innerJoin(['variables' => Install::VARIABLES], '[[variables.id]] = [[values.variableId]]')
                ->where(ctype_digit($ref) ? ['variables.id' => (int)$ref] : ['variables.handle' => $ref])
                ->all();
            foreach ($rows as $row) {
                array_push($queue, ...Tokens::findRefs(implode(' ', $row)));
            }
        }

        return false;
    }

    private function savedAttribute(string $column): ?string
    {
        if (!$this->id) {
            return null;
        }

        return (new Query())
            ->select([$column])
            ->from([Install::VARIABLES])
            ->where(['id' => $this->id])
            ->scalar() ?: null;
    }

    private function locale(): Locale
    {
        return Craft::$app->getI18n()->getLocaleById($this->getSite()->language);
    }

    private function usageHtml(): string
    {
        $count = Plugin::getInstance()->usage->count((string)$this->handle);

        if ($count === 0) {
            return Html::tag('span', Craft::t('evergreen-variables', 'Not used'), ['class' => 'light']);
        }

        return Html::encode(Craft::t('evergreen-variables', '{count, plural, =1{# place} other{# places}}', ['count' => $count]));
    }
}
