<?php

namespace smallhinge\evergreen\controllers;

use Craft;
use craft\web\Controller;
use smallhinge\evergreen\Plugin;
use yii\web\BadRequestHttpException;
use yii\web\Response;

class PickerController extends Controller
{
    /**
     * Returns the values that can be inserted into content on a site.
     */
    public function actionIndex(): Response
    {
        $this->requireCpRequest();
        $this->requireAcceptsJson();

        $sites = Craft::$app->getSites();
        $siteId = (int)($this->request->getQueryParam('siteId') ?: $sites->getPrimarySite()->id);

        if (!$sites->getSiteById($siteId, true)) {
            throw new BadRequestHttpException("Invalid site ID: $siteId");
        }

        return $this->asJson([
            'groups' => Plugin::getInstance()->picker->groups($siteId),
        ]);
    }
}
