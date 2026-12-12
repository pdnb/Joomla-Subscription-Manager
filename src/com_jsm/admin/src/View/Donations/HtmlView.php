<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Donations;

use Jsm\Component\Jsm\Administrator\Helper\Acl;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Model\DonationsModel;
use Jsm\Component\Jsm\Administrator\View\ListView;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Toolbar\Toolbar;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Donations, paid or not, with the donor's receipt details and the totals of what was paid. */
class HtmlView extends ListView
{
    /** @var list<object> currency, donations, net */
    protected array $sums = [];

    /** Why nobody can donate right now (language key), or null. */
    protected ?string $warning = null;

    public function display($tpl = null): void
    {
        /** @var DonationsModel $model */
        $model         = $this->getModel();
        $this->sums    = $model->getSums();
        $this->warning = Services::get()->donations()->unavailableReason();

        parent::display($tpl);
    }

    protected function addToolbar(Toolbar $toolbar): void
    {
        ToolbarHelper::title(Text::_('COM_JSM_DONATIONS_TITLE'), 'heart');

        if ($this->getCurrentUser()->authorise((string) Acl::actionFor('donations.export'), 'com_jsm')) {
            $toolbar->standardButton('download', 'COM_JSM_TOOLBAR_EXPORT_CSV', 'donations.export')->icon('icon-download')->listCheck(false);
        }

        $this->addPreferences($toolbar);
    }
}
