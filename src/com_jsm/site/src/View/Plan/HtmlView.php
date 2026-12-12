<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Plan;

use Jsm\Component\Jsm\Site\Model\PlanModel;
use Jsm\Component\Jsm\Site\View\PageTitles;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class HtmlView extends BaseHtmlView
{
    protected ?object $plan = null;

    protected ?Registry $params = null;

    /** A guest may register: Joomla allows it, so the page offers "Register to subscribe". */
    protected bool $canRegister = false;

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();

        if (!$app instanceof SiteApplication) {
            throw new \RuntimeException('Site only', 500);
        }

        /** @var PlanModel $model */
        $model      = $this->getModel();
        $id         = $app->getInput()->getInt('id');
        $this->plan = $model->getPlan($id);

        // Unpublished, wrong access level and nonexistent plans are indistinguishable to the visitor.
        if ($this->plan === null) {
            throw new \Exception(Text::_('COM_JSM_ERROR_PLAN_NOT_FOUND'), 404);
        }

        $identity          = $app->getIdentity();
        $this->canRegister = ($identity === null || $identity->guest) && (int) ComponentHelper::getParams('com_users')->get('allowUserRegistration') === 1;
        $this->params = $app->getParams();
        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.site');
        $this->setDocumentTitle(PageTitles::apply($app, $this->params, 'plan', (string) $this->plan->title, ['id' => $id]));

        if ($this->params->get('menu-meta_description')) {
            $this->getDocument()->setDescription((string) $this->params->get('menu-meta_description'));
        }

        parent::display($tpl);
    }
}
