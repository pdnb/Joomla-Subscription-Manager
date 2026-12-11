<?php

declare(strict_types=1);

namespace Jsm\Tests\Support;

use Jsm\Component\Jsm\Administrator\Notification\MailMessage;
use Jsm\Component\Jsm\Administrator\Notification\MailSender;

/** Records messages instead of sending them; can be told to fail. */
final class FakeMailSender implements MailSender
{
    /** @var list<MailMessage> */
    public array $sent = [];

    public ?string $failWith = null;

    public function send(MailMessage $message): void
    {
        if ($this->failWith !== null) {
            throw new \RuntimeException($this->failWith);
        }

        $this->sent[] = $message;
    }
}
