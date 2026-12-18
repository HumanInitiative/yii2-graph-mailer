<?php

namespace humaninitiative\graph\mailer;

use yii\base\Exception;

/**
 * Kegagalan mengirim email lewat Microsoft Graph.
 */
class GraphMailerException extends Exception
{
    public function getName()
    {
        return 'Graph Mailer Exception';
    }
}
