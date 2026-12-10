<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Default admin controller. core.manage is enforced by the admin ComponentDispatcher. */
class DisplayController extends BaseController
{
    /** @var string */
    protected $default_view = 'dashboard';

    /**
     * @param bool                $cachable
     * @param array<string,mixed> $urlparams
     */
    public function display($cachable = false, $urlparams = []): static
    {
        $view   = $this->input->get('view', $this->default_view);
        $layout = $this->input->get('layout', 'default');
        $id     = $this->input->getInt('id');

        // Same guard as core components: the edit layout is only reachable through the edit task.
        if (\in_array($view, ['plan', 'member', 'coupon'], true) && $layout === 'edit' && !$this->checkEditId('com_jsm.edit.' . $view, $id)) {
            if (!\count($this->app->getMessageQueue())) {
                $this->setMessage(Text::sprintf('JLIB_APPLICATION_ERROR_UNHELD_ID', $id), 'error');
            }

            $this->setRedirect(Route::_('index.php?option=com_jsm&view=' . $view . 's', false));

            return $this;
        }

        return parent::display($cachable, $urlparams);
    }
}
