<?php

namespace smallhinge\evergreen\console\controllers;

use craft\console\Controller;
use craft\helpers\Console;
use craft\helpers\Db;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\Plugin;
use yii\console\ExitCode;

/**
 * Manages the variable tokens in content.
 */
class TokensController extends Controller
{
    /**
     * Replaces tokens with the variables’ current text. Run this before uninstalling the plugin.
     *
     * @param string|null $handle The variable to replace. All variables are replaced if omitted.
     */
    public function actionFlatten(?string $handle = null): int
    {
        $query = Variable::find()->site('*')->unique()->status(null);
        if ($handle !== null) {
            $query->handle(Db::escapeParam($handle));
        }
        $variables = $query->all();

        if (!$variables) {
            $this->stderr($handle !== null ? "No variable has the handle “{$handle}”.\n" : "There are no variables.\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        if (!$this->confirm('Tokens will be replaced with plain text in all content, including drafts. Continue?', !$this->interactive)) {
            return ExitCode::OK;
        }

        $result = Plugin::getInstance()->flattener->flatten($variables);
        $this->stdout("Replaced in {$result['replaced']} places.\n", Console::FG_GREEN);

        if ($result['separated']) {
            $this->stdout('These variables now have a different value on each site: ' . implode(', ', $result['separated']) . "\n");
        }

        $remaining = $handle === null ? count(Plugin::getInstance()->usage->places()) - $result['failed'] : 0;
        if ($remaining > 0) {
            $this->stdout("$remaining places have tokens of variables that don’t exist.\n", Console::FG_YELLOW);
        }

        if ($result['failed'] > 0) {
            $this->stderr("{$result['failed']} places still use the variables. See storage/logs for details.\n", Console::FG_RED);
            return ExitCode::UNSPECIFIED_ERROR;
        }

        return ExitCode::OK;
    }

    /**
     * Lists where each variable is used.
     */
    public function actionUsage(): int
    {
        $usage = Plugin::getInstance()->usage;

        foreach (Variable::find()->site('*')->unique()->status(null)->all() as $variable) {
            $this->stdout(sprintf("%-32s %d\n", $variable->handle, $usage->count($variable->handle)));
            foreach ($usage->elements($variable->handle) as $element) {
                $this->stdout(sprintf("    %s %d: %s\n", $element::displayName(), $element->id, $element->getUiLabel()), Console::FG_GREY);
            }
        }

        return ExitCode::OK;
    }
}
