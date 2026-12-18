<?php

declare(strict_types=1);

namespace Quire\Admin\Controller;

use Psr\Clock\ClockInterface;
use Quire\Action\Actions;
use Quire\Action\Exception\ActionDeniedException;
use Quire\Action\Exception\InvalidArgumentsException;
use Quire\Admin\Content\Form\CoreWidgets;
use Quire\Admin\Site\Menu\MenuChanges;
use Quire\Admin\Site\Menu\MenuEdit;
use Quire\Admin\Site\Menu\MenuEditRefusedException;
use Quire\Admin\Site\Menu\MenuRows;
use Quire\Audit\AuditEntry;
use Quire\Audit\AuditLog;
use Quire\Audit\AuditUndo;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Http\Controller\NavigationPreviewController;
use Quire\Permission\Exception\MissingAbilityException;
use Quire\Theme\Navigation\Menu\InvalidMenuException;
use Quire\Theme\Navigation\Menu\MenuItem;
use Quire\Theme\Navigation\Menu\Menus;
use Quire\Theme\Navigation\Menu\MenuTree;
use Quire\Theme\Navigation\Menu\StaleMenuException;
use Quire\Theme\Navigation\Menu\StoredMenu;
use Quire\Theme\Navigation\Navigation;
use Quire\Theme\Navigation\NavigationItem;
use Quire\Theme\Navigation\NavigationPreview;
use Quire\Theme\Navigation\ThemeMenu;
use Quire\Theme\Themes;
use Quire\Translation\Labels;
use Quire\User\CurrentUser;
use Quire\User\User;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Site › Navigation menu: the menus the theme draws, edited one at a time in a draft everyone who may
 * change them shares, then published, which the action "navigation.publish" does and the audit log
 * records. Every change is a form post, so all of it works without a script: add, change, move and
 * remove an entry, undo the last change, preview the draft on the site, publish.
 *
 * @internal
 */
final readonly class NavigationController
{
    public const string ABILITY = NavigationPreview::ABILITY;

    public const string CSRF_TOKEN = 'quire_admin_navigation';

    /** How many recent items "Goes to" offers without a script (one types to find the others) */
    private const int CHOICES = 30;

    /** The most moves one request makes, e.g. a row dragged far in a long menu */
    private const int MOVES = 100;

    public function __construct(
        private Themes $themes,
        private Menus $menus,
        private MenuRows $rows,
        private Navigation $navigation,
        private ContentRepository $content,
        private ContentTypeRegistry $types,
        private Permalinks $permalinks,
        private Labels $labels,
        private Actions $actions,
        private AuditLog $log,
        private AuditUndo $undo,
        private CurrentUser $users,
        private CoreWidgets $widgets,
        private Security $security,
        private CsrfTokenManagerInterface $csrf,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private Environment $twig,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(Request $request, ?string $menu = null): Response
    {
        $this->assertAllowed();
        $declared = $this->themes->menus();

        if ([] === $declared) {
            return new Response($this->twig->render('@quire_admin/site/navigation.html.twig', ['theme_menus' => [], 'theme_menu' => null]));
        }

        $theme = $this->declared($menu ?? array_key_first($declared));
        $item = $request->query->getString('item');

        $focus = $request->query->getString('focus');
        $goes = $request->query->getString('goes');
        $under = $request->query->getString('under');

        return $this->page($theme, '' === $item ? null : ['id' => 'new' === $item ? null : $item, 'under' => '' === $under ? null : $under], \in_array($goes, [MenuItem::CONTENT, MenuItem::LIST, MenuItem::URL], true) ? ['goes' => $goes] : [], focus: '' === $focus ? null : $focus);
    }

    /**
     * One change to the menu's draft, or its publish, as the form's "do" says.
     */
    public function change(Request $request, string $menu): Response
    {
        $this->assertAllowed();
        $this->assertToken($request);
        $theme = $this->declared($menu);
        $stored = $this->menus->find($menu);
        $draft = $this->draftOf($theme, $stored);
        $version = $request->request->getInt('version');
        $id = $request->request->getString('id');
        $do = $request->request->getString('do');

        try {
            return match ($do) {
                'add', 'save' => $this->saveEntry($request, $theme, $draft, $version, 'save' === $do ? $id : null),
                'move' => $this->move($request, $theme, $draft, $version, $id, $request->request->getString('direction')),
                'remove' => $this->remove($request, $theme, $draft, $version, $id),
                'undo' => $this->undoDraft($request, $theme),
                'publish' => $this->publish($request, $theme, $stored, $version),
                default => throw new NotFoundHttpException(\sprintf('The menu editor doesn\'t "%s".', $do)),
            };
        } catch (StaleMenuException) {
            $this->flash($request, 'error', $this->translator->trans('Someone changed this menu’s draft since you opened it. Nothing was saved: see their change, then make yours again.', [], 'quire-admin'));
        } catch (MenuEditRefusedException $e) {
            $this->flash($request, 'error', $this->refusal($e, $draft, $theme));
        }

        return $this->back($theme->name);
    }

    /**
     * Takes back the person's own publish of a menu, while nothing came after it: it publishes the menu
     * that was there before.
     */
    public function undoPublish(Request $request): RedirectResponse
    {
        $this->assertAllowed();
        $this->assertToken($request);
        $entry = $this->log->get($request->request->getString('entry'));
        $user = $this->users->get();

        if (!$entry instanceof AuditEntry || 'navigation.published' !== $entry->action || !$user instanceof User || $user->id !== $entry->actorId) {
            throw new AccessDeniedHttpException('Only your own publish of a menu is undone here.');
        }

        try {
            $this->undo->undo($entry);
            $this->flash($request, 'success', $this->translator->trans('{count, plural, one {Undone.} other {# undone.}}', ['count' => 1], 'quire-admin'));
        } catch (ActionDeniedException $e) {
            throw new AccessDeniedHttpException($e->getMessage(), $e);
        } catch (\LogicException|InvalidArgumentsException|InvalidMenuException $e) {
            $this->flash($request, 'error', $this->translator->trans('It couldn’t be undone: {problem}', ['problem' => $e instanceof InvalidArgumentsException ? implode(' ', $e->errors) : $e->getMessage()], 'quire-admin'));
        }

        $name = (string) $entry->subjectId;

        return $this->back(isset($this->themes->menus()[$name]) ? $name : null);
    }

    /**
     * @param array{id: ?string, under: ?string}|null  $form   The entry being added (no ID) or changed, if any
     * @param array<string, mixed>                     $sent   What the form sent, shown again with its errors
     * @param list<array{field: string, text: string}> $errors
     */
    private function page(ThemeMenu $theme, ?array $form, array $sent = [], array $errors = [], ?string $focus = null): Response
    {
        $stored = $this->menus->find($theme->name);
        $published = $this->publishedOf($theme, $stored);
        $draft = $stored?->draft;
        $current = $draft ?? $published;
        $editing = null === ($form['id'] ?? null) ? null : MenuEdit::locate($current, $form['id']);

        if (null !== $form && null !== $form['id'] && null === $editing) {
            throw new NotFoundHttpException('That entry isn\'t in the menu any more.');
        }

        $menus = [];

        foreach ($this->themes->menus() as $name => $declared) {
            $other = $name === $theme->name ? $stored : $this->menus->find($name);
            $otherCurrent = $other->draft ?? $this->publishedOf($declared, $other);
            $menus[] = [
                'name' => $name,
                'label' => $declared->label,
                'description' => $declared->description,
                'count' => $otherCurrent->count(),
                'changes' => $other?->draft instanceof MenuTree ? MenuChanges::count($this->publishedOf($declared, $other), $other->draft) : 0,
                'current' => $name === $theme->name,
            ];
        }

        $entry = $editing['item'] ?? null;

        return new Response($this->twig->render('@quire_admin/site/navigation.html.twig', [
            'theme_menus' => $menus,
            'theme_menu' => $theme,
            'stored' => $stored,
            'never_published' => !$stored?->published instanceof MenuTree,
            'version' => $stored->version ?? 0,
            'rows' => $this->refusals($this->rows->rows($current, $theme->depth), $current, $theme),
            'changes' => $draft instanceof MenuTree ? MenuChanges::count($published, $draft) : 0,
            'has_draft' => $draft instanceof MenuTree,
            'can_undo' => ($stored->undoable ?? 0) > 0,
            'form' => null === $form ? null : [
                'id' => $form['id'],
                'name' => $entry instanceof MenuItem ? $this->rows->name($entry) : null,
                'under' => $form['under'],
                'goes' => $sent['goes'] ?? $entry->kind ?? MenuItem::CONTENT,
                'content' => $sent['content'] ?? (MenuItem::CONTENT === $entry?->kind ? $entry->target : ''),
                'list' => $sent['list'] ?? (MenuItem::LIST === $entry?->kind ? $entry->target : ''),
                'url' => $sent['url'] ?? (MenuItem::URL === $entry?->kind ? $entry->target : ''),
                'title' => $sent['title'] ?? $entry->title ?? '',
                'choices' => $this->contentChoices(MenuItem::CONTENT === $entry?->kind ? $entry->target : null),
                'lists' => $this->listChoices(),
                'parents' => $this->parents($current, $theme->depth, $form['id']),
                'errors' => $errors,
            ],
            'combobox' => $this->widgets->comboboxLabels(),
            'search_types' => implode(',', array_keys($this->pageTypes())),
            'focus' => $focus,
            'preview_token' => NavigationPreviewController::CSRF_TOKEN,
        ]), [] === $errors ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @param string|null $id The entry changed, or null for a new one
     */
    private function saveEntry(Request $request, ThemeMenu $theme, MenuTree $draft, int $version, ?string $id): Response
    {
        $sent = [
            'goes' => $request->request->getString('goes'),
            'content' => $request->request->getString('content'),
            'list' => $request->request->getString('list'),
            'url' => trim($request->request->getString('url')),
            'title' => trim($request->request->getString('title')),
        ];
        $under = $request->request->getString('under');
        $under = '' === $under ? null : $under;
        $errors = [];

        [$kind, $target] = match ($sent['goes']) {
            MenuItem::CONTENT => [MenuItem::CONTENT, $sent['content']],
            MenuItem::LIST => [MenuItem::LIST, $sent['list']],
            default => [MenuItem::URL, $sent['url']],
        };

        $problem = match (true) {
            MenuItem::CONTENT === $kind && '' === $target => ['content', 'Choose the page or item it goes to.'],
            MenuItem::LIST === $kind && '' === $target => ['list', 'Choose the list it goes to.'],
            MenuItem::URL === $kind && '' === $target => ['url', 'Enter the link it goes to.'],
            MenuItem::URL === $kind && null !== ($link = MenuTree::linkProblem($target)) => ['url', $link],
            MenuItem::URL === $kind && '' === $sent['title'] => ['title', 'A link needs a name: it’s what the menu says.'],
            default => null,
        };

        if (null !== $problem) {
            $errors[] = ['field' => $problem[0], 'text' => $this->translator->trans($problem[1], [], 'quire-admin')];

            return $this->page($theme, ['id' => $id, 'under' => $under], $sent, $errors);
        }

        $title = '' === $sent['title'] ? null : $sent['title'];
        $entry = $id ?? $this->newId();

        try {
            $changed = null === $id
                ? MenuEdit::add($draft, new MenuItem($entry, $kind, $target, $title), $under, $theme->depth)
                : MenuEdit::change($draft, $id, $kind, $target, $title);
            $saved = $this->menus->saveDraft($theme->name, $changed, $version, $this->users->get()?->id);
        } catch (InvalidMenuException $e) {
            return $this->page($theme, ['id' => $id, 'under' => $under], $sent, [['field' => 'title', 'text' => $e->getMessage()]]);
        }

        $this->announce($request, $saved->current(), $entry);

        return $this->back($theme->name, $entry);
    }

    /**
     * One move, or several in a row given as "up,up" (a drag): saved as one change, so one undo takes it back,
     * and refused whole when one of them can't be made.
     */
    private function move(Request $request, ThemeMenu $theme, MenuTree $draft, int $version, string $id, string $directions): RedirectResponse
    {
        $moves = explode(',', $directions, self::MOVES + 1);

        if (\count($moves) > self::MOVES) {
            throw new NotFoundHttpException(\sprintf('An entry moves at most %d times at once.', self::MOVES));
        }

        $moved = $draft;

        foreach ($moves as $direction) {
            if (!\in_array($direction, MenuEdit::MOVES, true)) {
                throw new NotFoundHttpException(\sprintf('An entry doesn\'t move "%s".', $direction));
            }

            $moved = MenuEdit::move($moved, $id, $direction, $theme->depth);
        }

        $saved = $this->menus->saveDraft($theme->name, $moved, $version, $this->users->get()?->id);
        $this->announce($request, $saved->current(), $id);

        return $this->back($theme->name, $id);
    }

    private function remove(Request $request, ThemeMenu $theme, MenuTree $draft, int $version, string $id): RedirectResponse
    {
        $at = MenuEdit::locate($draft, $id) ?? throw new MenuEditRefusedException(MenuEditRefusedException::GONE, $id);
        $saved = $this->menus->saveDraft($theme->name, MenuEdit::remove($draft, $id), $version, $this->users->get()?->id);
        $this->flash($request, 'success', $this->translator->trans('{name} is removed. Not published yet.', ['name' => $this->rows->name($at['item'])], 'quire-admin'));

        // Where people go on: the entry that took its place, or the one before, or adding one to an empty menu
        $siblings = null === $at['parent'] ? $saved->current()->items : (MenuEdit::locate($saved->current(), $at['parent']->id)['item']->children ?? []);
        $next = $siblings[$at['position'] - 1] ?? $siblings[$at['position'] - 2] ?? $at['parent'];

        return $this->back($theme->name, $next->id ?? ([] === $saved->current()->items ? 'add' : null));
    }

    private function undoDraft(Request $request, ThemeMenu $theme): RedirectResponse
    {
        try {
            $undone = $this->menus->undo($theme->name, $this->users->get()?->id);
        } catch (StaleMenuException) {
            $this->flash($request, 'error', $this->translator->trans('Someone changed this menu after you, so your last change can’t be undone here.', [], 'quire-admin'));

            return $this->back($theme->name);
        }

        $this->flash($request, 'success', $undone instanceof StoredMenu
            ? $this->translator->trans('Your last change is undone. Not published yet.', [], 'quire-admin')
            : $this->translator->trans('Nothing to undo.', [], 'quire-admin'));

        return $this->back($theme->name);
    }

    /**
     * Publishes the draft the person saw: one changed since then is refused like any other change, and the
     * tree published is the one read at that version.
     *
     * @throws StaleMenuException when the menu changed since the page was opened
     */
    private function publish(Request $request, ThemeMenu $theme, ?StoredMenu $stored, int $version): Response
    {
        if ($version !== ($stored->version ?? 0)) {
            throw new StaleMenuException('The menu changed since the page was opened.');
        }

        $draft = $stored?->draft;

        if (!$draft instanceof MenuTree || ($stored->published?->equals($draft) ?? false)) {
            $this->flash($request, 'success', $this->translator->trans('Nothing to publish: visitors see this menu already.', [], 'quire-admin'));

            return $this->back($theme->name, 'heading');
        }

        // An empty menu shows no menu at all: asked first (422, which Turbo shows in place of a form's page)
        if ([] === $draft->items && !$request->request->getBoolean('empty')) {
            return new Response($this->twig->render('@quire_admin/site/navigation_empty.html.twig', ['theme_menu' => $theme, 'version' => $stored->version]), Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $this->actions->run('navigation.publish', ['menu' => $theme->name, 'tree' => $draft->toArray()]);
        } catch (ActionDeniedException $e) {
            throw new AccessDeniedHttpException($e->getMessage(), $e);
        } catch (InvalidMenuException|InvalidArgumentsException $e) {
            $this->flash($request, 'error', $e instanceof InvalidArgumentsException ? implode(' ', $e->errors) : $e->getMessage());

            return $this->back($theme->name);
        }

        $done = $this->translator->trans('{menu} is published: visitors see it now.', ['menu' => $theme->label], 'quire-admin');
        $entry = array_find(array_reverse($this->log->recordedNow()), static fn (AuditEntry $entry): bool => 'navigation.published' === $entry->action && $theme->name === $entry->subjectId);

        // No undo offered that would then be refused
        $this->flash($request, ...$entry instanceof AuditEntry && $this->undo->canUndo($entry)
            ? ['undo', ['text' => $done, 'entry' => $entry->id, 'then' => 'undo', 'route' => 'quire_admin_navigation_undo', 'token' => self::CSRF_TOKEN]]
            : ['success', $done]);

        return $this->back($theme->name, 'heading');
    }

    /**
     * Says where the entry is now, for the live region: "{name}: position 2 of 3, under About. Not published yet.".
     */
    private function announce(Request $request, MenuTree $tree, string $id): void
    {
        $at = MenuEdit::locate($tree, $id);

        if (null === $at) {
            return;
        }

        $this->flash($request, 'success', $this->translator->trans('{name}: position {position} of {of}, {parent, select, top {top level} other {under {parent}}}. Not published yet.', [
            'name' => $this->rows->name($at['item']),
            'position' => $at['position'],
            'of' => $at['of'],
            'parent' => null === $at['parent'] ? 'top' : $this->rows->name($at['parent']),
        ], 'quire-admin'));
    }

    /**
     * Each row's moves it can't make, said as a refused form says them, for the keys to say without asking.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return list<array<string, mixed>>
     */
    private function refusals(array $rows, MenuTree $tree, ThemeMenu $theme): array
    {
        foreach ($rows as $i => $row) {
            $refused = [];
            \assert(\is_string($row['id']) && \is_string($row['name']) && \is_array($row['moves']) && \is_array($row['children']));

            foreach (MenuEdit::MOVES as $direction) {
                if (true !== ($row['moves'][$direction] ?? false)) {
                    try {
                        MenuEdit::move($tree, $row['id'], $direction, $theme->depth);
                    } catch (MenuEditRefusedException $e) {
                        $refused[$direction] = $this->refusal($e, $tree, $theme, $row['name']);
                    }
                }
            }

            /** @var list<array<string, mixed>> $children */
            $children = $row['children'];
            $rows[$i]['refused'] = $refused;
            $rows[$i]['children'] = $this->refusals($children, $tree, $theme);
        }

        return $rows;
    }

    private function refusal(MenuEditRefusedException $e, MenuTree $draft, ThemeMenu $theme, ?string $name = null): string
    {
        if (null === $name) {
            $at = MenuEdit::locate($draft, $e->id);
            $name = null === $at ? '' : $this->rows->name($at['item']);
        }

        return match ($e->reason) {
            MenuEditRefusedException::FIRST => $this->translator->trans('{name} can’t move up: it’s the first.', ['name' => $name], 'quire-admin'),
            MenuEditRefusedException::LAST => $this->translator->trans('{name} can’t move down: it’s the last.', ['name' => $name], 'quire-admin'),
            MenuEditRefusedException::FIRST_UNDER => $this->translator->trans('{name} can’t go under the entry above: there’s none.', ['name' => $name], 'quire-admin'),
            MenuEditRefusedException::TOP => $this->translator->trans('{name} can’t move out a level: it’s at the top level.', ['name' => $name], 'quire-admin'),
            MenuEditRefusedException::TOO_DEEP => $this->translator->trans('{name} can’t go deeper: the theme draws {menu} {depth, plural, one {# level} other {# levels}} deep.', ['name' => $name, 'menu' => $theme->label, 'depth' => $theme->depth], 'quire-admin'),
            default => $this->translator->trans('That entry isn’t in the menu any more: someone may have removed it.', [], 'quire-admin'),
        };
    }

    /**
     * What visitors see now, as entries to edit: the published menu, or for one never published the
     * theme's default (the top-level pages), each going to its item.
     */
    private function publishedOf(ThemeMenu $theme, ?StoredMenu $stored): MenuTree
    {
        return $stored->published ?? new MenuTree($this->entries($this->navigation->items($theme->name)));
    }

    private function draftOf(ThemeMenu $theme, ?StoredMenu $stored): MenuTree
    {
        return $stored->draft ?? $this->publishedOf($theme, $stored);
    }

    /**
     * @param list<NavigationItem> $items
     *
     * @return list<MenuItem>
     */
    private function entries(array $items): array
    {
        $entries = [];

        foreach ($items as $item) {
            $children = $this->entries($item->children);

            if ($item->content instanceof Content) {
                // Its item's ID, so the same entry has the same ID on every page until it's stored
                $entries[] = new MenuItem($item->content->id, MenuItem::CONTENT, $item->content->id, seenTitle: $item->content->title, children: $children);
            } elseif (null === MenuTree::linkProblem($item->url)) {
                $entries[] = new MenuItem(substr(hash('sha256', $item->url), 0, 32), MenuItem::URL, $item->url, $item->title, children: $children);
            }
        }

        return $entries;
    }

    /**
     * @return array<string, ContentTypeDefinition> The content types whose items have pages, by ID
     */
    private function pageTypes(): array
    {
        return array_filter($this->types->all(), static fn (ContentTypeDefinition $type): bool => $type->pages);
    }

    /**
     * The items "Goes to" offers without a script: the one the entry goes to, then the latest changed. The title
     * is what an entry without a name of its own shows.
     *
     * @return list<array{id: string, label: string, title: string}>
     */
    private function contentChoices(?string $current): array
    {
        $choices = [];
        $types = array_keys($this->pageTypes());
        $choice = fn (Content $item): array => [
            'id' => $item->id,
            'label' => \sprintf('%s (%s%s)', $item->title, $this->types->has($item->type) ? $this->labels->type($this->types->get($item->type)) : $item->type, $item->isPublic($this->clock->now()) ? '' : ', '.$this->translator->trans('not published', [], 'quire-admin')),
            'title' => $item->title,
        ];

        if (null !== $current && ($item = $this->content->find($current)) instanceof Content) {
            $choices[$item->id] = $choice($item);
        }

        if ([] !== $types) {
            foreach ($this->content->query(...$types)->orderBy('updated_at', 'desc')->limit(self::CHOICES)->get() as $item) {
                $choices[$item->id] ??= $choice($item);
            }
        }

        return array_values($choices);
    }

    /**
     * @return list<array{id: string, label: string}> The content types that have a list at an address
     */
    private function listChoices(): array
    {
        $lists = [];

        foreach ($this->types->all() as $type) {
            if (null !== $this->permalinks->listingPath($type->id)) {
                $lists[] = ['id' => $type->id, 'label' => $this->labels->type($type, plural: true)];
            }
        }

        return $lists;
    }

    /**
     * Where a new entry can go: the entries that can have more under them, indented by level.
     *
     * @return list<array{id: string, label: string}>
     */
    private function parents(MenuTree $tree, int $depth, ?string $editing): array
    {
        if (null !== $editing) {
            return [];
        }

        $parents = [];
        $named = $this->rows->items($tree);
        $walk = function (array $items, int $level) use (&$walk, &$parents, $depth, $named): void {
            foreach ($items as $item) {
                \assert($item instanceof MenuItem);

                if ($level < $depth) {
                    $parents[] = ['id' => $item->id, 'label' => str_repeat('— ', $level - 1).$this->rows->name($item, $named)];
                    $walk($item->children, $level + 1);
                }
            }
        };
        $walk($tree->items, 1);

        return $parents;
    }

    private function declared(string $name): ThemeMenu
    {
        return $this->themes->menus()[$name] ?? throw new NotFoundHttpException(\sprintf('The theme in use has no menu called "%s".', $name));
    }

    /**
     * Back to the menu, with the entry (or "heading", or "add") to put focus on.
     */
    private function back(?string $menu, ?string $focus = null): RedirectResponse
    {
        $url = null === $menu ? $this->urls->generate('quire_admin_navigation') : $this->urls->generate('quire_admin_navigation_menu', ['menu' => $menu, ...null === $focus ? [] : ['focus' => $focus]]);

        return new RedirectResponse($url.(null === $focus ? '' : '#'.('heading' === $focus || 'add' === $focus ? 'menu-'.$focus : 'entry-'.$focus)), Response::HTTP_SEE_OTHER);
    }

    private function flash(Request $request, string $type, mixed $message): void
    {
        $session = $request->getSession();
        \assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add($type, $message);
    }

    private function newId(): string
    {
        return bin2hex(random_bytes(16));
    }

    private function assertToken(Request $request): void
    {
        if (!$this->csrf->isTokenValid(new CsrfToken(self::CSRF_TOKEN, $request->request->getString('_token')))) {
            throw new AccessDeniedHttpException('The form expired. Reload the page and try again.');
        }
    }

    private function assertAllowed(): void
    {
        if (!$this->security->isGranted(self::ABILITY)) {
            throw MissingAbilityException::of(self::ABILITY, $this->translator->trans('Changing the site’s menus takes the right to do so.', [], 'quire-admin'));
        }
    }
}
