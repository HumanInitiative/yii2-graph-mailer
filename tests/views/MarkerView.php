<?php

namespace humaninitiative\graph\mailer\tests\views;

use yii\web\View;

class MarkerView extends View
{
    public function renderFile($viewFile, $params = [], $context = null)
    {
        return '[marker]' . parent::renderFile($viewFile, $params, $context);
    }
}
