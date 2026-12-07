<?php

declare(strict_types=1);

namespace Quire\Newsletter\Internal\Twig;

use Quire\Newsletter\Internal\SignupForm;
use Twig\Attribute\AsTwigFunction;
use Twig\Markup;

/**
 * @internal
 */
final readonly class NewsletterExtension
{
    public function __construct(private SignupForm $form)
    {
    }

    /**
     * The signup form, e.g. in the footer: quire_newsletter_signup('footer').
     *
     * @param string $source Where it is, kept with the address: lowercase letters, digits and hyphens
     */
    #[AsTwigFunction(name: 'quire_newsletter_signup')]
    public function signup(string $source = 'footer'): Markup
    {
        return new Markup($this->form->render($source), 'UTF-8');
    }
}
