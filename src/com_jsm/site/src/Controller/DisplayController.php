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

    /**
     * Member pages are personal: never cache them, whatever the menu/global cache setting says.
     *
     * @param bool  $cachable
     * @param array<string,mixed> $urlparams
     */
    public function display($cachable = false, $urlparams = []): static
    {
        return parent::display(false, $urlparams);
    }
}
