<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Jsm\Component\Jsm\Administrator\Domain\CsvCell;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Helper\Acl;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use Jsm\Component\Jsm\Administrator\Service\ReportService;
use Joomla\Application\WebApplicationInterface;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class ReportsController extends BaseController
{
    /**
     * CSV export of one report for a date range, or of the members as they are now (POST, CSRF token). Requires
     * both jsm.reports.view and jsm.export; every export is written to the audit log before any data is sent.
     */
    public function export(): void
    {
        $this->checkToken();

        $back = Route::_('index.php?option=com_jsm&view=reports', false);
        $user = $this->app->getIdentity();

        if (!$user->authorise('jsm.reports.view', 'com_jsm') || !$user->authorise((string) Acl::actionFor('reports.export'), 'com_jsm')) {
            $this->setRedirect($back, Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        $input       = $this->input;
        $type        = $input->getCmd('type');
        $from        = $input->getString('from');
        $to          = $input->getString('to');
        $granularity = $input->getCmd('granularity', 'month');
        $zone        = new \DateTimeZone((string) $this->app->get('offset', 'UTC'));

        if (!isset(ReportService::EXPORTS[$type]) || !\in_array($granularity, ReportService::GRANULARITIES, true)) {
            $this->setRedirect($back, Text::_('COM_JSM_ERROR_REPORT_TYPE'), 'error');

            return;
        }

        try {
            $range = ReportService::range($from, $to, $zone);
        } catch (ValidationException $e) {
            $this->setRedirect($back, Text::_((string) (array_values($e->errors)[0] ?? 'COM_JSM_ERROR_REPORT_DATE')), 'error');

            return;
        }

        $app = $this->app;

        if (!$app instanceof WebApplicationInterface) {
            return;
        }

        $services = Services::get();
        $scope    = ReportService::scope($input->getCmd('scope', 'current'));
        $snapshot = \in_array($type, ReportService::SNAPSHOT_EXPORTS, true);
        $payload  = ['type' => $type, 'from' => $from, 'to' => $to, 'granularity' => $granularity, 'zone' => $zone->getName()];

        if ($snapshot) {
            $payload += ['snapshot' => true, 'scope' => $scope];
        }

        $services->auditLog()->record('report.export', 'report', null, AuditLogService::ACTOR_ADMIN, (int) $user->id, null, $payload);

        // A snapshot is named after who it covers and the day it was taken, not after the date range.
        $period = $snapshot
            ? $scope . '-' . $services->clock()->now()->setTimezone($zone)->format('Ymd')
            : str_replace('-', '', $from) . '-' . str_replace('-', '', $to);
        $file   = 'jsm-' . ReportService::EXPORTS[$type] . '-' . $period . '.csv';
        $app->setHeader('Content-Type', 'text/csv; charset=utf-8', true);
        $app->setHeader('Content-Disposition', 'attachment; filename="' . $file . '"', true);
        $app->setHeader('Cache-Control', 'no-store, max-age=0', true);
        $app->setHeader('X-Content-Type-Options', 'nosniff', true);
        $app->sendHeaders();

        // UTF-8 BOM so spreadsheet apps read Thai text correctly.
        echo "\xEF\xBB\xBF";

        foreach ($services->reports()->export($type, $range, $zone, $granularity, $scope) as $row) {
            echo CsvCell::line($row);
        }

        $app->close();
    }
}
