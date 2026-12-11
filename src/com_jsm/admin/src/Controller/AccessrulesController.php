<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** List tasks for access rules (publish, trash, delete); core permissions are checked by AdminController. */
class AccessrulesController extends AdminController
{
    /** @var string */
    protected $text_prefix = 'COM_JSM_ACCESSRULES';

    /**
     * @param array<string,mixed> $config
     */
    public function getModel($name = 'Accessrule', $prefix = 'Administrator', $config = ['ignore_request' => true]): BaseDatabaseModel|false
    {
        return parent::getModel($name, $prefix, $config);
    }
}
