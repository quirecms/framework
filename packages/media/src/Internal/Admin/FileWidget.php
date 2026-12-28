<?php

declare(strict_types=1);

namespace Quire\Media\Internal\Admin;

use Quire\Action\Actions;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Admin\Content\Form\AcceptsFilesInterface;
use Quire\Admin\Content\Form\AfterSaveInterface;
use Quire\Admin\Content\Form\FieldControl;
use Quire\Admin\Content\Form\FieldWidgetInterface;
use Quire\Admin\Content\Form\InvalidInputException;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Revision\PendingRevision;
use Quire\Media\FileField;
use Quire\Media\Internal\Action\ActionRefusedException;
use Quire\Media\Internal\Library\BrowseRule;
use Quire\Media\Internal\Library\LibraryFile;
use Quire\Media\Internal\Library\LibraryFiles;
use Quire\Media\Internal\Library\LibraryFilter;
use Quire\Media\Internal\Library\LibraryList;
use Quire\Media\Internal\Library\LibraryPage;
use Quire\Media\Internal\Library\LibraryRules;
use Quire\Media\Internal\UploadLimit;
use Quire\Media\Internal\UploadRefusedException;
use Quire\Media\Internal\Uploads;
use Quire\Settings\Settings;
use Quire\User\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;
use Twig\Markup;

/**
 * The editor's control for file fields: the current file, a file input to replace it, Remove, and for
 * images their alt text. It works without JavaScript: the file is sent with the form on saving.
 *
 * What the form sends back names the file by ID only; the rest of the value is read from storage. A save
 * may refer only to a file the item already uses, one the same person just uploaded or one of the library,
 * so an ID copied from elsewhere can't attach another item's private file.
 *
 * A field for everyone also offers the library's files, and adds a new upload to the library when the box
 * beside it is ticked.
 *
 * @internal
 */
final readonly class FileWidget implements FieldWidgetInterface, AcceptsFilesInterface, AfterSaveInterface
{
    /** Files of the library offered in the form, newest first; any other is chosen by its name */
    public const int OFFERED = 24;

    private const string ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    public function __construct(
        private Uploads $uploads,
        private Security $security,
        private RequestStack $requests,
        private TranslatorInterface $translator,
        private Environment $twig,
        private UploadLimit $limit,
        private LibraryFiles $library,
        private LibraryList $list,
        private Cards $cards,
        private Actions $actions,
        private ContentRepository $content,
        private Settings $settings,
    ) {
    }

    public function render(FieldDefinition $field, mixed $value, FieldControl $control): Markup
    {
        $sent = $this->sent($field);
        // What was sent couldn't be used: the form comes back with it, and with the file the field had
        $refused = null !== $sent && \is_array($value) && !self::isStored($value);
        $value = $refused ? $this->before($field, $sent) : (\is_array($value) && self::isStored($value) ? $value : null);
        $gives = LibraryRules::gives($field);
        $inLibrary = $gives && \is_string($value['id'] ?? null) ? $this->library->find($value['id']) : null;
        $offered = LibraryRules::isOpen($field) && $this->security->isGranted(BrowseRule::ABILITY) ? $this->list->page(LibraryFilter::All, types: FileField::acceptedTypes($field), perPage: self::OFFERED) : null;

        return new Markup($this->twig->render('@quire_media/widget.html.twig', [
            'field' => $field,
            'value' => $value,
            'gives' => $gives,
            'in_library' => $inLibrary instanceof LibraryFile && !$inLibrary->isTrashed(),
            'library_alt' => $inLibrary->alt[$this->itemLocale()] ?? null,
            'keep' => $refused ? isset($sent['library_current']) : $this->asksToKeep($field),
            // As the person left the box, when the form is shown again; null in a new form
            'keep_next' => null === $sent ? null : isset($sent['library']),
            'refused' => $refused ? [
                'remove' => isset($sent['remove']),
                'named' => \is_string($sent['named'] ?? null) ? trim($sent['named']) : '',
                'choose' => \is_string($sent['choose'] ?? null) ? $sent['choose'] : '',
                'alt' => \is_string($sent['alt'] ?? null) ? $sent['alt'] : '',
                'decorative' => isset($sent['decorative']),
            ] : null,
            // The text the saved file has, so that one typed since is known for the person's own
            'alt_was' => null !== $sent && \is_string($sent['alt_was'] ?? null) && ($refused || ($value['id'] ?? null) === ($sent['id'] ?? null)) ? $sent['alt_was'] : ($value['alt'] ?? ''),
            'offered' => $offered instanceof LibraryPage ? $this->cards->of($offered->files, counted: false) : [],
            'offers_all' => !$offered instanceof LibraryPage || $offered->total <= self::OFFERED,
            'control' => $control,
            'accept' => implode(',', FileField::acceptedTypes($field)),
            'kinds' => FileField::kinds($field),
            'limit' => intdiv($this->uploads->limit($field), 1_048_576),
            'item' => $this->itemId(),
        ]), 'UTF-8');
    }

    /**
     * @return array<string, mixed>|null
     */
    public function value(FieldDefinition $field, mixed $submitted): ?array
    {
        $chosen = \is_array($submitted) ? $this->chosen($field, $submitted) : null;

        if ($chosen instanceof LibraryFile) {
            // The text in the form was about the file before this one, unless it was changed too
            if (($submitted['alt'] ?? null) === ($submitted['alt_was'] ?? null)) {
                unset($submitted['alt']);
            }

            return $this->withAlt([
                'id' => $chosen->id,
                'name' => $chosen->name,
                'type' => $chosen->type,
                'size' => $chosen->size,
                ...null === $chosen->width ? [] : ['width' => $chosen->width, 'height' => $chosen->height ?? 0],
            ], $submitted);
        }

        if (!\is_array($submitted) || isset($submitted['remove']) || !\is_string($submitted['id'] ?? null) || '' === $submitted['id']) {
            return null;
        }

        $id = $submitted['id'];

        // Whether they may refer to it is checked when it's saved (FileReferenceGuard), for every writer
        if (1 !== preg_match(self::ID, $id)) {
            throw new InvalidInputException($this->translator->trans('Choose the file again: this one can\'t be used here.', [], 'quire-media'));
        }

        $value = $this->uploads->value($id, $field, \is_string($submitted['name'] ?? null) ? $submitted['name'] : 'file')
            ?? throw new InvalidInputException($this->translator->trans('Choose the file again: this one can\'t be used here.', [], 'quire-media'));

        return $this->withAlt($value, $submitted);
    }

    /**
     * @return array<string, mixed>
     */
    public function valueWithFile(FieldDefinition $field, mixed $submitted, UploadedFile $file, ?Content $item): array
    {
        $userId = $this->userId();

        if (!$this->limit->accepts($userId)) {
            throw new InvalidInputException($this->translator->trans('You\'ve uploaded many files in the last hour. Try again later.', [], 'quire-media'));
        }

        try {
            $value = $this->uploads->store($file, $field, $userId);
        } catch (UploadRefusedException $e) {
            throw new InvalidInputException($this->translator->trans($e->getMessage(), $e->parameters, 'quire-media'), $e->getCode(), $e);
        }

        return $this->withAlt($value, \is_array($submitted) ? $submitted : []);
    }

    /**
     * Adds the file to the library when the box beside it says so: once it's saved, from where it was saved.
     */
    public function saved(FieldDefinition $field, mixed $submitted, bool $fileSent, Content $item, ?PendingRevision $changes): void
    {
        $value = ($changes->proposed->fields ?? $item->fields)[$field->name] ?? null;
        $id = \is_array($value) ? $value['id'] ?? null : null;

        if (!\is_array($submitted) || !\is_string($id) || !LibraryRules::gives($field)) {
            return;
        }

        $asked = $fileSent ? isset($submitted['library']) : isset($submitted['library_current']) && $id === ($submitted['id'] ?? null);

        if (!$asked || $this->library->find($id) instanceof LibraryFile) {
            return;
        }

        try {
            $file = $this->add($field, $item, $changes);
            [$type, $said] = ['success', $this->translator->trans('“{file}” is in the library too.', ['file' => $file instanceof LibraryFile ? $file->name : ''], 'quire-media')];
        } catch (ActionRefusedException|ActionDeniedException $e) {
            // The item is saved, with its file: only the library doesn't have it
            [$type, $said] = ['error', $e instanceof ActionRefusedException ? $e->getMessage() : $this->translator->trans('The file isn\'t in the library: adding it takes the right to change the item.', [], 'quire-media')];
        }

        $session = $this->requests->getSession();

        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $said);
        }
    }

    private function add(FieldDefinition $field, Content $item, ?PendingRevision $changes): ?object
    {
        return $this->actions->run('quire-media.add', ['content' => $item->id, 'field' => $field->name, ...$changes instanceof PendingRevision ? ['pending_revision' => $changes->id] : []]);
    }

    /**
     * The file of the library that was chosen in the form, if any. Whether the field may have it is checked
     * again when it's saved (FileReferenceGuard), for every writer.
     *
     * @param array<mixed> $submitted
     */
    private function chosen(FieldDefinition $field, array $submitted): ?LibraryFile
    {
        $name = \is_string($submitted['named'] ?? null) ? trim($submitted['named']) : '';
        $id = \is_string($submitted['choose'] ?? null) ? $submitted['choose'] : '';

        // Neither is likelier to be the one that's meant
        if ('' !== $name && '' !== $id) {
            throw new InvalidInputException($this->translator->trans('Choose a file from the list or type a name, not both.', [], 'quire-media'));
        }

        if ('' !== $name) {
            $files = LibraryRules::isOpen($field) && $this->security->isGranted(BrowseRule::ABILITY) ? $this->list->named($name, FileField::acceptedTypes($field)) : [];

            return match (\count($files)) {
                0 => throw new InvalidInputException($this->translator->trans('No file in the library that can be used here is called “{name}”.', ['name' => $name], 'quire-media')),
                1 => $files[0],
                default => throw new InvalidInputException($this->translator->trans('Several files in the library are called “{name}”. Rename one in Media first.', ['name' => $name], 'quire-media')),
            };
        }

        if ('' === $id) {
            return null;
        }

        $file = $this->security->isGranted(BrowseRule::ABILITY) ? $this->library->find($id) : null;

        // Refused here already, while the form still knows the file the field had
        return $file instanceof LibraryFile && !$file->isTrashed() && null === LibraryRules::refusal($field, $file->type, $file->size, $file->disk)
            ? $file
            : throw new InvalidInputException($this->translator->trans('Choose the file again: this one can\'t be used here.', [], 'quire-media'));
    }

    /**
     * @param array<mixed> $value
     */
    private static function isStored(array $value): bool
    {
        return \is_string($value['id'] ?? null) && \is_string($value['name'] ?? null) && \is_string($value['type'] ?? null) && \is_int($value['size'] ?? null);
    }

    /**
     * The file a refused form had, from the ID it sent: only one that the person may be shown.
     *
     * @param array<mixed> $sent
     *
     * @return array<string, mixed>|null
     */
    private function before(FieldDefinition $field, array $sent): ?array
    {
        $id = \is_string($sent['id'] ?? null) ? $sent['id'] : '';

        if (1 !== preg_match(self::ID, $id)) {
            return null;
        }

        $file = $this->security->isGranted(BrowseRule::ABILITY) ? $this->library->find($id) : null;

        return ($file instanceof LibraryFile && !$file->isTrashed()) || $this->uploads->mayReference($id, $this->itemId(), $this->userId())
            ? $this->uploads->value($id, $field, \is_string($sent['name'] ?? null) ? $sent['name'] : 'file')
            : null;
    }

    /**
     * What the form being shown again was sent with; null for a new form.
     *
     * @return array<mixed>|null
     */
    private function sent(FieldDefinition $field): ?array
    {
        $sent = $this->requests->getCurrentRequest()?->request->all('fields')[$field->name] ?? null;

        return \is_array($sent) ? $sent : null;
    }

    /**
     * Whether the form being shown again had the box ticked, for a file it sent or already had.
     */
    private function asksToKeep(FieldDefinition $field): bool
    {
        $sent = $this->sent($field);
        $files = $this->requests->getCurrentRequest()?->files->all('fields')[$field->name] ?? null;
        $file = \is_array($files) ? $files['file'] ?? null : null;

        return null !== $sent && (isset($sent['library_current']) || (isset($sent['library']) && $file instanceof UploadedFile && $file->isValid()));
    }

    /**
     * @param array<string, mixed> $value
     * @param array<mixed>         $submitted
     *
     * @return array<string, mixed>
     */
    private function withAlt(array $value, array $submitted): array
    {
        if (!isset($value['width'])) {
            return $value;
        }

        $alt = \is_string($submitted['alt'] ?? null) ? trim($submitted['alt']) : '';

        // Decorative: alt="" on purpose. No text and not decorative: left out, for the alt-text check to report (Internal\Check).
        return match (true) {
            isset($submitted['decorative']) => [...$value, 'alt' => ''],
            '' !== $alt => [...$value, 'alt' => mb_substr($alt, 0, 1000)],
            default => $value,
        };
    }

    private function itemLocale(): string
    {
        $id = $this->itemId();

        return (null === $id ? null : $this->content->find($id))->locale ?? $this->settings->getString('site.locale');
    }

    private function itemId(): ?string
    {
        $parameters = $this->requests->getCurrentRequest()?->attributes->get('_route_params');
        $id = \is_array($parameters) ? $parameters['id'] ?? null : null;

        return \is_string($id) && '' !== $id ? $id : null;
    }

    private function userId(): ?string
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $user->id : null;
    }
}
