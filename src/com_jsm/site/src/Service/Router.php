<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\Service;

use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Categories\CategoryFactoryInterface;
use Joomla\CMS\Component\Router\RouterView;
use Joomla\CMS\Component\Router\RouterViewConfiguration;
use Joomla\CMS\Component\Router\Rules\MenuRules;
use Joomla\CMS\Component\Router\Rules\NomenuRules;
use Joomla\CMS\Component\Router\Rules\StandardRules;
use Joomla\CMS\Menu\AbstractMenu;
use Joomla\Database\DatabaseInterface;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * SEF router. Constructor signature fixed by Joomla\CMS\Component\Router\RouterFactory::createRouter().
 */
class Router extends RouterView
{
    /** Kept for category routes added in later phases. */
    protected ?CategoryFactoryInterface $categoryFactory;

    protected ?DatabaseInterface $db;

    public function __construct(SiteApplication $app, AbstractMenu $menu, ?CategoryFactoryInterface $categoryFactory, ?DatabaseInterface $db)
    {
        $this->categoryFactory = $categoryFactory;
        $this->db              = $db;

        $this->registerView(new RouterViewConfiguration('member'));
        $this->registerView(new RouterViewConfiguration('profile'));
        $this->registerView(new RouterViewConfiguration('checkout'));
        $this->registerView(new RouterViewConfiguration('change'));

        $orders = new RouterViewConfiguration('orders');
        $this->registerView($orders);
        $this->registerView((new RouterViewConfiguration('order'))->setKey('id')->setParent($orders));

        $payments = new RouterViewConfiguration('payments');
        $this->registerView($payments);
        $this->registerView((new RouterViewConfiguration('payment'))->setKey('id')->setParent($payments));
        $this->registerView(new RouterViewConfiguration('paymentresult'));
        $this->registerView(new RouterViewConfiguration('downloads'));
        $this->registerView(new RouterViewConfiguration('donate'));

        $plans = new RouterViewConfiguration('plans');
        $this->registerView($plans);
        $this->registerView((new RouterViewConfiguration('plan'))->setKey('id')->setParent($plans));

        parent::__construct($app, $menu);

        $this->attachRule(new MenuRules($this));
        $this->attachRule(new StandardRules($this));
        $this->attachRule(new NomenuRules($this));
    }

    /**
     * @param string|int          $id    plan id, optionally "id:alias"
     * @param array<string,mixed> $query
     * @return array<int,string>
     */
    public function getPlanSegment($id, $query): array
    {
        $id = (string) $id;

        if (!str_contains($id, ':')) {
            $planId = (int) $id;
            $alias  = $this->lookupAlias($planId);
            $id     = $planId . ($alias !== '' ? ':' . $alias : '');
        }

        [$planId] = explode(':', $id, 2);

        return [(int) $planId => $id];
    }

    /**
     * Segments look like "12-gold-monthly"; the numeric prefix is authoritative.
     *
     * @param string              $segment
     * @param array<string,mixed> $query
     */
    public function getPlanId($segment, $query): int|false
    {
        $id = (int) $segment;

        return $id > 0 ? $id : false;
    }

    /**
     * Order URLs carry only the numeric id (no order number in the path).
     *
     * @param string|int          $id
     * @param array<string,mixed> $query
     * @return array<int,string>
     */
    public function getOrderSegment($id, $query): array
    {
        $id = (int) $id;

        return [$id => (string) $id];
    }

    /**
     * @param string              $segment
     * @param array<string,mixed> $query
     */
    public function getOrderId($segment, $query): int|false
    {
        return ctype_digit((string) $segment) && (int) $segment > 0 ? (int) $segment : false;
    }

    /**
     * Payment URLs carry only the numeric id.
     *
     * @param string|int          $id
     * @param array<string,mixed> $query
     * @return array<int,string>
     */
    public function getPaymentSegment($id, $query): array
    {
        return $this->getOrderSegment($id, $query);
    }

    /**
     * @param string              $segment
     * @param array<string,mixed> $query
     */
    public function getPaymentId($segment, $query): int|false
    {
        return $this->getOrderId($segment, $query);
    }

    private function lookupAlias(int $planId): string
    {
        if ($this->db === null || $planId <= 0) {
            return '';
        }

        return (string) $this->db->setQuery(
            $this->db->createQuery()
                ->select($this->db->quoteName('alias'))
                ->from($this->db->quoteName('#__jsm_plans'))
                ->where($this->db->quoteName('id') . ' = :id')
                ->bind(':id', $planId, ParameterType::INTEGER)
        )->loadResult();
    }
}
