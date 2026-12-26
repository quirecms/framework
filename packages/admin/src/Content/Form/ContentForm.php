<?php

declare(strict_types=1);

namespace Quire\Admin\Content\Form;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Quire\Admin\Extend\Admin;
use Quire\Content\Command\CreateContent;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Command\UpdatePendingRevision;
use Quire\Content\Content;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\FieldStorage;
use Quire\Content\Revision\PendingRevision;
use Quire\Content\Type\ContentTypeDefinition;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Markup;

/**
 * The editor's form of a content type: the item's own properties, then its fields, each with the
 * widget its type names (core's, or one an extension adds with {@see Admin::fieldWidget()}).
 *
 * Values and errors are keyed like the writer's violations: "title", "slug", "fields.<name>", …
 *
 * @internal
 *
 * @phpstan-type Values array{title: string, slug: string, body: string, excerpt: ?string, parent_id: ?string, position: ?int, author_id?: ?string, has_page?: ?bool, fields: array<string, mixed>}
 */
final readonly class ContentForm
{
    /**
     * @param array<string, array{class: string, owner: string}> $widgets  Extensions' widgets, by name
     * @param ServiceLocator<FieldWidgetInterface>               $services
     */
    public function __construct(
        private CoreWidgets $core,
        #[Autowire(param: Admin::FIELD_WIDGETS_PARAMETER)]
        private array $widgets,
        #[AutowireLocator(Admin::FIELD_WIDGET_TAG)]
        private ServiceLocator $services,
        private ClockInterface $clock,
        private TranslatorInterface $translator,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The type's fields in the order of the form: by their order, then as declared, grouped by their
     * group (fields without one first).
     *
     * @return array<string, list<FieldDefinition>> By group; "" for fields without one
     */
    public function groups(ContentTypeDefinition $type): array
    {
        $fields = array_values($type->fields);
        $position = array_flip(array_keys($type->fields));
        usort($fields, static fn (FieldDefinition $a, FieldDefinition $b): int => [$a->order, $position[$a->name]] <=> [$b->order, $position[$b->name]]);
        $groups = ['' => []];

        foreach ($fields as $field) {
            $groups[$field->group ?? ''][] = $field;
        }

        return array_filter($groups);
    }

    /**
     * The type's fields as the editor's side column shows them for an item with these values: the kind (the
     * enum field its groups with a condition depend on) on its own, first; then the fields without a group,
     * the groups without a condition and those that apply to the item; and the groups of other kinds, which
     * the editor keeps out of the way but still sends, so their values stay.
     *
     * @param array<string, mixed> $values The item's fields, as the form has them
     *
     * @return array{kind: ?FieldDefinition, shown: array<string, list<FieldDefinition>>, other: array<string, list<FieldDefinition>>}
     */
    public function layout(ContentTypeDefinition $type, array $values): array
    {
        $kind = null;

        foreach ($type->groups as $group) {
            $name = array_key_first($group->onlyWhen);

            if (null !== $name) {
                $kind = $type->field($name);

                break;
            }
        }

        $shown = [];
        $other = [];

        foreach ($this->groups($type) as $group => $fields) {
            $fields = array_values(array_filter($fields, static fn (FieldDefinition $field): bool => $field->name !== $kind?->name));
            $declared = '' === $group ? null : $type->group($group);

            if ([] === $fields) {
                continue;
            }

            if ($declared instanceof \Quire\Content\Type\GroupDefinition && [] !== $declared->onlyWhen && !$declared->appliesTo($type, $values)) {
                $other[$group] = $fields;
            } else {
                $shown[$group] = $fields;
            }
        }

        return ['kind' => $kind, 'shown' => $shown, 'other' => $other];
    }

    /**
     * @return Values
     */
    public function values(?Content $item): array
    {
        return [
            'title' => $item->title ?? '',
            'slug' => $item->slug ?? '',
            'body' => $item->body ?? '',
            'excerpt' => $item?->excerpt,
            'parent_id' => $item?->parentId,
            'position' => $item?->position,
            'author_id' => $item?->authorId,
            'fields' => $item->fields ?? [],
        ];
    }

    /**
     * The item as a pending revision would change it: its text and fields, with its own address and place.
     *
     * @return Values
     */
    public function pendingValues(Content $item, PendingRevision $pending): array
    {
        return [
            ...$this->values($item),
            'title' => $pending->proposed->title,
            'body' => $pending->proposed->body,
            'excerpt' => $pending->proposed->excerpt,
            'fields' => $pending->proposed->fields,
        ];
    }

    /**
     * The changes the form makes to a pending revision; unchanged values are left out. Its address and
     * place aren't part of it: they change the item itself.
     *
     * @param int    $expectedVersion The pending revision's version the editor opened
     * @param Values $values
     */
    public function pendingUpdate(ContentTypeDefinition $type, PendingRevision $pending, int $expectedVersion, array $values): UpdatePendingRevision
    {
        $command = new UpdatePendingRevision($pending->id, $expectedVersion);
        $proposed = $pending->proposed;

        if ($values['title'] !== $proposed->title) {
            $command = $command->title($values['title']);
        }

        if ($values['body'] !== $proposed->body) {
            $command = $command->body($values['body']);
        }

        if ($type->has('excerpt') && $values['excerpt'] !== $proposed->excerpt) {
            $command = $command->excerpt($values['excerpt']);
        }

        foreach ($values['fields'] as $name => $value) {
            $stored = isset($type->fields[$name]) && null !== $value ? $type->fields[$name]->normalize($value) : $value;

            if ($stored !== ($proposed->fields[$name] ?? null)) {
                $command = $command->field($name, $value);
            }
        }

        return $command;
    }

    /**
     * The item as the form would make it, without saving it: for content checks while editing.
     *
     * @param Values      $values
     * @param string|null $authorId For a new item: its author
     */
    public function preview(ContentTypeDefinition $type, ?Content $item, array $values, ?string $authorId = null): Content
    {
        $fields = $item->fields ?? [];

        foreach ($values['fields'] as $name => $value) {
            if (null === $value) {
                unset($fields[$name]);
            } else {
                $fields[$name] = isset($type->fields[$name]) ? $type->fields[$name]->normalize($value) : $value;
            }
        }

        $now = $this->clock->now();

        return new Content(
            id: $item->id ?? '00000000-0000-0000-0000-000000000000',
            type: $type->id,
            status: $item->status ?? 'draft',
            locale: $item->locale ?? 'en',
            translationGroupId: $item?->translationGroupId,
            title: $values['title'],
            slug: '' === $values['slug'] ? ($item->slug ?? '') : $values['slug'],
            path: $item->path ?? '',
            parentId: $values['parent_id'],
            position: $values['position'] ?? $item->position ?? 0,
            excerpt: $values['excerpt'],
            body: $values['body'],
            bodyFormat: $item->bodyFormat ?? 'markdown',
            fields: $fields,
            authorId: \array_key_exists('author_id', $values) ? $values['author_id'] : ($item->authorId ?? $authorId),
            version: $item->version ?? 1,
            publishedAt: $item?->publishedAt,
            createdAt: $item->createdAt ?? $now,
            updatedAt: $now,
            deletedAt: $item?->deletedAt,
            hasPage: \array_key_exists('has_page', $values) ? $values['has_page'] : $item?->hasPage,
        );
    }

    /**
     * @param bool $applies Whether the field's group applies to the item: a required field of one that
     *                      doesn't isn't required of it, so its control isn't marked required
     */
    public function control(FieldDefinition $field, ?string $error, string $widget, bool $applies = true): FieldControl
    {
        $id = 'field-'.$field->name;
        $described = array_filter([null !== $field->help ? $id.'-help' : null, null !== $error ? $id.'-error' : null]);

        return new FieldControl(
            name: 'fields['.$field->name.']',
            id: $id,
            // A required checkbox would have to be ticked; a required yes/no only needs an answer, which it has.
            required: $field->required && $applies && 'checkbox' !== $widget,
            invalid: null !== $error,
            describedBy: [] === $described ? null : implode(' ', $described),
        );
    }

    /**
     * The widget the field is edited with: its own, or "text" (or "json" for values that aren't text)
     * when nothing provides it.
     */
    public function widget(FieldDefinition $field): string
    {
        $widget = $field->widget();

        return match (true) {
            $this->core->has($widget), isset($this->widgets[$widget]) => $widget,
            FieldStorage::TextList === $field->storage() => 'tags',
            FieldStorage::Unindexed === $field->storage() => 'json',
            default => 'text',
        };
    }

    public function render(FieldDefinition $field, mixed $value, ?string $error, bool $applies = true): Markup
    {
        $widget = $this->widget($field);
        $control = $this->control($field, $error, $widget, $applies);

        if ($this->core->has($widget)) {
            return $this->core->render($widget, $field, $value, $control);
        }

        $html = $this->extensionWidget($widget)->render($field, $value, $control);

        return $html instanceof Markup ? $html : new Markup(htmlspecialchars((string) $html), 'UTF-8');
    }

    /**
     * The fields a read-only view shows, as text: by their order and group, as the form has them, with only
     * plain values. Those an extension's widget shows (e.g. files, which may be private) and withheld ones
     * are left out, so the view never shows more than the editor would.
     *
     * @param array<string, mixed> $values The item's fields
     *
     * @return array<string, list<array{field: FieldDefinition, text: string}>> By group; "" for fields without one
     */
    public function readOnly(ContentTypeDefinition $type, array $values): array
    {
        $groups = [];

        foreach ($this->groups($type) as $group => $fields) {
            foreach ($fields as $field) {
                if ($this->core->has($this->widget($field)) && !$field->isWithheld($values)) {
                    $groups[$group][] = ['field' => $field, 'text' => $this->text($values[$field->name] ?? null)];
                }
            }
        }

        return $groups;
    }

    /**
     * Whether the type's form has a widget that takes files, so the editor sends it as multipart/form-data.
     */
    public function acceptsFiles(ContentTypeDefinition $type): bool
    {
        foreach ($type->fields as $field) {
            $widget = $this->widget($field);

            if (!$this->core->has($widget) && $this->extensionWidget($widget) instanceof AcceptsFilesInterface) {
                return true;
            }
        }

        return false;
    }

    /**
     * What the form sent, as values to save, with what couldn't be read as errors.
     *
     * @param Content|null $item  The item being edited, for widgets that take files
     * @param bool         $files Whether files that were sent are taken: only for an explicit save
     *
     * @return array{values: Values, errors: array<string, string>}
     */
    public function read(ContentTypeDefinition $type, Request $request, ?Content $item = null, bool $files = false): array
    {
        $input = $request->request;
        $sent = $input->all('fields');
        $uploads = $files ? $request->files->all('fields') : [];
        $fields = [];
        $errors = [];

        foreach ($type->fields as $name => $field) {
            $widget = $this->widget($field);

            try {
                if ($this->core->has($widget)) {
                    $fields[$name] = $this->core->value($widget, $field, $sent[$name] ?? null);

                    continue;
                }

                $implementation = $this->extensionWidget($widget);
                $file = \is_array($uploads[$name] ?? null) ? $uploads[$name]['file'] ?? null : null;
                $fields[$name] = $implementation instanceof AcceptsFilesInterface && $file instanceof UploadedFile && \UPLOAD_ERR_NO_FILE !== $file->getError()
                    ? $implementation->valueWithFile($field, $sent[$name] ?? null, $file, $item)
                    : $implementation->value($field, $sent[$name] ?? null);
            } catch (InvalidInputException $e) {
                $errors['fields.'.$name] = $e->getMessage();
                $fields[$name] = $sent[$name] ?? null;
            }
        }

        $position = trim($input->getString('position'));
        // Only those who may edit anyone's items choose the author; otherwise it stays as it is.
        $author = $input->has('author_id') ? ['author_id' => '' === $input->getString('author_id') ? null : $input->getString('author_id')] : [];
        // Only those who may publish see whether it has a page (a box, sent only when ticked): otherwise it
        // stays as it is. The type's default is kept as null, so the item follows a later change of it.
        $hasPage = $input->has('has_page_shown') ? ['has_page' => $input->has('has_page') === $type->pages ? null : $input->has('has_page')] : [];

        return [
            'values' => [
                // One line: its field wraps, so a browser may send line breaks (e.g. pasted ones)
                'title' => trim((string) preg_replace('/\s*[\r\n]+\s*/', ' ', $input->getString('title'))),
                'slug' => trim($input->getString('slug')),
                'body' => str_replace("\r\n", "\n", $input->getString('body')),
                'excerpt' => '' === trim($input->getString('excerpt')) ? null : trim($input->getString('excerpt')),
                'parent_id' => '' === $input->getString('parent_id') ? null : $input->getString('parent_id'),
                'position' => 1 === preg_match('/^\d+$/', $position) ? (int) $position : null,
                ...$author,
                ...$hasPage,
                'fields' => $fields,
            ],
            'errors' => $errors,
        ];
    }

    /**
     * Tells the widgets that asked to hear of it that the form's item is saved.
     *
     * @param PendingRevision|null $changes The person's changes to it, when the save went to them
     *
     * @return list<FieldDefinition> Those whose widget failed at it, which is logged: the item is saved all the same
     */
    public function saved(ContentTypeDefinition $type, Request $request, Content $item, ?PendingRevision $changes = null): array
    {
        $failed = [];
        $sent = $request->request->all('fields');
        $uploads = $request->files->all('fields');

        foreach ($type->fields as $name => $field) {
            $widget = $this->widget($field);
            $implementation = $this->core->has($widget) ? null : $this->extensionWidget($widget);

            if ($implementation instanceof AfterSaveInterface) {
                $file = \is_array($uploads[$name] ?? null) ? $uploads[$name]['file'] ?? null : null;

                try {
                    $implementation->saved($field, $sent[$name] ?? null, $file instanceof UploadedFile && $file->isValid(), $item, $changes);
                } catch (\Throwable $e) {
                    $this->logger->error('What the field "{field}" does after a save failed for {id}: {message}', ['field' => $name, 'id' => $item->id, 'message' => $e->getMessage(), 'exception' => $e]);
                    $failed[] = $field;
                }
            }
        }

        return $failed;
    }

    /**
     * @param Values $values
     */
    public function create(ContentTypeDefinition $type, array $values, ?string $actorId): CreateContent
    {
        return new CreateContent(
            $type->id,
            $values['title'],
            body: $values['body'],
            slug: '' === $values['slug'] ? null : $values['slug'],
            excerpt: $type->has('excerpt') ? $values['excerpt'] : null,
            fields: array_filter($values['fields'], static fn (mixed $value): bool => null !== $value),
            parentId: $type->has('hierarchical') ? $values['parent_id'] : null,
            position: $type->has('hierarchical') ? $values['position'] : null,
            authorId: $type->has('author') ? ($values['author_id'] ?? $actorId) : null,
            actorId: $actorId,
            hasPage: $values['has_page'] ?? null,
        );
    }

    /**
     * The changes the form makes to the item; unchanged values are left out.
     *
     * @param int    $expectedVersion The version the editor opened
     * @param Values $values
     */
    public function update(ContentTypeDefinition $type, Content $item, int $expectedVersion, array $values, ?string $actorId): UpdateContent
    {
        $command = new UpdateContent($item->id, $expectedVersion, actorId: $actorId);

        if ($values['title'] !== $item->title) {
            $command = $command->title($values['title']);
        }

        if ('' !== $values['slug'] && $values['slug'] !== $item->slug) {
            $command = $command->slug($values['slug']);
        }

        if ($values['body'] !== $item->body) {
            $command = $command->body($values['body']);
        }

        if ($type->has('excerpt') && $values['excerpt'] !== $item->excerpt) {
            $command = $command->excerpt($values['excerpt']);
        }

        if ($type->has('hierarchical')) {
            if ($values['parent_id'] !== $item->parentId) {
                $command = $command->parent($values['parent_id']);
            }

            if (null !== $values['position'] && $values['position'] !== $item->position) {
                $command = $command->position($values['position']);
            }
        }

        if ($type->has('author') && \array_key_exists('author_id', $values) && $values['author_id'] !== $item->authorId) {
            $command = $command->author($values['author_id']);
        }

        if (\array_key_exists('has_page', $values) && $values['has_page'] !== $item->hasPage) {
            $command = $command->hasPage($values['has_page']);
        }

        foreach ($values['fields'] as $name => $value) {
            // Compared as stored, e.g. a date and time in UTC.
            $stored = isset($type->fields[$name]) && null !== $value ? $type->fields[$name]->normalize($value) : $value;

            if ($stored !== ($item->fields[$name] ?? null)) {
                $command = $command->field($name, $value);
            }
        }

        return $command;
    }

    private function text(mixed $value): string
    {
        return match (true) {
            null === $value, '' === $value, [] === $value => '—',
            \is_bool($value) => $this->translator->trans($value ? 'Yes' : 'No', [], 'quire-admin'),
            \is_scalar($value) => (string) $value,
            $value instanceof \DateTimeInterface => $value->format('Y-m-d H:i'),
            \is_array($value) && array_is_list($value) && array_all($value, static fn (mixed $part): bool => \is_scalar($part)) => implode(', ', array_map(static fn (mixed $part): string => \is_scalar($part) ? (string) $part : '', $value)),
            default => (string) json_encode($value, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE | \JSON_PARTIAL_OUTPUT_ON_ERROR),
        };
    }

    private function extensionWidget(string $widget): FieldWidgetInterface
    {
        return $this->services->get($this->widgets[$widget]['class'] ?? throw new \LogicException(\sprintf('No widget "%s".', $widget)));
    }
}
