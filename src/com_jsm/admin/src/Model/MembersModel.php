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

class MembersModel extends ListModel
{
    /**
     * @param array<string,mixed> $config
     */
    public function __construct($config = [], ?MVCFactoryInterface $factory = null)
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = [...ListQueries::MEMBER_ORDERING, 'status', 'subscription'];
        }

        parent::__construct($config, $factory);
    }

    protected function populateState($ordering = 'm.id', $direction = 'DESC'): void
    {
        parent::populateState($ordering, $direction);
    }

    protected function getStoreId($id = ''): string
    {
        $id .= ':' . $this->getState('filter.search') . ':' . $this->getState('filter.status') . ':' . $this->getState('filter.subscription');

        return parent::getStoreId($id);
    }

    /** @return array{search: string, status: string, subscription: string, ordering: string, direction: string} */
    public function currentFilters(): array
    {
        return [
            'search'       => (string) $this->getState('filter.search', ''),
            'status'       => (string) $this->getState('filter.status', ''),
            'subscription' => (string) $this->getState('filter.subscription', ''),
            'ordering'     => (string) $this->getState('list.ordering', 'm.id'),
            'direction'    => (string) $this->getState('list.direction', 'DESC'),
        ];
    }

    protected function getListQuery(): QueryInterface
    {
        return ListQueries::members($this->getDatabase(), $this->currentFilters());
    }
}
