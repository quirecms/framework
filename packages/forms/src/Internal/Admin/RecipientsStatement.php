<?php

declare(strict_types=1);

namespace Quire\Forms\Internal\Admin;

use Quire\Admin\Site\SiteStatement;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Forms\Internal\FormDefinition;
use Quire\Forms\Internal\Forms;
use Quire\Forms\Internal\Recipients;
use Quire\User\Mail\MailSetup;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Forms whose messages nobody is e-mailed, as the e-mails are addressed. Nothing to say while someone is; nor when
 * the site can't send e-mail, which is said once, for all of them.
 *
 * @internal
 */
final readonly class RecipientsStatement implements SiteStatementsInterface
{
    public function __construct(
        private Forms $forms,
        private Recipients $recipients,
        private MailSetup $mail,
        private UrlGeneratorInterface $urls,
        private TranslatorInterface $translator,
    ) {
    }

    public function statements(): iterable
    {
        $forms = $this->forms->all();
        $silent = array_values(array_filter($forms, fn (FormDefinition $form): bool => [] === $this->recipients->of($form->notify)));

        if ([] === $silent || !$this->mail->configured()) {
            return;
        }

        [$text, $detail] = match (true) {
            \count($silent) === \count($forms) => ['**Form messages aren\'t sent to anyone.**', 'They\'re kept on the Forms page, but there\'s no address to e-mail them to.'],
            default => ['{count, plural, one {**“{form}” keeps its messages,** but there\'s no address to e-mail them to.} other {**# forms keep their messages,** but there\'s no address to e-mail them to.}}', null],
        };

        yield new SiteStatement('quire-forms.recipients', SiteStatement::ATTENTION, $this->trans($text, ['count' => \count($silent), 'form' => $silent[0]->label]), null === $detail ? null : $this->trans($detail), [
            'label' => $this->trans('Set an address'),
            'url' => $this->urls->generate(SubmissionsController::ROUTE),
        ]);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function trans(string $text, array $parameters = []): string
    {
        return $this->translator->trans($text, $parameters, 'quire-forms');
    }
}
