<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Plans;

use Jsm\Component\Jsm\Site\Model\PlansModel;
use Jsm\Component\Jsm\Site\View\PageTitles;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Public plan listing / pricing comparison. */
class HtmlView extends BaseHtmlView
{
    /** @var list<object> */
    protected array $plans = [];

    protected ?Registry $params = null;

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();

        if (!$app instanceof SiteApplication) {
            throw new \RuntimeException('Site only', 500);
        }

        /** @var PlansModel $model */
        $model        = $this->getModel();
        $this->params = $app->getParams();
        $this->plans  = $model->getPlans((int) $this->params->get('catid', $app->getInput()->getInt('catid')));

        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.site');
        $this->setDocumentTitle(PageTitles::apply($app, $this->params, 'plans', Text::_('COM_JSM_PLANS_PAGE_TITLE')));

        parent::display($tpl);
    }
}
