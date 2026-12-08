<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal;

use Quire\Forms\SubmissionGuard;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * The newsletter's own signup form: an address, nothing else, protected as quire/forms' forms are. Where
 * it's shown (its source, e.g. "footer") is signed by its token.
 *
 * @internal
 */
final readonly class SignupForm
{
    public const string NAME = 'quire-newsletter.signup';

    /** What a visitor agrees to by signing up: kept with the address, in the words they saw */
    public const string WORDING = 'New issues by email, when we publish. We ask you to confirm in an email first, and every issue has a link to unsubscribe.';

    public const string SOURCE_PATTERN = '/^[a-z][a-z0-9-]{0,31}$/D';

    public function __construct(
        private SubmissionGuard $guard,
        private Environment $twig,
        private TranslatorInterface $translator,
    ) {
    }

    /**
     * @param array<string, string> $errors Messages by "email", or "form" for the whole form
     */
    public function render(string $source, string $email = '', array $errors = []): string
    {
        if (1 !== preg_match(self::SOURCE_PATTERN, $source)) {
            throw new \InvalidArgumentException(\sprintf('A newsletter signup\'s source is lowercase letters, digits and hyphens, e.g. "footer", not "%s".', $source));
        }

        return $this->twig->render('@quire_newsletter/signup.html.twig', [
            'token' => $this->guard->token(self::NAME, $source),
            'source' => $source,
            'email' => $email,
            'errors' => $errors,
            'wording' => $this->wording(),
        ]);
    }

    /**
     * The wording in the visitor's language, as shown.
     */
    public function wording(): string
    {
        return $this->translator->trans(self::WORDING, [], 'quire-newsletter');
    }
}
