<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Model;

use Jsm\Component\Jsm\Administrator\Service\ListQueries;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\Database\QueryInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class PlansModel extends ListModel
{
    /**
     * @param array<string,mixed> $config
     */
    public function __construct($config = [], ?MVCFactoryInterface $factory = null)
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = [...ListQueries::PLAN_ORDERING, 'state', 'plan_type', 'category_id'];
        }

        parent::__construct($config, $factory);
    }

    protected function populateState($ordering = 'p.ordering', $direction = 'ASC'): void
    {
        parent::populateState($ordering, $direction);
    }

    protected function getStoreId($id = ''): string
    {
        $id .= ':' . $this->getState('filter.search') . ':' . $this->getState('filter.state')
            . ':' . $this->getState('filter.plan_type') . ':' . $this->getState('filter.category_id');

        return parent::getStoreId($id);
    }

    protected function getListQuery(): QueryInterface
    {
        return ListQueries::plans($this->getDatabase(), [
            'search'      => (string) $this->getState('filter.search', ''),
            'state'       => (string) $this->getState('filter.state', ''),
            'plan_type'   => (string) $this->getState('filter.plan_type', ''),
            'category_id' => (int) $this->getState('filter.category_id', 0),
            'ordering'    => (string) $this->getState('list.ordering', 'p.ordering'),
            'direction'   => (string) $this->getState('list.direction', 'ASC'),
        ]);
    }
}
