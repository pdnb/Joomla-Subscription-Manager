<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Joomla\CMS\MVC\Controller\FormController;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Standard edit workflow; core.create / core.edit are checked by FormController. */
class AccessruleController extends FormController
{
    /** @var string */
    protected $text_prefix = 'COM_JSM_ACCESSRULE';
}
