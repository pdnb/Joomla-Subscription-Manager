<?php

/**
 * @package     JSM - Joomla Subscription Manager
 * @license     GNU General Public License version 2 or later
 */

declare(strict_types=1);

namespace Jsm\Component\Jsm\Administrator\Notification;


interface MailSender
{
    /**
     * Sends one message.
     *
     * @throws \Throwable when the message was not accepted (missing template, mail disabled, SMTP error)
     */
    public function send(MailMessage $message): void;
}
