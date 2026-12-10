<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View;

use Jsm\Component\Jsm\Administrator\Service\Buyer;
use Jsm\Component\Jsm\Site\Helper\CurrentBuyer;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\Registry\Registry;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Personal pages: login required (re-checked here after the dispatcher), never cached. */
abstract class MemberPage extends BaseHtmlView
{
    protected ?Registry $params = null;

    protected Buyer $buyer;

    protected SiteApplication $app;

    protected function prepare(string $view, string $titleKey): void
    {
        $app   = Factory::getApplication();
        $buyer = $app instanceof SiteApplication ? CurrentBuyer::from($app) : null;

        if (!$app instanceof SiteApplication || $buyer === null) {
            throw new \RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $app->allowCache(false);
        $app->setHeader('Cache-Control', 'private, no-store, max-age=0', true);

        $this->app    = $app;
        $this->buyer  = $buyer;
        $this->params = $app->getParams();
        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.site');
        $this->setDocumentTitle(PageTitles::apply($app, $this->params, $view, Text::_($titleKey)));
    }

    protected function heading(string $fallbackKey): string
    {
        return (string) ($this->params?->get('page_heading') ?: Text::_($fallbackKey));
    }
}
