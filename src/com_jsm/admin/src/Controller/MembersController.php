<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Controller;

use Jsm\Component\Jsm\Administrator\Domain\CsvCell;
use Jsm\Component\Jsm\Administrator\Helper\Acl;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Model\MembersModel;
use Jsm\Component\Jsm\Administrator\Service\AuditLogService;
use Jsm\Component\Jsm\Administrator\Service\ListQueries;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Controller\AdminController;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Router\Route;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class MembersController extends AdminController
{
    /** @var string */
    protected $text_prefix = 'COM_JSM_MEMBERS';

    /**
     * @param array<string,mixed> $config
     */
    public function getModel($name = 'Member', $prefix = 'Administrator', $config = ['ignore_request' => true]): BaseDatabaseModel|false
    {
        return parent::getModel($name, $prefix, $config);
    }

    /** CSV export of the currently filtered member list. Requires jsm.export. */
    public function export(): void
    {
        $this->checkToken();

        $user = $this->app->getIdentity();

        if (!$user->authorise((string) Acl::actionFor('members.export'), 'com_jsm')) {
            $this->setRedirect(Route::_('index.php?option=com_jsm&view=members', false), Text::_('JLIB_APPLICATION_ERROR_ACCESS_FORBIDDEN'), 'error');

            return;
        }

        /** @var MembersModel $list */
        $list    = $this->getModel('Members', 'Administrator', ['ignore_request' => false]);
        $list->getState(); // populate filters from the user's session
        $filters = $list->currentFilters();
        $services = Services::get();
        $db       = $services->db();
        $rows     = $db->setQuery(ListQueries::members($db, $filters))->loadObjectList();

        $services->auditLog()->record('member.export', 'member', null, AuditLogService::ACTOR_ADMIN, (int) $user->id, null, ['rows' => \count($rows), 'filters' => $filters]);

        $this->app->setHeader('Content-Type', 'text/csv; charset=utf-8', true);
        $this->app->setHeader('Content-Disposition', 'attachment; filename="jsm-members-' . gmdate('Ymd-His') . '.csv"', true);
        $this->app->setHeader('Cache-Control', 'no-store, max-age=0', true);
        $this->app->sendHeaders();

        // UTF-8 BOM so spreadsheet apps read Thai names correctly.
        echo "\xEF\xBB\xBF" . CsvCell::line(['id', 'user_id', 'name', 'username', 'email', 'status', 'phone', 'company', 'active_subscriptions', 'created_utc']);

        foreach ($rows as $r) {
            echo CsvCell::line([$r->id, $r->user_id, $r->name, $r->username, $r->email, $r->status, $r->phone, $r->company, $r->active_count, $r->created]);
        }

        $this->app->close();
    }
}
