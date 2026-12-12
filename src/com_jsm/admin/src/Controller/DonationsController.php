<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Jsm\Component\Jsm\Administrator\Domain\Countries;
use Jsm\Component\Jsm\Administrator\Domain\CsvCell;
use Jsm\Component\Jsm\Administrator\Helper\Acl;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Model\DonationsModel;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use Jsm\Component\Jsm\Administrator\Service\ListQueries;
use Joomla\Application\WebApplicationInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class DonationsController extends BaseController
{
    /** CSV export of the currently filtered donation list, paid or not. Requires jsm.export. */
    public function export(): void
    {
        $this->checkToken();

        $app  = $this->app;
        $user = $app->getIdentity();

        if (!$app instanceof WebApplicationInterface || !$user->authorise((string) Acl::actionFor('donations.export'), 'com_jsm')) {
            $this->setRedirect(Route::_('index.php?option=com_jsm&view=donations', false), Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        /** @var DonationsModel $list */
        $list = $this->getModel('Donations', 'Administrator', ['ignore_request' => false]);
        $list->getState(); // populate filters from the user's session
        $filters  = $list->currentFilters();
        $services = Services::get();
        $db       = $services->db();
        $rows     = $db->setQuery(ListQueries::donations($db, $filters, DonationsModel::zone()))->loadObjectList();

        $services->auditLog()->record('donation.export', 'donation', null, AuditLogService::ACTOR_ADMIN, (int) $user->id, null, ['rows' => \count($rows), 'filters' => $filters]);

        $app->setHeader('Content-Type', 'text/csv; charset=utf-8', true);
        $app->setHeader('Content-Disposition', 'attachment; filename="jsm-donations-' . gmdate('Ymd-His') . '.csv"', true);
        $app->setHeader('Cache-Control', 'no-store, max-age=0', true);
        $app->sendHeaders();

        // UTF-8 BOM so spreadsheet apps read it correctly.
        echo "\xEF\xBB\xBF" . CsvCell::line(['id', 'created_utc', 'donor_name', 'email', 'country', 'tax_id', 'address', 'amount', 'currency', 'order_number', 'order_status', 'payment_status', 'provider', 'receipt_number', 'user_id']);

        foreach ($rows as $r) {
            echo CsvCell::line([$r->id, $r->created, $r->donor_name, $r->email, Countries::name((string) $r->donor_country), $r->tax_id, $r->address, $r->amount, $r->currency, $r->order_number, $r->order_status, $r->payment_status, $r->provider, $r->receipt_number, $r->user_id]);
        }

        $app->close();
    }
}
