<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Model;

use Jsm\Component\Jsm\Administrator\Service\ListQueries;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Factory\MVCFactoryInterface;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\Database\QueryInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

class DonationsModel extends ListModel
{
    private const FILTERS = ['search', 'status', 'date_from', 'date_to'];

    /**
     * @param array<string,mixed> $config
     */
    public function __construct($config = [], ?MVCFactoryInterface $factory = null)
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = [...ListQueries::DONATION_ORDERING, ...self::FILTERS];
        }

        parent::__construct($config, $factory);
    }

    protected function populateState($ordering = 'd.id', $direction = 'DESC'): void
    {
        parent::populateState($ordering, $direction);
    }

    protected function getStoreId($id = ''): string
    {
        foreach (self::FILTERS as $filter) {
            $id .= ':' . $this->getState('filter.' . $filter);
        }

        return parent::getStoreId($id);
    }

    /** @return array<string, string> filters, ordering and direction from the user state */
    public function currentFilters(): array
    {
        $f = [];

        foreach (self::FILTERS as $filter) {
            $f[$filter] = (string) $this->getState('filter.' . $filter, '');
        }

        return $f + [
            'ordering'  => (string) $this->getState('list.ordering', 'd.id'),
            'direction' => (string) $this->getState('list.direction', 'DESC'),
        ];
    }

    /** @return list<object> per currency: the number and net amount of the paid donations in the filtered list */
    public function getSums(): array
    {
        $db = $this->getDatabase();

        return $db->setQuery(ListQueries::donationSums($db, $this->currentFilters(), self::zone()))->loadObjectList();
    }

    protected function getListQuery(): QueryInterface
    {
        return ListQueries::donations($this->getDatabase(), $this->currentFilters(), self::zone());
    }

    /** The date filters are days in the site time zone, as in the reports. */
    public static function zone(): \DateTimeZone
    {
        return new \DateTimeZone((string) Factory::getApplication()->get('offset', 'UTC'));
    }
}
