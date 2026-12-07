<?php

declare(strict_types=1);

namespace Quire\Forms\Internal;

use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Forms\Internal\Delivery\DeliveryTargets;
use Quire\User\User;
use Symfony\Bundle\SecurityBundle\Security;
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
        private ContentRepository $content,
        private Security $security,
        private Delivery\ReplyTo $replyTo,
        private OptInActions $actions,
    ) {
    }

    /**
     * The form, or its confirmation once sent; empty for a name no form has, and for a form that
     * delivers a file without a file visitors may get (see {@see DeliveryTargets}): then those who
     * may edit the item get a note saying why, so a misconfigured gate isn't silently missing.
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
            $replies = null !== $this->replyTo->address($form->notify);

            if ($replies && $this->targets->find($target, $form->delivers['field'], $form->delivers['type']) instanceof Delivery\DeliveryTarget) {
                return $this->form($form, [], [], null, $target);
            }

            return $this->mayEdit($target) ? $this->twig->render('@quire_forms/unavailable.html.twig', ['form' => $form, 'field' => $form->delivers['field'], 'reason' => $replies ? 'target' : 'reply']) : '';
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
            // An opt-in whose action no enabled extension provides isn't offered (the site report says so)
            'hidden' => array_values(array_map(static fn (FormField $field): string => $field->name(), array_filter($form->fields, fn (FormField $field): bool => null !== $field->optIn && !$this->actions->has($field->optIn)))),
            'target' => $target,
            'back' => $back,
            'entered' => $entered,
            'errors' => $errors,
        ]);
    }

    private function mayEdit(string $contentId): bool
    {
        $item = 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $contentId) ? $this->content->find($contentId) : null;

        if (!$item instanceof Content) {
            return false;
        }

        $user = $this->security->getUser();

        return $this->security->isGranted(\sprintf('content.%s.edit_any', $item->type), $item)
            || ($user instanceof User && $item->authorId === $user->id && $this->security->isGranted(\sprintf('content.%s.edit_own', $item->type), $item));
    }
}
