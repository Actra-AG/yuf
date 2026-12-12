<?php

/**
 * @copyright Actra AG - https://www.actra.ch
 * @license   MIT
 */

declare(strict_types=1);

namespace actra\yuf\mailer;

use actra\yuf\clock\Clock;

/**
 * Extension point: delivers a message that `AbstractMail` built (`SmtpMailer`, `MailMailer`).
 *
 * The clock, the id generator and the server name resolver are passed in so that a mailer can be tested without the
 * system clock, randomness or DNS.
 */
abstract class AbstractMailer
{
    private ?string $serverName = null;
    /** @var list<SentMailListener> */
    private array $sentMailListeners = [];
    private bool $isNotifyingSentMailListeners = false;

    /**
     * @param string $serverAddress The IP address of this server (`HttpRequest::getServerAddress()`): its host name
     *                              is part of the message IDs
     */
    public function __construct(
        private readonly string $serverAddress,
        private readonly Clock $clock,
        private readonly MimeIdGenerator $mimeIdGenerator = new RandomMimeIdGenerator(),
        private readonly ServerNameResolver $serverNameResolver = new ReverseDnsServerNameResolver(cache: null),
    ) {}

    /**
     * Whether the message has a `To` header. `mail()` creates it from its first argument.
     */
    abstract public function headerHasTo(): bool;

    /**
     * Whether the message has a `Subject` header. `mail()` creates it from its second argument.
     */
    abstract public function headerHasSubject(): bool;

    /**
     * Whether the message has a `Bcc` header. SMTP must not have one: every recipient would see the blind copies.
     * `sendmail` removes it from the message `mail()` hands over.
     */
    abstract public function headerHasBcc(): bool;

    abstract public function getMaxLineLength(): int;

    abstract public function sendMail(
        AbstractMail $abstractMail,
        MailMimeHeader $mailMimeHeader,
        MailMimeBody $mailMimeBody,
    ): void;

    /**
     * The host name of this server: a plain host name or the server address.
     */
    public function getServerName(): string
    {
        $this->serverName ??= $this->serverNameResolver->resolve(serverAddress: $this->serverAddress);

        return $this->serverName;
    }

    /**
     * The listener is told about every mail that this mailer sends from now on, in the order the listeners were added.
     */
    public function addSentMailListener(SentMailListener $sentMailListener): void
    {
        $this->sentMailListeners[] = $sentMailListener;
    }

    /**
     * Called by `AbstractMail::send()` after `sendMail()` returned without an exception. A mail sent while the listeners
     * run (e.g. the error mail of a logger whose listener failed) is sent, but not reported to them: otherwise a failing
     * listener would mail and fail again without end.
     */
    public function notifySentMailListeners(AbstractMail $abstractMail): void
    {
        if ($this->sentMailListeners === [] || $this->isNotifyingSentMailListeners) {
            return;
        }
        $sentMail = SentMail::fromMail(abstractMail: $abstractMail, sentAt: $this->clock->now());
        $this->isNotifyingSentMailListeners = true;
        try {
            foreach ($this->sentMailListeners as $sentMailListener) {
                $sentMailListener->onMailSent(sentMail: $sentMail);
            }
        } finally {
            $this->isNotifyingSentMailListeners = false;
        }
    }

    public function getClock(): Clock
    {
        return $this->clock;
    }

    public function createUniqueId(): string
    {
        return $this->mimeIdGenerator->generate();
    }
}
