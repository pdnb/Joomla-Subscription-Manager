<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Profile;

use Jsm\Component\Jsm\Site\Model\ProfileModel;
use Jsm\Component\Jsm\Site\View\PageTitles;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Billing profile form for the logged-in member. */
class HtmlView extends BaseHtmlView
{
    /** @var Form|false */
    protected $form = false;

    protected ?Registry $params = null;

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();

        if (!$app instanceof SiteApplication || (int) $app->getIdentity()?->id <= 0) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $app->allowCache(false);
        $app->setHeader('Cache-Control', 'private, no-store, max-age=0', true);

        /** @var ProfileModel $model */
        $model       = $this->getModel();
        $this->form  = $model->getForm();
        $app->setUserState('com_jsm.edit.profile.data', null); // one-shot refill after a failed save (SiteApplication)

        if ($this->form === false) {
            throw new \RuntimeException(Text::_('JERROR_AN_ERROR_HAS_OCCURRED'), 500);
        }

        $this->params = $app->getParams();
        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.site')->useScript('form.validate');
        $this->setDocumentTitle(PageTitles::apply($app, $this->params, 'profile', Text::_('COM_JSM_PROFILE_TITLE')));

        parent::display($tpl);
    }
}
