<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Member;

use Jsm\Component\Jsm\Site\Model\MemberModel;
use Jsm\Component\Jsm\Site\View\PageTitles;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Member dashboard foundation: read-only membership status of the logged-in user. */
class HtmlView extends BaseHtmlView
{
    /** @var array{member: ?object, subscriptions: list<object>, entitled: bool} */
    protected array $overview = ['member' => null, 'subscriptions' => [], 'entitled' => false];

    protected ?Registry $params = null;

    /** Row being rendered by the default_actions sub-template. */
    public ?object $row = null;

    public function display($tpl = null): void
    {
        $app = Factory::getApplication();

        // Defence in depth: the dispatcher already redirects guests.
        if (!$app instanceof SiteApplication || (int) $app->getIdentity()?->id <= 0) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        // Personal data must never be stored by shared caches or the browser.
        $app->allowCache(false);
        $app->setHeader('Cache-Control', 'private, no-store, max-age=0', true);

        /** @var MemberModel $model */
        $model          = $this->getModel();
        $this->overview = $model->getOverview();
        $this->params   = $app->getParams();

        $title = PageTitles::apply($app, $this->params, 'member', Text::_('COM_JSM_MEMBER_DASHBOARD'));

        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.site');
        $this->setDocumentTitle($title);

        parent::display($tpl);
    }
}
