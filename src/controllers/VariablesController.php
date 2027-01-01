<?php

namespace smallhinge\evergreen\controllers;

use Craft;
use craft\helpers\App;
use craft\helpers\Cp;
use craft\web\Controller;
use smallhinge\evergreen\elements\Variable;
use smallhinge\evergreen\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\Response;

class VariablesController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-evergreen-variables');

        return true;
    }

    public function actionIndex(): Response
    {
        return $this->renderTemplate('evergreen-variables/_index.twig', [
            'canCreate' => Craft::$app->getUser()->checkPermission(Plugin::PERMISSION_CREATE),
        ]);
    }

    public function actionCreate(?Variable $variable = null): Response
    {
        $this->requirePermission(Plugin::PERMISSION_CREATE);

        $variable ??= new Variable(['siteId' => $this->editableSiteId()]);

        return $this->asCpScreen()
            ->title(Craft::t('evergreen-variables', 'New variable'))
            ->addCrumb(Variable::pluralDisplayName(), 'evergreen-variables')
            ->action('evergreen-variables/variables/save')
            ->redirectUrl('evergreen-variables')
            ->submitButtonLabel(Craft::t('app', 'Create'))
            ->contentTemplate('evergreen-variables/_create.twig', [
                'variable' => $variable,
            ]);
    }

    /**
     * Creates a variable. Existing variables are saved by Craft’s own element editor.
     */
    public function actionSave(): ?Response
    {
        $this->requirePostRequest();
        $this->requirePermission(Plugin::PERMISSION_CREATE);

        $variable = new Variable(['siteId' => $this->editableSiteId()]);
        $variable->setAttributesFromRequest($this->request->getBodyParams());

        if (!Craft::$app->getElements()->saveElement($variable)) {
            return $this->asModelFailure(
                $variable,
                Craft::t('evergreen-variables', 'Couldn’t create the variable.'),
                'variable',
            );
        }

        return $this->asModelSuccess(
            $variable,
            Craft::t('evergreen-variables', 'Variable created.'),
            'variable',
        );
    }

    /**
     * Replaces tokens with the current text, before the variables are deleted.
     */
    public function actionFlatten(): Response
    {
        $this->requirePostRequest();
        $this->requireAcceptsJson();
        $this->requirePermission(Plugin::PERMISSION_DELETE);

        $ids = array_map('intval', (array)$this->request->getRequiredBodyParam('elementIds'));
        $variables = Variable::find()->id($ids)->site('*')->unique()->status(null)->all();

        // Large sites have a lot of content to go through
        App::maxPowerCaptain();
        ignore_user_abort(true);
        $result = Plugin::getInstance()->flattener->flatten($variables, Craft::$app->getUser()->getIdentity());

        if ($result['failed'] > 0) {
            return $this->asFailure(Craft::t('evergreen-variables', 'Updated {replaced, number} places, but {failed, number} still use the variable. Either you can’t edit them, or the documentation explains why they can’t be replaced.', [
                'replaced' => $result['replaced'],
                'failed' => $result['failed'],
            ]));
        }

        $message = Craft::t('evergreen-variables', 'Replaced everywhere, including drafts and other sites.');
        if ($result['separated']) {
            $message .= ' ' . Craft::t('evergreen-variables', 'These variables now have a different value on each site: {names}.', [
                'names' => implode(', ', $result['separated']),
            ]);
        }

        return $this->asJson(['message' => $message]);
    }

    private function editableSiteId(): int
    {
        $site = Cp::requestedSite();

        if (!$site) {
            throw new ForbiddenHttpException('User not authorized to edit any sites.');
        }

        return $site->id;
    }
}
