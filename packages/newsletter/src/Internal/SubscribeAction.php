<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Psr\Clock\ClockInterface;
use Quire\Forms\MailBlock;
use Quire\Forms\OptIn;
use Quire\Forms\OptInActionInterface;
use Quire\Mail\Mailer;
use Quire\Newsletter\Internal\Http\ConfirmController;
use Quire\Newsletter\Internal\Job\SendConfirmation;
use Symfony\Component\Messenger\MessageBusInterface;
use Twig\Environment;

/**
 * A form's "Also send me the newsletter" box ("quire-newsletter.subscribe"): the address becomes pending,
 * never subscribed, until its owner presses the confirm button. A form that mails the visitor itself
 * carries the button in that mail; any other gets a confirm mail of its own. Running it again (a retried
 * job) changes nothing that was sent: confirm links don't end one another.
 *
 * @internal
 */
final readonly class SubscribeAction implements OptInActionInterface
{
    public const string ID = 'quire-newsletter.subscribe';

    public function __construct(
        private Subscribers $subscribers,
        private AddressLimits $limits,
        private MessageBusInterface $bus,
        private Mailer $mailer,
        private Environment $twig,
        private ClockInterface $clock,
    ) {
    }

    public function id(): string
    {
        return self::ID;
    }

    public function optIn(OptIn $optIn): void
    {
        $id = $this->subscribers->signUp($optIn->email, 'form:'.$optIn->form, $optIn->versionId);

        // The form's own mail carries the button; otherwise one confirm mail, within the address's limits
        if (null !== $id && !$optIn->mailedByForm && 'ok' === $this->limits->take($optIn->email)) {
            $this->bus->dispatch(new SendConfirmation($id));
        }
    }

    public function mailBlock(OptIn $optIn): ?MailBlock
    {
        $subscriber = $this->subscribers->byEmail($optIn->email);
        $token = null === $subscriber ? null : $this->subscribers->link($subscriber['id']);

        if (null === $token) {
            return null; // subscribed already: nothing to confirm
        }

        $context = [
            'url' => $this->mailer->link(ConfirmController::ROUTE, ['token' => $token]),
            'expires_at' => $this->clock->now()->modify(\sprintf('+%d days', Subscribers::CONFIRM_DAYS)),
        ];

        return new MailBlock($this->twig->render('@quire_newsletter/email/block.html.twig', $context), $this->twig->render('@quire_newsletter/email/block.txt.twig', $context));
    }
}
