<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Plugin\Content\Jsm\Extension;

use Jsm\Component\Jsm\Administrator\Access\AccessGate;
use Jsm\Component\Jsm\Administrator\Domain\AccessDecision;
use Jsm\Component\Jsm\Administrator\Domain\ContentPreview;
use Jsm\Component\Jsm\Administrator\Domain\ResourceType;
use Jsm\Component\Jsm\Administrator\Domain\RestrictionMode;
use Jsm\Component\Jsm\Administrator\Service\SubscriptionAccessService;
use Joomla\CMS\Event\Content\ContentEvent;
use Joomla\CMS\Event\Content\ContentPrepareEvent;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\Event\Priority;
use Joomla\Event\SubscriberInterface;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Article and category restriction (Joomla 6 events, verified against libraries/src/Event/Content).
 *
 * onContentPrepare runs early (high priority) wherever Joomla prepares article text: the article page and its print
 * view, category/featured/archive lists, com_tags, article modules, the content Web Services API and the Smart Search
 * indexer. When the visitor may not read the article, its text, introtext and fulltext are replaced before any other
 * plugin or layout sees them. The display events (custom fields, voting, navigation) are emptied for such articles.
 *
 * Any failure while deciding is treated as "no access" for protected content: the plugin fails closed.
 */
final class Jsm extends CMSPlugin implements SubscriberInterface
{
    /** @var array<int, true> spl_object_id of article objects that were restricted in this request */
    private array $locked = [];

    /** @return array<string, array{0: string, 1: int}> */
    public static function getSubscribedEvents(): array
    {
        return [
            'onContentPrepare'       => ['onContentPrepare', Priority::HIGH],
            'onContentAfterTitle'    => ['clearDisplayEvent', Priority::MIN],
            'onContentBeforeDisplay' => ['clearDisplayEvent', Priority::MIN],
            'onContentAfterDisplay'  => ['clearDisplayEvent', Priority::MIN],
        ];
    }

    public function onContentPrepare(ContentPrepareEvent $event): void
    {
        $context = (string) $event->getContext();
        $item    = $event->getItem();
        $app     = $this->getApplication();

        if ($app === null) {
            return;
        }

        $services = AccessGate::services($app);

        if ($services === null) {
            return;
        }

        $access = $services->access();

        try {
            if (!$access->hasRules(ResourceType::Article, ResourceType::Category)) {
                return;
            }

            $indexer = $context === 'com_finder.indexer';
            $user    = $indexer ? null : $app->getIdentity();
            $userId  = $user !== null ? (int) $user->id : 0;
            $bypass  = !$indexer && AccessGate::canBypass($user);

            foreach ($this->articleRefs($context, $item, $access) as [$articleId, $categoryId]) {
                $decision = $access->canAccessResource($userId, ResourceType::Article, $articleId, $bypass, $categoryId);

                if (!$decision->isProtected()) {
                    continue;
                }

                AccessGate::markProtected();

                if (!$decision->granted) {
                    $this->restrict($item, $decision, $indexer || str_starts_with($context, 'mod_'), $userId <= 0);

                    return;
                }
            }
        } catch (\Throwable $e) {
            Log::add('JSM content restriction failed closed: ' . $e->getMessage(), Log::ERROR, 'jsm');

            if (isset($item->text) || isset($item->introtext)) {
                $item->text      = '';
                $item->introtext = '';
                $item->fulltext  = '';
                $this->locked[spl_object_id($item)] = true;
            }
        }
    }

    /** Removes plugin output (custom fields, vote, page navigation…) around an article the visitor may not read. */
    public function clearDisplayEvent(ContentEvent $event): void
    {
        $item = $event->getArgument('subject');

        if (\is_object($item) && isset($this->locked[spl_object_id($item)])) {
            // J6 result-aware events only append (setArgument('result', ...) type-checks and appends); dropping the
            // argument makes the view fall back to its default of no output. We run last (Priority::MIN).
            try {
                $event->removeArgument('result');
            } catch (\Throwable) {
                // The protected text itself is already removed; only the decorations would remain.
            }
        }
    }

    /**
     * Which article(s) the prepared object is.
     *
     * @return list<array{0: int, 1: ?int}>
     */
    private function articleRefs(string $context, object $item, SubscriptionAccessService $access): array
    {
        if ($context === 'com_tags.tag') {
            return ($item->type_alias ?? '') === 'com_content.article' && (int) ($item->content_item_id ?? 0) > 0
                ? [[(int) $item->content_item_id, isset($item->core_catid) ? (int) $item->core_catid : null]]
                : [];
        }

        if (preg_match('/^mod_articles(_category|_news)?\.content$/', $context)) {
            // These modules prepare the bare introduction text, without the article id.
            return array_map(static fn (array $a): array => [$a['id'], $a['catid']], $access->protectedArticlesWithIntro((string) ($item->text ?? '')));
        }

        $isArticle = str_starts_with($context, 'com_content.') && $context !== 'com_content.categories';

        if ($context === 'com_finder.indexer') {
            $isArticle = ($item->context ?? '') === 'com_content.article';
        }

        if (!$isArticle || (int) ($item->id ?? 0) <= 0 || !property_exists($item, 'catid') && !isset($item->introtext)) {
            return [];
        }

        return [[(int) $item->id, isset($item->catid) ? (int) $item->catid : null]];
    }

    /** @param bool $bare no notice (search index, article modules): only the preview, if any */
    private function restrict(object $item, AccessDecision $decision, bool $bare, bool $guest): void
    {
        $restriction = $decision->restriction;

        if ($restriction === null) {
            return;
        }

        $intro = (string) ($item->introtext ?? '');
        $full  = (string) ($item->fulltext ?? '');

        if ($intro === '' && $full === '') {
            $intro = (string) ($item->text ?? '');
        }

        $preview = $restriction->mode === RestrictionMode::Preview ? ContentPreview::make($intro, $full, $restriction->previewLength) : '';
        $notice  = $bare ? '' : AccessGate::notice($this->getApplication(), $restriction, $guest);

        $item->text = $preview . $notice;

        if (property_exists($item, 'introtext') || isset($item->introtext)) {
            $item->introtext = $preview . $notice;
        }

        if (property_exists($item, 'fulltext') || isset($item->fulltext)) {
            $item->fulltext = '';
        }

        $this->locked[spl_object_id($item)] = true;
    }
}
