<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Quire\Forms\Internal\Delivery\DeliveryTargets;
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
        private DeliveryTargets $targets,
        private RenderToken $tokens,
        private Environment $twig,
        private RequestStack $requests,
    ) {
    }

    /**
     * The form, or its confirmation once sent; empty for a name no form has, and for a form that
     * delivers a file without a file visitors may get (see {@see DeliveryTargets}).
     *
     * @param string|null $target The ID of the item whose file it delivers
     */
    public function render(string $name, ?string $target = null): string
    {
        $form = $this->forms->get($name);

        if (!$form instanceof FormDefinition || (null === $form->delivers) !== (null === $target)) {
            return '';
        }

        if (null !== $form->delivers && null !== $target) {
            return $this->targets->find($target, $form->delivers['field'], $form->delivers['type']) instanceof Delivery\DeliveryTarget ? $this->form($form, [], [], null, $target) : '';
        }

        $request = $this->requests->getCurrentRequest();

        if ($request instanceof \Symfony\Component\HttpFoundation\Request && $name === $request->query->get(self::SENT)) {
            return $this->twig->render('@quire_forms/sent.html.twig', ['form' => $form]);
        }

        return $this->form($form, [], []);
    }

    /**
     * "Send it again": the form once more, with only the address, for the same file.
     */
    public function again(FormDefinition $form, string $email, string $back, string $target): string
    {
        return $this->twig->render('@quire_forms/again.html.twig', [
            'form' => $form,
            'field' => $form->subject()?->name(),
            'email' => $email,
            'token' => $this->tokens->issue($form->name, $target),
            'back' => $back,
            'target' => $target,
        ]);
    }

    /**
     * @param array<string, mixed>  $entered By field name
     * @param array<string, string> $errors  By field name, or "form" for the whole form
     * @param string|null           $back    The page it's on; null: the current one
     * @param string|null           $target  The ID of the item whose file it delivers
     */
    public function form(FormDefinition $form, array $entered, array $errors, ?string $back = null, ?string $target = null): string
    {
        $request = $this->requests->getCurrentRequest();
        $back ??= $request instanceof \Symfony\Component\HttpFoundation\Request ? $request->getBaseUrl().$request->getPathInfo() : '/';

        return $this->twig->render('@quire_forms/form.html.twig', [
            'form' => $form,
            'token' => $this->tokens->issue($form->name, $target ?? ''),
            'target' => $target,
            'back' => $back,
            'entered' => $entered,
            'errors' => $errors,
        ]);
    }
}
