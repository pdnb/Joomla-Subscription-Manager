<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Controller;

use Joomla\CMS\MVC\Controller\BaseController;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class DisplayController extends BaseController
{
    /** @var string */
    protected $default_view = 'member';

    /** Views without personal data. Only these may ever be served from Joomla's cache. */
    public const PUBLIC_VIEWS = ['plans', 'plan'];

    /**
     * Member pages are personal and never cached. Public plan pages are cacheable for guests only
     * (cache id varies by the safe URL params below).
     *
     * @param bool                $cachable
     * @param array<string,mixed> $urlparams
     */
    public function display($cachable = false, $urlparams = []): static
    {
        $view     = $this->input->getCmd('view', $this->default_view);
        $user     = $this->app->getIdentity();
        $cachable = \in_array($view, self::PUBLIC_VIEWS, true) && ($user === null || $user->guest);

        return parent::display($cachable, ['id' => 'INT', 'catid' => 'INT', 'Itemid' => 'INT', 'lang' => 'CMD']);
    }
}
