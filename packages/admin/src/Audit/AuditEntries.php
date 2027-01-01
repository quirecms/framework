<?php

declare(strict_types=1);

namespace Quire\Admin\Audit;

use Quire\Admin\Site\SettingHomes;
use Quire\Audit\AuditEntry;
use Quire\Audit\Origin;
use Quire\Clock\Instant;
use Quire\Content\Action\ContentAccess;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Extension\InstalledExtensions;
use Quire\Permission\Permissions;
use Quire\Permission\StrictGrants;
use Quire\Settings\SettingsSchema;
use Quire\Theme\Themes;
use Quire\Translation\Labels;
use Quire\User\User;
use Quire\User\UserRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Service\ResetInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Audit entries as people read them: a sentence (the translation "audit.<action>" of the domain
 * "quire-admin", which extensions add for their actions), links to who and what, and the details.
 *
 * @internal
 */
final class AuditEntries implements ResetInterface
{
    /** Details the sentence or the links say already */
    private const array HIDDEN_DETAILS = ['type', 'locale', 'status', 'pending_revision', 'version', 'firewall', 'transition', 'sensitive', 'verdict', 'comment', 'reply_to', 'on'];

    /** Details in this order; others after them, by name (PostgreSQL keeps JSON objects' keys in an order of its own) */
    private const array DETAIL_ORDER = ['changed', 'from', 'to', 'added', 'removed', 'granted', 'revoked', 'roles', 'at', 'reason', 'reassigned_to'];

    /** @var array<string, User|null> */
    private array $users = [];

    /** @var array<string, Content|null> */
    private array $content = [];

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly ContentRepository $contentRepository,
        private readonly Permissions $permissions,
        private readonly SettingsSchema $settings,
        private readonly UrlGeneratorInterface $urls,
        private readonly TranslatorInterface $translator,
        private readonly InstalledExtensions $installed,
        private readonly Labels $labels,
        private readonly SettingHomes $homes,
        private readonly ContentTypeRegistry $types,
        private readonly DetailValues $values,
        private readonly ContentAccess $access,
        private readonly StrictGrants $grants,
        private readonly Themes $themes,
    ) {
    }

    /**
     * "undescribed" is the action's name when no text describes it, "technical" is for a detail nothing names or
     * says in words, and "raw" is what was recorded when "value" says it otherwise: a page shows these only with
     * "Developer details".
     *
     * @param iterable<AuditEntry> $entries
     *
     * @return list<array{entry: AuditEntry, summary: string, undescribed: ?string, subject: string, subject_url: ?string, actor: string, actor_url: ?string, via: string, command: ?string, details: list<array{name: string, label: string, value: string, raw: ?string, technical: bool}>}>
     */
    public function present(iterable $entries, string $timezone): array
    {
        $entries = array_values([...$entries]);
        $presented = [];
        $this->load($entries);

        foreach ($entries as $entry) {
            $presented[] = [
                'entry' => $entry,
                'summary' => $this->summary($entry),
                'undescribed' => $this->isDescribed($entry) ? null : $entry->action,
                'subject' => $this->subjectName($entry),
                'subject_url' => $this->subjectUrl($entry),
                'actor' => $entry->actorName ?? $this->translator->trans('audit.origin.'.$entry->origin->value, [], 'quire-admin'),
                'actor_url' => null !== $entry->actorId && $this->user($entry->actorId) instanceof User ? $this->urls->generate('quire_admin_user', ['id' => $entry->actorId]) : null,
                'via' => $this->via($entry),
                // It has the value in it
                'command' => $this->values->isSecret($entry) ? null : $entry->command,
                'details' => $this->details($entry, $timezone),
            ];
        }

        return $presented;
    }

    public function summary(AuditEntry $entry): string
    {
        // An action nothing describes, e.g. of an extension without texts for it: which one is a developer detail
        if (!$this->isDescribed($entry)) {
            $extension = $this->installed->extensionsAndThemes()[(string) strstr($entry->action, '.', true)] ?? null;

            return null === $extension
                ? $this->translator->trans('Changed something', [], 'quire-admin')
                : $this->translator->trans('Changed something in {extension}', ['extension' => $extension->title], 'quire-admin');
        }

        // "failed" is recorded only when it did, and a text that asks for a missing detail shows its name instead
        $subject = $this->knownName($entry);
        $parameters = ['subject' => $subject ?? $entry->subjectLabel ?? '', 'failed' => 'false'];
        // Recorded with its ID for a name; an entry without any says nothing about one
        $nameless = null === $subject && null !== $entry->subjectLabel;

        foreach ($entry->details as $name => $value) {
            $parameters[$name] = match (true) {
                \is_array($value) && array_is_list($value) => implode(', ', array_map($this->text(...), $value)),
                default => $this->text($value),
            };
        }

        // The details a sentence names; those it's worded by, e.g. "transition", stay as they were recorded
        foreach ($this->values->isCore($entry) ? ['ability' => $this->values->ability(...), 'document' => $this->documentName(...)] : [] as $name => $named) {
            if (\is_string($entry->details[$name] ?? null)) {
                $known = $named($entry->details[$name]);
                $parameters[$name] = $known ?? '';
                $nameless = $nameless || null === $known;
            }
        }

        $domain = $this->domain($entry);
        $said = null;

        // The role one person gets a permission through has the permission's own name
        if ($this->isPersonal($entry)) {
            $said = $this->worded('audit.'.$entry->action.'.personal', $parameters, $domain);
        }

        $own = $this->ownPermission($entry);

        if (null !== $own) {
            $said = $this->worded('audit.'.$entry->action.'.'.$own['how'], ['ability' => $own['name']] + $parameters, $domain);
        }

        // Something it's about is gone: the sentence without its name, where there is one
        if ($nameless) {
            $said ??= $this->worded('audit.'.$entry->action.'.unnamed', $parameters, $domain);
        }

        return $said ?? $this->translator->trans('audit.'.$entry->action, $parameters, $domain);
    }

    /**
     * Whether the entry is about the role that one person gets a permission through.
     */
    private function isPersonal(AuditEntry $entry): bool
    {
        $ability = $entry->details['ability'] ?? null;

        return 'role' === $entry->subjectType && null !== $entry->subjectId && \is_string($ability) && $ability === $this->grants->abilityFor($entry->subjectId);
    }

    /**
     * The one protected permission the entry gives a person, or takes from them, on their own: through the role
     * that's there for it, and with nothing else. Null for any other entry.
     *
     * @return array{how: 'given'|'taken', name: string}|null
     */
    private function ownPermission(AuditEntry $entry): ?array
    {
        $added = (array) ($entry->details['added'] ?? []);
        $removed = (array) ($entry->details['removed'] ?? []);
        $role = [...$added, ...$removed][0] ?? null;

        if ('user.strict_roles_changed' !== $entry->action || 1 !== \count($added) + \count($removed) || !\is_string($role)) {
            return null;
        }

        $ability = $this->grants->abilityFor($role);
        $name = null === $ability ? null : $this->values->ability($ability);

        return null === $name ? null : ['how' => [] === $added ? 'taken' : 'given', 'name' => $name];
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function worded(string $key, array $parameters, string $domain): ?string
    {
        // Without the parameters first: see isDescribed()
        return $key === $this->translator->trans($key, [], $domain) ? null : $this->translator->trans($key, $parameters, $domain);
    }

    /**
     * The same action done to several things, as one sentence: the translation "audit.fold.<action>" with
     * their {count}, e.g. "Added 9 files to the media library", or the entry's own sentence "and 8 more".
     */
    public function together(AuditEntry $entry, int $count): string
    {
        $key = 'audit.fold.'.$entry->action;
        $domain = $this->domain($entry);
        $said = $this->translator->trans($key, ['count' => $count], $domain);

        return $said !== $key ? $said : $this->translator->trans('{summary} and {count, plural, one {# more} other {# more}}', ['summary' => $this->summary($entry), 'count' => $count - 1], 'quire-admin');
    }

    /**
     * What a job or a command did in one go to several items of a type, as one sentence: the translation
     * "audit.fold.run.<action>" with the items as the type counts them, e.g. "Published 29 releases"; for
     * anything else, as {@see together()}.
     */
    public function ofRun(AuditEntry $entry, int $count): string
    {
        if (1 === $count) {
            return $this->summary($entry);
        }

        $type = $entry->details['type'] ?? null;

        if ('content' === $entry->subjectType && \is_string($type) && $this->types->has($type)) {
            $transition = $entry->details['transition'] ?? null;
            $key = 'audit.fold.run.'.$entry->action;
            $said = $this->translator->trans($key, ['items' => $this->labels->phrase($this->types->get($type), 'count', ['count' => $count]), 'transition' => \is_string($transition) ? $transition : ''], 'quire-admin');

            if ($said !== $key) {
                return $said;
            }
        }

        return $this->together($entry, $count);
    }

    /**
     * An extension's actions ("<its ID>.<verb>") are described in its own texts, core's in the admin's.
     */
    private function domain(AuditEntry $entry): string
    {
        $prefix = strstr($entry->action, '.', true);

        return false !== $prefix && $this->installed->has($prefix) ? $prefix : 'quire-admin';
    }

    /**
     * Asked without the details: a translator's fallback puts them into the key itself, e.g. a detail "on" into
     * "audit.content…".
     */
    private function isDescribed(AuditEntry $entry): bool
    {
        $key = 'audit.'.$entry->action;
        $domain = $this->domain($entry);

        return $this->translator->trans($key, [], $domain) !== $key;
    }

    /**
     * What the entry is about, as people read it: what still exists by its name in the page's language,
     * anything else by the name it had when the entry was recorded.
     */
    public function subjectName(AuditEntry $entry): string
    {
        return $this->knownName($entry) ?? $entry->subjectLabel ?? '';
    }

    /**
     * Its name, or null when only its ID is known.
     */
    private function knownName(AuditEntry $entry): ?string
    {
        $id = $entry->subjectId;
        $now = null === $id ? null : match ($entry->subjectType) {
            'setting' => $this->settings->has($id) ? $this->labels->setting($this->settings->get($id)) : null,
            'role' => $this->values->role($id),
            'extension', 'theme' => ($this->installed->extensionsAndThemes()[$id] ?? null)?->title,
            'menu' => ($this->themes->menus()[$id] ?? null)?->label,
            default => null,
        };

        return $now ?? ($entry->subjectLabel === $id ? null : $entry->subjectLabel);
    }

    /**
     * A content type made in the admin, as the site calls it.
     */
    private function documentName(string $type): ?string
    {
        return $this->types->has($type) ? $this->labels->type($this->types->get($type)) : null;
    }

    /**
     * Where the subject can be seen now; null when it's gone, or has no page.
     */
    public function subjectUrl(AuditEntry $entry): ?string
    {
        $id = $entry->subjectId;

        if (null === $id) {
            return null;
        }

        return match ($entry->subjectType) {
            'content' => $this->itemUrl($id),
            'user' => $this->user($id) instanceof User ? $this->urls->generate('quire_admin_user', ['id' => $id]) : null,
            'role' => $this->permissions->hasRole($id) ? $this->urls->generate('quire_admin_role', ['role' => $id]) : null,
            'setting' => $this->settings->has($id) ? $this->homes->url($this->settings->get($id)) : null,
            'theme' => $this->urls->generate('quire_admin_themes'),
            'extension' => $this->urls->generate('quire_admin_extensions'),
            default => null,
        };
    }

    private function itemUrl(string $id): ?string
    {
        $item = $this->item($id);

        // When its type is gone, with the extension that brought it, so is its page
        return $item instanceof Content && $this->types->has($item->type) ? $this->urls->generate('quire_admin_content_edit', ['type' => $item->type, 'id' => $id]) : null;
    }

    private function via(AuditEntry $entry): string
    {
        $via = $entry->via;

        return match ($entry->origin) {
            Origin::Web => null !== $via && str_starts_with($via, 'quire_admin') ? $this->translator->trans('audit.via.admin', [], 'quire-admin') : $this->translator->trans('audit.via.website', [], 'quire-admin'),
            Origin::Console => $via ?? '',
            Origin::Job => $this->translator->trans('audit.via.job', ['job' => null === $via ? '' : substr($via, (int) strrpos('\\'.$via, '\\'))], 'quire-admin'),
        };
    }

    /**
     * @return list<array{name: string, label: string, value: string, raw: ?string, technical: bool}>
     */
    private function details(AuditEntry $entry, string $timezone): array
    {
        $details = [];

        if (true === ($entry->details['sensitive'] ?? null)) {
            $details[] = ['name' => 'value', 'label' => $this->translator->trans('audit.detail.value', [], 'quire-admin'), 'value' => $this->translator->trans('Not recorded: the setting is sensitive.', [], 'quire-admin'), 'raw' => null, 'technical' => false];
        }

        $own = null !== $this->ownPermission($entry);
        // A permission set up for single people reaches nobody until the first is given it, said right after
        $nobodyYet = 'role.strict_granted' === $entry->action && $this->isPersonal($entry) && 0 === ($entry->details['reaches'] ?? null);
        $domain = $this->domain($entry);
        $order = array_flip(self::DETAIL_ORDER);
        $names = array_keys($entry->details);
        usort($names, static fn (string $a, string $b): int => [$order[$a] ?? \PHP_INT_MAX, $a] <=> [$order[$b] ?? \PHP_INT_MAX, $b]);

        foreach ($names as $name) {
            $value = $entry->details[$name];

            if (\in_array($name, self::HIDDEN_DETAILS, true) || [] === $value || $nobodyYet && 'reaches' === $name) {
                continue;
            }

            $from = 'content.duplicated' === $entry->action && 'from' === $name;
            // An extension's details are named in its own texts, or as core's are
            $key = 'audit.detail.'.($from ? 'copy_of' : $name);
            $label = $this->translator->trans($key, [], $domain);
            $label = $label === $key ? $this->translator->trans($key, [], 'quire-admin') : $label;
            $raw = $this->value($value);
            $said = match (true) {
                $from => $this->originalTitle($value),
                'at' === $name && \is_string($value) => $this->time($value, $timezone),
                default => $this->values->said($entry, $name, $value),
            };
            // What the sentence names already isn't said twice
            $named = 'ability' === $name && 'role' === $entry->subjectType && $this->values->isCore($entry) || $own && \in_array($name, ['added', 'removed', 'abilities'], true);
            $technical = $label === $key || null === $said || $named;
            $details[] = [
                'name' => $name,
                'label' => $technical ? $name : $label,
                'value' => $technical ? $raw : $said,
                'raw' => $technical || $said === $raw || $this->values->isSecret($entry) ? null : $raw,
                'technical' => $technical,
            ];
        }

        // A change is said with both sides, or with what it is now; what it was says nothing alone
        $unsaid = array_column($details, 'technical', 'name');

        if ($unsaid['to'] ?? false) {
            $details = array_map(static fn (array $detail): array => 'from' === $detail['name'] ? ['technical' => true] + $detail : $detail, $details);
        }

        return $details;
    }

    /**
     * The title of what an item was made from, for who may open it: the log itself asks no more than the
     * right to read it.
     */
    private function originalTitle(mixed $id): ?string
    {
        $item = \is_string($id) ? $this->item($id) : null;

        return $item instanceof Content && $this->types->has($item->type) && $this->access->mayEdit($item) ? $item->title : null;
    }

    /**
     * As it was recorded.
     */
    private function value(mixed $value): string
    {
        return \is_array($value) && array_is_list($value) && [] === array_filter($value, static fn (mixed $item): bool => !\is_scalar($item))
            ? implode(', ', array_map($this->text(...), $value))
            : $this->text($value);
    }

    private function text(mixed $value): string
    {
        return match (true) {
            null === $value => '—',
            true === $value => 'true',
            false === $value => 'false',
            \is_scalar($value) => (string) $value,
            default => (string) json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE),
        };
    }

    private function time(string $value, string $timezone): string
    {
        return Instant::tryParse($value)?->setTimezone(new \DateTimeZone($timezone))->format('Y-m-d H:i') ?? $value;
    }

    /**
     * The people and items the entries are by and about, all at once.
     *
     * @param list<AuditEntry> $entries
     */
    private function load(array $entries): void
    {
        $users = array_filter([...array_map(static fn (AuditEntry $entry): ?string => $entry->actorId, $entries), ...array_map(static fn (AuditEntry $entry): ?string => 'user' === $entry->subjectType ? $entry->subjectId : null, $entries)], \is_string(...));
        $items = array_filter([...array_map(static fn (AuditEntry $entry): ?string => 'content' === $entry->subjectType ? $entry->subjectId : null, $entries), ...array_map(static fn (AuditEntry $entry): mixed => 'content.duplicated' === $entry->action ? $entry->details['from'] ?? null : null, $entries)], \is_string(...));
        $missing = array_values(array_diff(array_unique($users), array_keys($this->users)));
        $found = $this->userRepository->findMany($missing);

        foreach ($missing as $id) {
            $this->users[$id] = $found[$id] ?? null;
        }

        $missing = array_values(array_diff(array_unique($items), array_keys($this->content)));
        $found = $this->contentRepository->findMany($missing);

        foreach ($missing as $id) {
            $this->content[$id] = $found[$id] ?? null;
        }
    }

    public function reset(): void
    {
        $this->users = [];
        $this->content = [];
    }

    private function user(string $id): ?User
    {
        if (!\array_key_exists($id, $this->users)) {
            $this->users[$id] = $this->userRepository->find($id);
        }

        return $this->users[$id];
    }

    private function item(string $id): ?Content
    {
        if (!\array_key_exists($id, $this->content)) {
            $this->content[$id] = $this->contentRepository->find($id);
        }

        return $this->content[$id];
    }
}
