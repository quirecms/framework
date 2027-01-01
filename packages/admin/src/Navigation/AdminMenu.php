<?php

declare(strict_types=1);

namespace Quire\Admin\Navigation;

use Quire\Admin\Content\ContentLists;
use Quire\Admin\Controller\RolesController;
use Quire\Admin\Extend\Admin;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Permission\Permissions;
use Quire\Translation\Labels;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The admin menu, as the current user may see it: a list per content type they may edit, and the entries
 * of {@see Admin::menu()}, by section.
 *
 * @api
 *
 * @phpstan-type Entry array{id: string, label: string, route: string, parameters: array<string, string>, ability: ?string, section: string, order: int, group: ?string, owner: string, synonyms?: list<string>}
 */
final readonly class AdminMenu
{
    /**
     * @param list<Entry> $entries
     */
    public function __construct(
        #[Autowire(param: Admin::MENU_PARAMETER)]
        private array $entries,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private RequestStack $requests,
        private TranslatorInterface $translator,
        private ContentLists $contentLists,
        private Labels $labels,
        private Permissions $permissions,
    ) {
    }

    /**
     * What the user may open.
     *
     * @return array<string, list<MenuItem>> Non-empty sections, in the order of {@see Admin::SECTIONS}
     */
    public function sections(): array
    {
        // A list per content type the user may edit, before the entries extensions add to the section.
        $entries = [...array_map(fn (ContentTypeDefinition $type, int $position): array => [
            'id' => 'quire-admin.content.'.$type->id,
            'label' => $this->labels->type($type, plural: true),
            'route' => 'quire_admin_content',
            'parameters' => ['type' => $type->id],
            'ability' => null,
            'section' => 'content',
            'order' => $position - 1000,
            'group' => null,
            'synonyms' => [],
            // Named already (Labels), not a text of its owner's to translate again
            'owner' => '',
        ], $this->contentLists->listableTypes(), array_keys($this->contentLists->listableTypes())), ...$this->entries];
        $menu = array_fill_keys(Admin::SECTIONS, []);

        foreach ($this->items(array_filter($entries, $this->mayOpen(...))) as [$section, $item]) {
            $menu[$section][] = $item;
        }

        return array_filter($menu);
    }

    /**
     * The section "site" as its pages list it: the site's own entries, then each group's. Besides what the user may
     * open, it has what takes a protected permission, locked, for those who manage permissions: the page says who can
     * give it. Empty when they may open nothing there.
     *
     * @return array<string, list<MenuItem>> By group, "" for the site's own; only groups with entries
     */
    public function site(): array
    {
        $site = array_filter($this->entries, static fn (array $entry): bool => 'site' === $entry['section']);

        if (!array_any($site, fn (array $entry): bool => $this->mayOpen($entry))) {
            return [];
        }

        $manages = $this->security->isGranted(RolesController::ABILITY);
        $shown = array_filter($site, fn (array $entry): bool => $this->mayOpen($entry) || ($manages && null !== $entry['ability'] && $this->permissions->isStrict($entry['ability'])));
        $groups = ['' => [], ...array_fill_keys(Admin::SITE_GROUPS, [])];

        foreach ($this->items($shown) as [, $item]) {
            $groups[(string) $item->group][] = $item;
        }

        return array_filter($groups);
    }

    /**
     * One entry, by its ID; null when there's none or the user may not open it.
     *
     * @internal
     */
    public function entry(string $id): ?MenuItem
    {
        $entry = array_find($this->entries, static fn (array $entry): bool => $id === $entry['id']);

        return null !== $entry && $this->mayOpen($entry) ? $this->items([$entry])[0][1] : null;
    }

    /**
     * Where the user finds an extension in the admin: the lists of its content types, then its own pages, those
     * in the section "site" said to be there, e.g. "Site › Forms".
     *
     * @internal
     *
     * @return list<array{label: string, url: string}>
     */
    public function of(string $extension): array
    {
        $found = [];

        foreach ($this->contentLists->listableTypes() as $type) {
            if ($extension === $type->owner) {
                $found[] = ['label' => $this->labels->type($type, plural: true), 'url' => $this->urls->generate('quire_admin_content', ['type' => $type->id])];
            }
        }

        foreach ($this->items(array_filter($this->entries, fn (array $entry): bool => $extension === $entry['owner'] && $this->mayOpen($entry))) as [$section, $item]) {
            $found[] = ['label' => 'site' === $section ? $this->translator->trans('section.site', [], 'quire-admin').' › '.$item->label : $item->label, 'url' => $item->url];
        }

        return $found;
    }

    /**
     * @param Entry $entry
     */
    private function mayOpen(array $entry): bool
    {
        return null === $entry['ability'] || $this->security->isGranted($entry['ability']);
    }

    /**
     * @param array<int, Entry> $entries
     *
     * @return list<array{string, MenuItem}> Each with its section, in order
     */
    private function items(array $entries): array
    {
        usort($entries, static fn (array $a, array $b): int => [$a['order'], $a['id']] <=> [$b['order'], $b['id']]);
        $currentPath = $this->requests->getMainRequest()?->getPathInfo() ?? '';
        $urls = [];
        $current = null;
        $longest = -1;

        foreach ($entries as $entry) {
            $url = $urls[$entry['id']] = $this->urls->generate($entry['route'], $entry['parameters']);
            $path = parse_url($url, \PHP_URL_PATH);
            $path = \is_string($path) ? $path : $url;

            // The entry whose page is the longest prefix of the current page is current: on a page below
            // "Posts", e.g. a post being edited, "Posts" is.
            if (\strlen($path) > $longest && ($currentPath === $path || str_starts_with($currentPath, rtrim($path, '/').'/'))) {
                [$current, $longest] = [$entry['id'], \strlen($path)];
            }
        }

        return array_map(fn (array $entry): array => [$entry['section'], new MenuItem(
            $entry['id'],
            '' === $entry['owner'] ? $entry['label'] : $this->translator->trans($entry['label'], [], Labels::domainOf($entry['owner'])),
            $urls[$entry['id']],
            $entry['id'] === $current,
            $entry['group'],
            !$this->mayOpen($entry),
            '' === $entry['owner'] ? [] : array_map(fn (string $synonym): string => $this->translator->trans($synonym, [], Labels::domainOf($entry['owner'])), $entry['synonyms'] ?? []),
        )], $entries);
    }
}
