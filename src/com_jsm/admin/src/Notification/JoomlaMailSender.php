<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Notification;


use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\CMS\Language\LanguageHelper;
use Joomla\CMS\Mail\MailTemplate;

// phpcs:disable PSR1.Files.SideEffects
\defined('_JEXEC') or die;
// phpcs:enable PSR1.Files.SideEffects

/**
 * Sends through Joomla's Mail Templates (com_mails), so administrators edit subject and body per language in
 * System → Mail Templates and the global mail settings apply.
 *
 * MailTemplate::send() translates with the application language when the template language equals it, and
 * otherwise with a language object from the (caching) language factory; MailsHelper only loads com_jsm into the
 * first such object of a request. Loading com_jsm here into the exact object MailTemplate will use makes every
 * language of a batch translate, including the CLI scheduler where the application language is the default.
 */
final class JoomlaMailSender implements MailSender
{
    public function __construct(private readonly string $sitePath, private readonly string $adminPath)
    {
    }

    public function send(MailMessage $message): void
    {
        $app = Factory::getApplication();
        $tag = $message->language;

        if (!preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $tag) || !LanguageHelper::exists($tag, $this->sitePath)) {
            $tag = $app->getLanguage()->getTag();
        }

        $language = $tag === $app->getLanguage()->getTag()
            ? $app->getLanguage()
            : Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage($tag, (bool) $app->get('debug_lang'));

        $language->load('com_jsm', $this->adminPath, $tag)
            || $language->load('com_jsm', $this->adminPath . '/components/com_jsm', $tag);

        $mail = new MailTemplate($message->templateId, $tag);
        $mail->addRecipient($message->email, $message->name);
        $mail->addTemplateData($message->tags);
        // Every value is plain text (names and plan titles come from people): escape them in HTML bodies.
        $mail->addUnsafeTags(array_keys($message->tags));

        // Joomla attaches a string that is not an existing file path as in-memory content.
        foreach ($message->attachments as $name => $bytes) {
            $mail->addAttachment((string) $name, $bytes);
        }

        if (!$mail->send()) {
            throw new \RuntimeException('Mail template ' . $message->templateId . ' is not installed');
        }
    }
}
