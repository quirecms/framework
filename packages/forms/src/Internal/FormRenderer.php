<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Symfony\Component\HttpFoundation\RequestStack;
use Twig\Environment;

/**
 * A form's HTML, wherever it's put: in a page ([[form name=…]]) or a theme (quire_form()). After it's
 * sent, the page shows the form's confirmation in its place. Nothing here starts a session: a page with
 * a form sets no cookie.
 *
 * @internal
 */
final readonly class FormRenderer
{
    public const string SENT = 'sent';

    public function __construct(
        private Forms $forms,
        private RenderToken $tokens,
        private Environment $twig,
        private RequestStack $requests,
    ) {
    }

    /**
     * The form, or its confirmation once sent; empty for a name no form has.
     */
    public function render(string $name): string
    {
        $form = $this->forms->get($name);

        if (!$form instanceof FormDefinition) {
            return '';
        }

        $request = $this->requests->getCurrentRequest();

        if ($request instanceof \Symfony\Component\HttpFoundation\Request && $name === $request->query->get(self::SENT)) {
            return $this->twig->render('@quire_forms/sent.html.twig', ['form' => $form]);
        }

        return $this->form($form, [], []);
    }

    /**
     * @param array<string, mixed>  $entered By field name
     * @param array<string, string> $errors  By field name, or "form" for the whole form
     * @param string|null           $back    The page it's on; null: the current one
     */
    public function form(FormDefinition $form, array $entered, array $errors, ?string $back = null): string
    {
        $request = $this->requests->getCurrentRequest();
        $back ??= $request instanceof \Symfony\Component\HttpFoundation\Request ? $request->getBaseUrl().$request->getPathInfo() : '/';

        return $this->twig->render('@quire_forms/form.html.twig', [
            'form' => $form,
            'token' => $this->tokens->issue($form->name),
            'back' => $back,
            'entered' => $entered,
            'errors' => $errors,
        ]);
    }
}
