<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Notification;


/** One e-mail ready to hand to the mailer: a com_mails template, its language and plain-text tag values. */
final class MailMessage
{
    /**
     * @param array<string, string> $tags        lower-case tag names without braces
     * @param array<string, string> $attachments file name => file bytes
     */
    public function __construct(
        public readonly string $templateId,
        public readonly string $language,
        public readonly string $email,
        public readonly string $name,
        public readonly array $tags,
        public readonly array $attachments = []
    ) {
    }
}
