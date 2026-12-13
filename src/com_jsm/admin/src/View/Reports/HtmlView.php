<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Reports;

use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Jsm\Component\Jsm\Administrator\Service\ReportService;
use Joomla\CMS\Access\Exception\NotAllowed;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Toolbar\ToolbarHelper;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Revenue, payment, subscription and member reports for a date range (site time zone), with CSV exports. */
class HtmlView extends BaseHtmlView
{
    protected string $from = '';
    protected string $to = '';
    protected string $granularity = 'month';
    protected string $zoneName = 'UTC';
    protected bool $canExport = false;
    protected string $scope = 'current';
    protected string $countryField = '';

    /** @var array<string, mixed> */
    protected array $report = [];

    /** @var array{field_found: bool, total: int, types: list<array{id: int, title: string}>, countries: list<array{code: string, country: string, recognised: bool, total: int, by_type: array<int, int>}>} */
    protected array $byCountry = ['field_found' => false, 'total' => 0, 'types' => [], 'countries' => []];

    public function display($tpl = null): void
    {
        $user = $this->getCurrentUser();

        if (!$user->authorise('jsm.reports.view', 'com_jsm')) {
            throw new NotAllowed(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        $app            = Factory::getApplication();
        $zone           = new \DateTimeZone((string) $app->get('offset', 'UTC'));
        $this->zoneName = $zone->getName();
        $services       = Services::get();
        $reports        = $services->reports();
        [$from, $to]    = ReportService::defaultDates($services->clock()->now(), $zone);
        $input          = $app->getInput();
        $this->from     = $input->getString('from', $from);
        $this->to       = $input->getString('to', $to);
        $granularity    = $input->getCmd('granularity', 'month');
        $this->granularity = \in_array($granularity, ReportService::GRANULARITIES, true) ? $granularity : 'month';

        try {
            $range = ReportService::range($this->from, $this->to, $zone);
        } catch (ValidationException $e) {
            $app->enqueueMessage(Text::_((string) (array_values($e->errors)[0] ?? 'COM_JSM_ERROR_REPORT_DATE')), 'warning');
            [$this->from, $this->to] = [$from, $to];
            $range = ReportService::range($from, $to, $zone);
        }

        $this->canExport = $user->authorise('jsm.export', 'com_jsm');
        $this->report    = [
            'revenue'   => $reports->revenue($range),
            'periods'   => $reports->revenueByPeriod($range, $zone, $this->granularity),
            'plans'     => $reports->revenueByPlan($range),
            'methods'   => $reports->revenueByMethod($range),
            'refunds'   => $reports->refundsMade($range),
            'statuses'  => $reports->paymentsByStatus($range),
            'movement'  => $reports->subscriptionMovement($range),
            'byPlan'    => $reports->subscriptionsByPlan(),
            'members'   => $reports->members($range),
            'donations' => $reports->donationTotals($range),
            'donationPeriods' => $reports->donationsByPeriod($range, $zone, $this->granularity),
        ];

        $this->scope        = ReportService::scope($input->getCmd('scope', 'current'));
        $this->countryField = $services->settings()->fieldCountry;
        $this->byCountry    = $reports->membersByCountryAndType($this->scope);

        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');
        ToolbarHelper::title(Text::_('COM_JSM_REPORTS_TITLE'), 'chart');

        if ($user->authorise('core.admin', 'com_jsm') || $user->authorise('core.options', 'com_jsm')) {
            ToolbarFor::document($this->getDocument())->preferences('com_jsm');
        }

        parent::display($tpl);
    }
}
