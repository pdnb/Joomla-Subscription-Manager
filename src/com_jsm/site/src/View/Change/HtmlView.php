<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Site\View\Change;

use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\StateConflictException;
use Jsm\Component\Jsm\Administrator\Domain\ValidationException;
use Jsm\Component\Jsm\Administrator\Helper\Services;
use Jsm\Component\Jsm\Site\View\MemberPage;
use Joomla\CMS\Language\Text;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/** Plan change for one of the member's subscriptions: choose a plan, see the prorated price, confirm. */
class HtmlView extends MemberPage
{
    protected object $subscription;

    /** @var list<object> */
    protected array $plans = [];

    /** @var array{direction: string, current: object, plan: object, terms: \Jsm\Component\Jsm\Administrator\Domain\PlanTerms, credit: \Jsm\Component\Jsm\Administrator\Domain\Money, total: \Jsm\Component\Jsm\Administrator\Domain\Money}|null */
    protected ?array $preview = null;

    protected ?string $error = null;

    public function display($tpl = null): void
    {
        $this->prepare('change', 'COM_JSM_CHANGE_PLAN_TITLE');
        $services = Services::get();
        $input    = $this->app->getInput();
        $id       = $input->getInt('id');
        $planId   = $input->getInt('plan_id');

        try {
            $this->subscription = $services->subscriptions()->getForUser($id, $this->buyer->userId);
        } catch (NotFoundException) {
            throw new \RuntimeException(Text::_('COM_JSM_ERROR_SUBSCRIPTION_NOT_FOUND'), 404);
        }

        $current     = (int) $this->subscription->plan_id;
        $this->plans = array_values(array_filter(
            $services->planCatalog()->listPublished($this->buyer->accessLevels, $this->buyer->language),
            static fn (object $p): bool => (int) $p->id !== $current
        ));

        if ($planId > 0) {
            try {
                $this->preview = $services->checkout()->previewPlanChange($this->buyer, $id, $planId);
            } catch (ValidationException $e) {
                $this->error = implode(' ', array_map(static fn (string $k): string => Text::_($k), $e->errors));
            } catch (StateConflictException | NotFoundException $e) {
                $this->error = Text::_($e->getMessage());
            }
        }

        parent::display($tpl);
    }
}
