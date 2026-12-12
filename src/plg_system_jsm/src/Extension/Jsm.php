<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\System\Jsm\Extension;

use Jsm\Component\Jsm\Administrator\Access\AccessGate;
use Jsm\Component\Jsm\Administrator\Domain\AccessDecision;
use Jsm\Component\Jsm\Administrator\Domain\NotFoundException;
use Jsm\Component\Jsm\Administrator\Domain\ResourceType;
use Jsm\Component\Jsm\Administrator\Domain\RestrictionMode;
use Jsm\Component\Jsm\Administrator\Extension\JsmComponent;
use Jsm\Component\Jsm\Administrator\Helper\JsmHtml;
use Jsm\Component\Jsm\Administrator\Service\SubscriptionAccessService;
use Joomla\Application\WebApplicationInterface;
use Joomla\CMS\Access\Access;
use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Document\FeedDocument;
use Joomla\CMS\Event\Application\AfterDispatchEvent;
use Joomla\CMS\Event\Application\AfterRenderEvent;
use Joomla\CMS\Event\Application\AfterRouteEvent;
use Joomla\CMS\Event\Model\PrepareFormEvent;
use Joomla\CMS\Event\Module\AfterCleanModuleListEvent;
use Joomla\CMS\Event\PageCache\IsExcludedEvent;
use Joomla\CMS\Event\User\AfterDeleteEvent;
use Joomla\CMS\Event\User\AfterLoginEvent;
use Joomla\CMS\Event\User\AfterSaveEvent;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Menu\MenuItem;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Router\Router;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Joomla integration of JSM (events verified against Joomla 6.0 libraries/src/Event):
 *
 * - user lifecycle: a deleted Joomla user keeps their member row, flagged user_deleted;
 * - menu items: protected items in "hide" mode are removed from menus, and the destination of every protected
 *   item is refused on its own, whichever Itemid (or none) the request uses;
 * - articles and categories reached by URL: a protected category in "full" mode, a rule's redirect, and
 *   non-HTML formats are refused here; the page text itself is handled by the content plugin;
 * - modules: protected modules are removed before rendering (onAfterCleanModuleList), so nothing is cached for them;
 * - feeds: items for articles the reader may not open lose their description;
 * - caching: pages that involved protected content are excluded from the page cache and sent uncacheable.
 */
final class Jsm extends CMSPlugin implements SubscriberInterface
{
    private const MARKER = 'jsm_locked';

    /** User state: plan chosen by a guest on the way to login; offered on the registration form. */
    public const STATE_PLAN = 'com_jsm.signup_plan';

    /** User state: plan to send the signed-in user to checkout for, once. */
    private const STATE_REDIRECT = 'com_jsm.signup_redirect';

    private const PLAN_LIFETIME_DAYS = 30;

    /** Pages that must stay reachable for the redirect after a refusal. */
    private const ALWAYS_OPEN = ['com_users' => null, 'com_jsm' => ['plans', 'plan']];

    private ?SubscriptionAccessService $access = null;

    private bool $feedFilter = false;

    /** @return array<string, string> */
    public static function getSubscribedEvents(): array
    {
        return [
            'onUserAfterDelete'      => 'onUserAfterDelete',
            'onContentPrepareForm'   => 'onContentPrepareForm',
            'onUserAfterSave'        => 'onUserAfterSave',
            'onUserAfterLogin'       => 'onUserAfterLogin',
            'onAfterRoute'           => 'onAfterRoute',
            'onAfterCleanModuleList' => 'onAfterCleanModuleList',
            'onAfterDispatch'        => 'onAfterDispatch',
            'onAfterRender'          => 'onAfterRender',
            'onPageCacheIsExcluded'  => 'onPageCacheIsExcluded',
        ];
    }

    /**
     * A deleted Joomla user keeps their member row (orders/payments/invoices reference it) but it is
     * flagged user_deleted, which ends portal access and is irreversible.
     */
    public function onUserAfterDelete(AfterDeleteEvent $event): void
    {
        if (!$event->getDeletingResult()) {
            return;
        }

        $userId = (int) ($event->getUser()['id'] ?? 0);

        if ($userId <= 0) {
            return;
        }

        try {
            $component = $this->getApplication()->bootComponent('com_jsm');

            if ($component instanceof JsmComponent) {
                $component->getServices()->members()->markUserDeleted($userId);
            }
        } catch (\Throwable $e) {
            // Never block Joomla's own user deletion; record the failure for the administrator.
            Log::add('JSM: could not flag member for deleted user ' . $userId . ': ' . $e->getMessage(), Log::ERROR, 'jsm');
        }
    }

    public function onAfterRoute(AfterRouteEvent $event): void
    {
        $app = $this->getApplication();

        if ($app instanceof SiteApplication) {
            $this->redirectToCheckout($app);
        }

        $access = $this->access();

        if (!$app instanceof SiteApplication || $access === null || !$access->hasRules(ResourceType::Article, ResourceType::Category, ResourceType::Menu)) {
            return;
        }

        $user   = $app->getIdentity();
        $userId = $user !== null ? (int) $user->id : 0;
        $bypass = AccessGate::canBypass($user);
        $input  = $app->getInput();
        $option = $input->getCmd('option', '');
        $view   = $input->getCmd('view', '');
        $format = $input->getCmd('format', 'html');

        if (\array_key_exists($option, self::ALWAYS_OPEN) && (self::ALWAYS_OPEN[$option] === null || \in_array($view, self::ALWAYS_OPEN[$option], true))) {
            $this->hideMenuItems($app, $access, $userId, $bypass);

            return;
        }

        // 1. Menu items: the active one, and any protected item whose destination this request reproduces.
        if ($access->hasRules(ResourceType::Menu)) {
            $menu   = $app->getMenu();
            $active = $menu->getActive();
            $ids    = $access->restrictedIds(ResourceType::Menu);

            foreach ($ids as $menuId) {
                $item = $menu->getItem($menuId);

                if (!$item instanceof MenuItem) {
                    continue;
                }

                $isActive = $active !== null && (int) $active->id === $menuId;

                if (!$isActive && !$this->sameDestination($item, $input->getArray())) {
                    continue;
                }

                $decision = $access->canAccessResource($userId, ResourceType::Menu, $menuId, $bypass);
                AccessGate::markProtected();

                if (!$decision->granted) {
                    $this->refuse($decision, $format);

                    return;
                }
            }

            $this->hideMenuItems($app, $access, $userId, $bypass);
        }

        // 2. Articles and categories reached directly.
        if ($option !== 'com_content') {
            return;
        }

        $id = $input->getInt('id', 0);

        if ($view === 'article' && $id > 0) {
            $decision = $access->canAccessResource($userId, ResourceType::Article, $id, $bypass, $input->getInt('catid', 0) ?: null);

            if ($decision->isProtected()) {
                AccessGate::markProtected();

                if (!$decision->granted && ($format !== 'html' || ($decision->restriction->redirectUrl ?? '') !== '')) {
                    $this->refuse($decision, $format);

                    return;
                }
            }
        }

        if ($view === 'category' && $id > 0) {
            $decision = $access->canAccessResource($userId, ResourceType::Category, $id, $bypass);

            if ($decision->isProtected()) {
                AccessGate::markProtected();

                if (!$decision->granted && ($decision->restriction?->mode === RestrictionMode::Full || ($decision->restriction->redirectUrl ?? '') !== '')) {
                    $this->refuse($decision, $format);

                    return;
                }
            }
        }

        if ($format === 'feed') {
            $this->watchFeedLinks($access, $userId, $bypass);
        }
    }

    /**
     * Adds the optional "membership plan" list to the Joomla registration form. The list holds the plans the public
     * can see right now (published, guest/public view levels, current language); with none, the form is untouched.
     */
    public function onContentPrepareForm(PrepareFormEvent $event): void
    {
        $app = $this->getApplication();

        if (!$app instanceof SiteApplication || $event->getForm()->getName() !== 'com_users.registration') {
            return;
        }

        try {
            $services = AccessGate::services($app);

            if ($services === null) {
                return;
            }

            $plans = $services->planCatalog()->listPublished(self::guestLevels(), self::language($app));

            if ($plans === []) {
                return;
            }

            AccessGate::loadLanguage($app);
            $this->loadLanguage();

            $wanted   = $app->getInput()->getInt('plan_id', 0) ?: (int) $app->getUserState(self::STATE_PLAN, 0);
            $ids      = array_map(static fn (object $p): int => (int) $p->id, $plans);
            $selected = \in_array($wanted, $ids, true) ? $wanted : 0;
            $esc      = static fn (string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');

            $options = '<option value="0">' . $esc(Text::_('PLG_SYSTEM_JSM_REGISTER_PLAN_NONE')) . '</option>';

            foreach ($plans as $plan) {
                $price = $plan->plan_type === 'free' || (float) $plan->price === 0.0
                    ? Text::_('COM_JSM_PRICE_FREE')
                    : html_entity_decode(JsmHtml::money((string) $plan->price, (string) $plan->currency), ENT_QUOTES, 'UTF-8');
                $options .= '<option value="' . (int) $plan->id . '">' . $esc((string) $plan->title . ' (' . $price . ')') . '</option>';
            }

            $event->getForm()->load(
                '<form><fields name="jsm"><fieldset name="jsm" label="PLG_SYSTEM_JSM_REGISTER_FIELDSET">'
                . '<field name="plan_id" type="list" label="PLG_SYSTEM_JSM_REGISTER_PLAN_LABEL" description="PLG_SYSTEM_JSM_REGISTER_PLAN_DESC"'
                . ' default="' . $selected . '" filter="integer">' . $options . '</field>'
                . '</fieldset></fields></form>'
            );
        } catch (\Throwable $e) {
            Log::add('JSM: registration plan list unavailable: ' . $e->getMessage(), Log::ERROR, 'jsm');
        }
    }

    /**
     * Remembers the plan chosen on the registration form and, when Joomla does not require activation, signs the new
     * user in (as J3 did) so the next page can send them to checkout. It never redirects here: Joomla still sends
     * its registration mails after this event. Any JSM failure is logged and must not break account creation.
     */
    public function onUserAfterSave(AfterSaveEvent $event): void
    {
        $app = $this->getApplication();

        if (!$app instanceof SiteApplication || !$event->getIsNew() || !$event->getSavingResult()) {
            return;
        }

        $input = $app->getInput();

        // By the time the user is saved, Joomla's dispatcher has split "registration.register" into the controller and
        // the bare task "register" in the input; accept either form.
        if ($input->getMethod() !== 'POST' || $input->getCmd('option', '') !== 'com_users' || !\in_array(strtolower($input->getCmd('task', '')), ['registration.register', 'register'], true)) {
            return;
        }

        try {
            $user   = $event->getUser();
            $userId = (int) ($user['id'] ?? 0);
            $jform  = $input->post->get('jform', [], 'array');
            $jsm    = \is_array($user['jsm'] ?? null) ? $user['jsm'] : (\is_array($jform['jsm'] ?? null) ? $jform['jsm'] : []);
            $planId = (int) ($jsm['plan_id'] ?? 0);

            if ($userId <= 0 || $planId <= 0) {
                return;
            }

            $services = AccessGate::services($app);

            if ($services === null || !$services->members()->rememberSignupPlan($userId, $planId, self::guestLevels(), self::language($app))) {
                return;
            }

            $password = (string) ($jform['password1'] ?? '');

            // The event's user array may not carry "block"; read the saved account instead.
            $saved = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($userId);

            if ((int) ComponentHelper::getParams('com_users')->get('useractivation') === 0 && (int) $saved->id === $userId && (int) $saved->block === 0 && $password !== '') {
                $app->login(['username' => (string) ($user['username'] ?? ''), 'password' => $password], ['silent' => true]);
            }
        } catch (\Throwable $e) {
            Log::add('JSM: could not record the registration plan: ' . $e->getMessage(), Log::ERROR, 'jsm');
        }
    }

    /**
     * The first login of a user with a remembered plan flags a one-time redirect to checkout for it (see
     * redirectToCheckout). The plan is used once and expires after 30 days; a member who already holds it, or
     * is suspended, is not sent.
     */
    public function onUserAfterLogin(AfterLoginEvent $event): void
    {
        $app = $this->getApplication();

        if (!$app instanceof SiteApplication) {
            return;
        }

        try {
            $user = $event->getOptions()['user'] ?? null;

            if (!$user instanceof User || $user->guest || (int) $user->id <= 0) {
                return;
            }

            $services = AccessGate::services($app);

            if ($services === null) {
                return;
            }

            $members = $services->members();
            $planId  = $members->takeSignupPlan((int) $user->id, $services->clock()->now()->modify('-' . self::PLAN_LIFETIME_DAYS . ' days'));

            if ($planId === null || $members->holdsPlan((int) $user->id, $planId) || !$members->isActiveOrNew((int) $user->id)) {
                return;
            }

            // Only if the plan can still be bought by this user.
            $services->planCatalog()->getPublished($planId, array_values(array_map('intval', $user->getAuthorisedViewLevels())), self::language($app));
            $app->setUserState(self::STATE_REDIRECT, $planId);
        } catch (NotFoundException) {
            // The plan was withdrawn since registration: nothing to offer.
        } catch (\Throwable $e) {
            Log::add('JSM: could not prepare the checkout redirect: ' . $e->getMessage(), Log::ERROR, 'jsm');
        }
    }

    /** Sends a signed-in user to checkout once for the plan they chose when registering. */
    private function redirectToCheckout(SiteApplication $app): void
    {
        $planId = (int) $app->getUserState(self::STATE_REDIRECT, 0);

        if ($planId <= 0) {
            return;
        }

        $user  = $app->getIdentity();
        $input = $app->getInput();

        if ($user === null || $user->guest) {
            return;
        }

        // Not a page view we should interrupt: leave the flag for the next one.
        if (
            $input->getMethod() !== 'GET' || $input->getCmd('format', 'html') !== 'html' || $input->getCmd('task', '') !== ''
            || $input->getCmd('tmpl', '') === 'component'
        ) {
            return;
        }

        $checkout = $input->getCmd('option', '') === 'com_jsm' && $input->getCmd('view', '') === 'checkout';

        // The flag is cleared before redirecting, so the redirect happens once whatever follows.
        $app->setUserState(self::STATE_REDIRECT, null);

        if ($checkout) {
            return;
        }

        try {
            $services = AccessGate::services($app);
            $plan     = $services?->planCatalog()->getPublished($planId, array_values(array_map('intval', $user->getAuthorisedViewLevels())), self::language($app));
        } catch (\Throwable) {
            return;
        }

        if ($plan === null) {
            return;
        }

        $this->loadLanguage();
        $app->enqueueMessage(Text::sprintf('PLG_SYSTEM_JSM_REGISTER_COMPLETE_MEMBERSHIP', (string) $plan->title), 'notice');
        $app->setHeader('Cache-Control', 'no-store, private', true);
        $app->redirect(Route::_('index.php?option=com_jsm&view=checkout&plan_id=' . $planId, false), 303);
    }

    /** @return list<int> view levels of a visitor who is not signed in */
    private static function guestLevels(): array
    {
        return array_values(array_map('intval', Access::getAuthorisedViewLevels(0)));
    }

    private static function language(SiteApplication $app): ?string
    {
        return Multilanguage::isEnabled() ? $app->getLanguage()->getTag() : null;
    }

    /** Protected modules the visitor may not see are dropped before Joomla renders (or caches) them. */
    public function onAfterCleanModuleList(AfterCleanModuleListEvent $event): void
    {
        $app    = $this->getApplication();
        $access = $this->access();

        if (!$app->isClient('site') || $access === null || !$access->hasRules(ResourceType::Module)) {
            return;
        }

        $user    = $app->getIdentity();
        $userId  = $user !== null ? (int) $user->id : 0;
        $bypass  = AccessGate::canBypass($user);
        $modules = [];

        foreach ($event->getModules() as $key => $module) {
            $decision = $access->canAccessResource($userId, ResourceType::Module, (int) ($module->id ?? 0), $bypass);

            if ($decision->isProtected()) {
                AccessGate::markProtected();
            }

            if ($decision->granted) {
                $modules[$key] = $module;
            }
        }

        $event->updateModules($modules);
    }

    /** Feed items that link to an article the reader may not open keep their title and link only. */
    public function onAfterDispatch(AfterDispatchEvent $event): void
    {
        if (!$this->feedFilter) {
            return;
        }

        $app = $this->getApplication();

        if (!$app instanceof SiteApplication) {
            return;
        }

        $document = $app->getDocument();

        if (!$document instanceof FeedDocument) {
            return;
        }

        AccessGate::loadLanguage($app);

        foreach ($document->items as $item) {
            $link = (string) $item->link;

            if (!str_contains($link, self::MARKER . '=1')) {
                continue;
            }

            $item->description = '<p>' . htmlspecialchars(Text::_('COM_JSM_ACCESS_FEED_LOCKED'), ENT_QUOTES, 'UTF-8') . '</p>';
            $item->link        = self::stripMarker($link);
        }
    }

    /** Protected pages are never stored in a shared or browser cache. */
    public function onAfterRender(AfterRenderEvent $event): void
    {
        $app = $this->getApplication();

        if (!AccessGate::isProtected() || !$app instanceof WebApplicationInterface) {
            return;
        }

        $app->allowCache(false);
        $app->setHeader('Vary', 'Cookie', false);
    }

    /** System - Page Cache asks this for every page; protected pages are excluded. */
    public function onPageCacheIsExcluded(IsExcludedEvent $event): void
    {
        if (AccessGate::isProtected()) {
            $event->addResult(true);

            return;
        }

        $app    = $this->getApplication();
        $access = $this->access();

        if (!$app instanceof SiteApplication || $access === null || !$access->hasRules(ResourceType::Article, ResourceType::Category, ResourceType::Menu, ResourceType::Module)) {
            return;
        }

        $input = $app->getInput();
        $id    = $input->getInt('id', 0);
        $view  = $input->getCmd('view', '');
        $item  = $app->getMenu()->getActive();

        $protected = ($item !== null && \in_array((int) $item->id, $access->restrictedIds(ResourceType::Menu), true))
            || ($input->getCmd('option') === 'com_content' && $id > 0 && (
                ($view === 'article' && $access->getResourceRestriction(ResourceType::Article, $id) !== null)
                || ($view === 'category' && $access->getResourceRestriction(ResourceType::Category, $id) !== null)
            ));

        if ($protected) {
            $event->addResult(true);
        }
    }

    private function access(): ?SubscriptionAccessService
    {
        if ($this->access === null) {
            $app = $this->getApplication();

            try {
                $services     = $app !== null ? AccessGate::services($app) : null;
                $this->access = $services?->access();
            } catch (\Throwable $e) {
                Log::add('JSM access service unavailable: ' . $e->getMessage(), Log::ERROR, 'jsm');
            }
        }

        return $this->access;
    }

    /**
     * True when the request carries every variable of the menu item's link (option, view, id, layout…), i.e. it
     * would show the item's page under another Itemid or none.
     *
     * @param array<string, mixed> $request
     */
    private function sameDestination(MenuItem $item, array $request): bool
    {
        if ($item->type !== 'component' || ($item->query['option'] ?? '') === '') {
            return false;
        }

        foreach ($item->query as $key => $value) {
            if ($key === 'Itemid' || \is_array($value)) {
                continue;
            }

            $actual = $request[$key] ?? null;

            if (\is_array($actual) || (string) $actual !== (string) $value) {
                // ids may arrive as "12:alias"
                if (!(\is_string($actual) && (int) $actual > 0 && (string) (int) $actual === (string) $value)) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Menu items in "hide" mode disappear from menu modules: their access level is set to none for this request. */
    private function hideMenuItems(SiteApplication $app, SubscriptionAccessService $access, int $userId, bool $bypass): void
    {
        $menu = $app->getMenu();

        if (!$access->hasRules(ResourceType::Menu)) {
            return;
        }

        foreach ($access->restrictedIds(ResourceType::Menu) as $menuId) {
            $decision = $access->canAccessResource($userId, ResourceType::Menu, $menuId, $bypass);
            $item     = $menu->getItem($menuId);

            if ($item instanceof MenuItem && !$decision->granted && $decision->restriction?->mode === RestrictionMode::Hide) {
                // No view level has id -1, so SiteMenu::getItems() (used by mod_menu, breadcrumbs…) skips it.
                $item->access = -1;
            }
        }
    }

    /** Marks links to locked articles built while the feed renders, so onAfterDispatch can find those items. */
    private function watchFeedLinks(SubscriptionAccessService $access, int $userId, bool $bypass): void
    {
        $router = Factory::getContainer()->get('SiteRouter');

        if (!$router instanceof Router) {
            return;
        }

        $router->attachBuildRule(
            static function ($router, $uri) use ($access, $userId, $bypass): void {
                if (!$uri instanceof Uri || $uri->getVar('option') !== 'com_content' || $uri->getVar('view') !== 'article') {
                    return;
                }

                $decision = $access->canAccessResource($userId, ResourceType::Article, (int) $uri->getVar('id'), $bypass, (int) $uri->getVar('catid') ?: null);

                if ($decision->isProtected() && !$decision->granted) {
                    $uri->setVar(self::MARKER, '1');
                }
            },
            Router::PROCESS_BEFORE
        );

        $this->feedFilter = true;
        AccessGate::markProtected();
    }

    private static function stripMarker(string $link): string
    {
        $link = (string) preg_replace('/([?&]|&amp;)' . self::MARKER . '=1(?=&|$|#)/', '$1', $link);

        return (string) preg_replace(['/\?(&amp;|&)/', '/(&amp;|&)(&amp;|&)/', '/[?&]$/', '/&amp;$/'], ['?', '$1', '', ''], $link);
    }

    /**
     * Sends the visitor away from a page they may not see: to the rule's redirect, to the login page (guests) or to
     * the plans page (members without a matching plan). Non-HTML requests get a 403.
     */
    private function refuse(AccessDecision $decision, string $format): void
    {
        $app = $this->getApplication();
        AccessGate::loadLanguage($app);

        if ($format !== 'html') {
            throw new \RuntimeException(Text::_('COM_JSM_ACCESS_DENIED'), 403);
        }

        $redirect = $decision->restriction->redirectUrl ?? '';
        $guest    = $decision->reason === AccessDecision::GUEST;

        if ($redirect !== '') {
            $target = str_starts_with($redirect, 'index.php') ? Route::_($redirect, false) : $redirect;
        } elseif ($guest) {
            $target = Route::_('index.php?option=com_users&view=login&return=' . urlencode(base64_encode(Uri::getInstance()->toString())), false);
        } else {
            $target = Route::_('index.php?option=com_jsm&view=plans', false);
        }

        $app->enqueueMessage(Text::_($guest ? 'COM_JSM_ACCESS_DENIED_GUEST' : 'COM_JSM_ACCESS_DENIED_MEMBER'), 'warning');
        $this->redirect($app, $target);
    }

    private function redirect(CMSApplicationInterface $app, string $url): void
    {
        if ($app instanceof WebApplicationInterface) {
            $app->setHeader('Cache-Control', 'no-store, private', true);
            $app->redirect($url, 303);
        }

        throw new \RuntimeException(Text::_('COM_JSM_ACCESS_DENIED'), 403);
    }
}
