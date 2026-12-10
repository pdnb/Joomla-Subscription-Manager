<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Table;

use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseInterface;
use Joomla\Event\DispatcherInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Used by AdminModel for load / publish / check-in only. All writes of plan content go through
 * PlanService (validation, features, audit, transaction).
 */
class PlanTable extends Table
{
    /** @var bool */
    protected $_supportNullValue = true;

    public function __construct(DatabaseInterface $db, ?DispatcherInterface $dispatcher = null)
    {
        $this->typeAlias = 'com_jsm.plan';
        $this->setColumnAlias('published', 'state');
        parent::__construct('#__jsm_plans', 'id', $db, $dispatcher);
    }
}
