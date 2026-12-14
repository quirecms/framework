<?php

declare(strict_types=1);

namespace Quire\Admin\Site\Statement;

use Quire\Admin\Controller\SetupController;
use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Http\SiteAddress;
use Quire\Jobs\JobStatus;
use Quire\User\Mail\MailSetup;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Whether the site's e-mails arrive, as far as it knows, and who they come from.
 *
 * @internal
 */
final readonly class MailStatement implements SiteStatementsInterface
{
    public function __construct(
        private MailSetup $mail,
        private SiteAddress $address,
        private JobStatus $jobs,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    public function statements(): iterable
    {
        $failed = $this->jobs->report()->failedEmails;

        if (!$this->mail->configured()) {
            yield new SiteStatement('quire-admin.mail', SiteStatement::ATTENTION, $this->trans('**The site can\'t send e-mail.**'), $this->trans('Invitations, password resets and form messages don\'t reach anyone by e-mail.'), $this->setup('See the setup'));
        } elseif (null === $this->address->configured()) {
            yield new SiteStatement('quire-admin.mail', SiteStatement::ATTENTION, $this->trans('**E-mails can\'t link to the site:** its address isn\'t set.'), $this->trans('Invitations and password resets need a link.'), $this->setup('See the setup'));
        } else {
            $sender = $this->mail->sender();
            $shown = '' === $sender->getName() ? $sender->getAddress() : \sprintf('%s <%s>', $sender->getName(), $sender->getAddress());
            yield new SiteStatement('quire-admin.mail', SiteStatement::OK, $this->trans('E-mails go out as {sender}.', ['sender' => '**'.$shown.'**']), action: $this->setup('Send a test'));
        }

        if ($failed > 0) {
            yield new SiteStatement('quire-admin.failed-mail', SiteStatement::ATTENTION, $this->trans('{count, plural, one {**# e-mail couldn\'t be sent,** even after retrying.} other {**# e-mails couldn\'t be sent,** even after retrying.}}', ['count' => $failed]), action: $this->setup('See the setup'));
        }
    }

    /**
     * @return array{label: string, url: string}
     */
    private function setup(string $label): array
    {
        return ['label' => $this->trans($label), 'url' => $this->urls->generate(SetupController::ROUTE, ['_fragment' => 'setup-mail'])];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function trans(string $text, array $parameters = []): string
    {
        return $this->translator->trans($text, $parameters, 'quire-admin');
    }
}
