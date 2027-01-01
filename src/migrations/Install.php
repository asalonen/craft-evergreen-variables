<?php

namespace smallhinge\evergreen\migrations;

use Craft;
use craft\db\Migration;
use craft\db\Table as CraftTable;
use smallhinge\evergreen\elements\Variable;

class Install extends Migration
{
    public const VARIABLES = '{{%evergreen_variables}}';
    public const VALUES = '{{%evergreen_values}}';

    public function safeUp(): bool
    {
        // Leftovers from an interrupted install would otherwise block a new one
        $this->dropTableIfExists(self::VALUES);
        $this->dropTableIfExists(self::VARIABLES);

        $this->createTable(self::VARIABLES, [
            'id' => $this->integer()->notNull(),
            'handle' => $this->string(64)->notNull(),
            'groupName' => $this->string(),
            'type' => $this->string(16)->notNull(),
            'decimals' => $this->tinyInteger(),
            'dateFormat' => $this->string(16)->notNull(),
            'perSite' => $this->boolean()->notNull()->defaultValue(false),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
            'PRIMARY KEY([[id]])',
        ]);

        $this->createTable(self::VALUES, [
            'variableId' => $this->integer()->notNull(),
            'siteId' => $this->integer()->notNull(),
            'rawValue' => $this->text(),
            'prefix' => $this->string(),
            'suffix' => $this->string(),
            'linkUrl' => $this->string(1024),
            'dateCreated' => $this->dateTime()->notNull(),
            'dateUpdated' => $this->dateTime()->notNull(),
            'uid' => $this->uid(),
            'PRIMARY KEY([[variableId]], [[siteId]])',
        ]);

        // Not unique: a trashed variable may share its handle with a live one
        $this->createIndex(null, self::VARIABLES, ['handle']);
        $this->addForeignKey(null, self::VARIABLES, ['id'], CraftTable::ELEMENTS, ['id'], 'CASCADE');
        $this->addForeignKey(null, self::VALUES, ['variableId'], self::VARIABLES, ['id'], 'CASCADE');
        $this->addForeignKey(null, self::VALUES, ['siteId'], CraftTable::SITES, ['id'], 'CASCADE', 'CASCADE');

        return true;
    }

    public function safeDown(): bool
    {
        $this->dropTableIfExists(self::VALUES);
        $this->dropTableIfExists(self::VARIABLES);
        $this->delete(CraftTable::ELEMENTS, ['type' => Variable::class]);
        Craft::$app->getProjectConfig()->remove('elementSources.' . Variable::class);

        return true;
    }
}
