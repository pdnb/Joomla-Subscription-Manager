<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\View\Order;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\OrderType;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Administrator\Helper\ToolbarFor;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\GenericDataException;
use Joomla\CMS\MVC\View\HtmlView as BaseHtmlView;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Toolbar\ToolbarHelper;
use Joomla\Database\ParameterType;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Read-only order detail: price snapshot, coupon, payments, member and subscription links. */
class HtmlView extends BaseHtmlView
{
    protected object $order;

    /** The plan line; null for a donation. */
    protected ?object $item = null;

    /** The donor's details of a donation order. */
    protected ?object $donation = null;

    /** @var list<object> */
    protected array $payments = [];

    protected ?object $customer = null;

    /** @var array<int, object> receipt (id, number) by payment id */
    protected array $receipts = [];

    protected bool $canCancel = false;

    public function display($tpl = null): void
    {
        $services = Services::get();
        $orders   = $services->orders();
        $id       = Factory::getApplication()->getInput()->getInt('id');

        try {
            $this->order = $orders->get($id);

            if ($this->order->order_type === OrderType::Donation->value) {
                $this->donation = $services->donations()->forOrder($id);
            } else {
                $this->item = $orders->item($id);
            }
        } catch (NotFoundException) {
            throw new GenericDataException(Text::_('COM_JSM_ERROR_ORDER_NOT_FOUND'), 404);
        }

        $this->payments = $orders->payments($id);
        $this->receipts = $services->receipts()->byPayments(array_map(static fn (object $p): int => (int) $p->id, $this->payments));
        $db             = $services->db();
        $uid            = (int) $this->order->user_id;
        $this->customer = $db->setQuery(
            $db->createQuery()->select($db->quoteName(['id', 'name', 'email']))->from($db->quoteName('#__users'))
                ->where($db->quoteName('id') . ' = :uid')->bind(':uid', $uid, ParameterType::INTEGER)
        )->loadObject() ?: null;

        $this->canCancel = $this->order->status === 'pending'
            && $this->getCurrentUser()->authorise('jsm.subscription.manage', 'com_jsm')
            && !$orders->hasPaymentInFlight($id);
        $this->getDocument()->getWebAssetManager()->useStyle('com_jsm.admin');

        ToolbarHelper::title(Text::sprintf('COM_JSM_ORDER_DETAIL', $this->order->order_number), 'cart');
        ToolbarFor::document($this->getDocument())->linkButton('back', 'JTOOLBAR_BACK')
            ->url(Route::_('index.php?option=com_jsm&view=orders'))->icon('icon-arrow-left');

        parent::display($tpl);
    }
}
