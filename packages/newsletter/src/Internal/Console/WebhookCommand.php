<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Console;

use Quire\Mail\Mailer;
use Quire\Newsletter\Internal\Http\EventsController;
use Quire\Newsletter\Internal\Webhook;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * @internal
 */
#[AsCommand(name: 'quire:newsletter:webhook', description: 'Makes new credentials for Postmark\'s webhook, and shows its URL once')]
final readonly class WebhookCommand
{
    public function __construct(
        private Webhook $webhook,
        private Mailer $mailer,
    ) {
    }

    public function __invoke(SymfonyStyle $io): int
    {
        if (null !== $this->webhook->status(Webhook::POSTMARK) && !$io->confirm('The webhook has credentials already. Make new ones? The old ones stop working at once.', false)) {
            $io->text('Nothing was changed.');

            return Command::FAILURE;
        }

        [$username, $secret] = $this->webhook->rotate(Webhook::POSTMARK);
        $io->text('In Postmark, add a webhook to the stream that sends issues (broadcast), for Bounce, Spam Complaint and Subscription Change, with this URL and HTTP Basic credentials:');
        $io->newLine();
        $io->text('  URL:      '.$this->mailer->link(EventsController::ROUTE));
        $io->text('  Username: '.$username);
        $io->text('  Password: '.$secret);
        $io->newLine();
        $io->warning('The password is shown only now. Run this again to make new credentials.');

        return Command::SUCCESS;
    }
}
