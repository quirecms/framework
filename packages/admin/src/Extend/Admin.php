<?php

declare(strict_types=1);

namespace Quire\Admin\Extend;

use Quire\Admin\Content\ContentActionInterface;
use Quire\Admin\Content\ContentColumnInterface;
use Quire\Admin\Content\ContentFilterInterface;
use Quire\Admin\Content\Form\CoreWidgets;
use Quire\Admin\Content\Form\FieldWidgetInterface;
use Quire\Admin\Content\NextStepInterface;
use Quire\Admin\Controller\SettingsController;
use Quire\Admin\Dashboard\InboxProviderInterface;
use Quire\Admin\Dashboard\WidgetInterface;
use Quire\Admin\Site\SiteStatementsInterface;
use Quire\Extend\ExtenderContext;
use Quire\Extend\ExtenderInterface;

/**
 * Adds to the admin interface: entries in its menu, what needs the user and cards on its home page,
 * columns, filters and actions to its content lists, and widgets for fields to its editor.
 *
 *     new Extend\Routes(group: 'admin')
 *         ->get('/reviews', 'acme_reviews_admin', ReviewsAdminController::class),
 *
 *     new Admin()
 *         ->menu('acme-reviews', 'Reviews', 'acme_reviews_admin', ability: 'acme-reviews.moderate')
 *         ->inbox(ReviewsToModerate::class, ability: 'acme-reviews.moderate')
 *         ->widget(PendingReviewsWidget::class)
 *         ->contentColumn('acme-reviews.rating', RatingColumn::class, types: ['product'])
 *         ->contentFilter('acme-reviews.rated', RatedFilter::class, types: ['product'])
 *         ->contentAction('acme-reviews.feature', FeatureAction::class),
 *
 * Admin pages are routes in the group "admin" (see {@see \Quire\Extend\Routes}). Labels are translated
 * in the extension's translation domain, its ID. When the admin extension isn't enabled, this does nothing,
 * so an extension can use it without requiring the admin; wrap it in {@see \Quire\Extend\Conditional} if
 * the admin may not be installed at all.
 *
 * @api
 */
final class Admin implements ExtenderInterface
{
    /** The admin extension */
    public const string EXTENSION = 'quire-admin';

    /** @internal Parameter: list<{id, label, route, parameters, ability, section, order, group, owner}> */
    public const string MENU_PARAMETER = 'quire_admin.menu';

    /** @internal Parameter: list<{class, ability, order, owner}> */
    public const string WIDGETS_PARAMETER = 'quire_admin.widgets';

    /** @internal Parameter: list<{class, ability, order, owner}> */
    public const string INBOX_PARAMETER = 'quire_admin.inbox';

    /** @internal Parameter: array<owner, menu entry ID> of the pages that show an extension's settings */
    public const string SETTINGS_PARAMETER = 'quire_admin.settings_pages';

    /** @internal The page of settings the admin makes for an extension without a screen of its own */
    public const string SETTINGS_ROUTE = 'quire_admin_extension_settings';

    /** @internal Parameter: list<{class, ability, owner}> */
    public const string STATEMENTS_PARAMETER = 'quire_admin.statements';

    /** @internal Tag of what says how the site is */
    public const string STATEMENTS_TAG = 'quire_admin.statements';

    /** @internal Tag of inbox providers */
    public const string INBOX_TAG = 'quire_admin.inbox';

    /** @internal Tag of dashboard widgets */
    public const string WIDGET_TAG = 'quire_admin.widget';

    /** @internal Parameter: list<{id, kind, class, types, order, owner}> of content list columns, filters and actions */
    public const string CONTENT_LIST_PARAMETER = 'quire_admin.content_list';

    /** @internal Tag of content list columns, filters and actions */
    public const string CONTENT_LIST_TAG = 'quire_admin.content_list';

    /** @internal What content lists can be extended with, and the interface each must implement */
    public const array CONTENT_LIST_KINDS = [
        'column' => ContentColumnInterface::class,
        'filter' => ContentFilterInterface::class,
        'action' => ContentActionInterface::class,
        'next-step' => NextStepInterface::class,
    ];

    /** @internal Parameter: array<name, {class, owner}> of the widgets extensions add to the editor */
    public const string FIELD_WIDGETS_PARAMETER = 'quire_admin.field_widgets';

    /** @internal Tag of field widgets */
    public const string FIELD_WIDGET_TAG = 'quire_admin.field_widget';

    private const string ID_PATTERN = '/^[a-z0-9]+(?:[-.][a-z0-9]+)*$/';

    /** Where menu entries go, in this order */
    public const array SECTIONS = ['general', 'content', 'media', 'users', 'activity', 'site', 'extensions'];

    /** Where entries of the section "site" go, below the site's own: what a feature is set up with, and what whoever runs the site needs */
    public const array SITE_GROUPS = ['features', 'operator'];

    /** @var list<array{id: string, label: string, route: string, parameters: array<string, string>, ability: ?string, section: string, order: int, group: ?string, synonyms: list<string>}> */
    private array $menu = [];

    /** @var list<array{class: string, ability: ?string, order: int}> */
    private array $widgets = [];

    /** @var list<array{id: string, kind: string, class: string, types: ?list<string>, order: int}> */
    private array $contentList = [];

    /** @var list<array{class: string, ability: ?string}> */
    private array $inbox = [];

    /** @var list<array{class: class-string<SiteStatementsInterface>, ability: ?string, overview: bool}> */
    private array $statements = [];

    /** The route of the page that shows the extension's settings */
    private ?string $settingsOn = null;

    /** @var array{label: string, order: int, synonyms: list<string>}|null */
    private ?array $settingsPage = null;

    /** @var array<string, string> Classes by widget name */
    private array $fieldWidgets = [];

    /**
     * @param string                           $id         Unique in the menu; start it with your extension's ID
     * @param string                           $label      E.g. "Reviews", translated in your extension's domain
     * @param string                           $route      The page's route, in the group "admin"
     * @param array<string, string>            $parameters The route's parameters
     * @param string|null                      $ability    Shown only to users with it (everyone in the admin has "quire.admin.access")
     * @param value-of<self::SECTIONS>         $section    The menu section, a part of the rail: "general" (Home), "content", "media", "users" (People), "activity", "site" or "extensions" (More)
     * @param int                              $order      Position in the section, or in its group, lowest first
     * @param value-of<self::SITE_GROUPS>|null $group      In the section "site" only: "features" (an extension's own place, and the default) or "operator" ("For whoever runs the site")
     * @param list<string>                     $synonyms   Other words people may search for the page by, translated like the label, e.g. ["ratings", "stars"]
     */
    public function menu(string $id, string $label, string $route, array $parameters = [], ?string $ability = null, string $section = 'extensions', int $order = 100, ?string $group = null, array $synonyms = []): self
    {
        $this->menu[] = ['id' => $id, 'label' => $label, 'route' => $route, 'parameters' => $parameters, 'ability' => $ability, 'section' => $section, 'order' => $order, 'group' => $group, 'synonyms' => $synonyms];

        return $this;
    }

    /**
     * Your extension's settings are on this page of yours, not among the site's: its template shows them with
     * quire_admin_settings_card('acme-reviews'), usually below what the page is about. Who may not change settings
     * sees the page without the card.
     *
     * Without this or settingsPage(), they're in General, under "Other extensions".
     *
     * @param string $route The route of a menu entry you declare with menu(), in the section "site"
     */
    public function settingsOn(string $route): self
    {
        $this->settingsOn = $route;

        return $this;
    }

    /**
     * A page of the site's, under "Features", with your extension's settings: for one that has settings and no
     * page of its own to show them on. The admin makes it.
     *
     * @param string       $label    E.g. "Search engines and sharing", translated in your extension's domain
     * @param int          $order    Position in the group, lowest first
     * @param list<string> $synonyms Other words people may search for the page by, as menu() takes them
     */
    public function settingsPage(string $label, int $order = 100, array $synonyms = []): self
    {
        $this->settingsPage = ['label' => $label, 'order' => $order, 'synonyms' => $synonyms];

        return $this;
    }

    /**
     * A card on the home page, beside what needs the user and what happened lately.
     *
     * @param class-string<WidgetInterface> $class   A service rendering the card
     * @param string|null                   $ability Shown only to users with it
     * @param int                           $order   Position among the cards, lowest first
     */
    public function widget(string $class, ?string $ability = null, int $order = 100): self
    {
        $this->widgets[] = ['class' => $class, 'ability' => $ability, 'order' => $order];

        return $this;
    }

    /**
     * Adds to what needs the user, on the home page ("Needs you") and as the count beside Home in the menu.
     *
     * @param class-string<InboxProviderInterface> $class   A service
     * @param string|null                          $ability Asked only for users with it
     */
    public function inbox(string $class, ?string $ability = null): self
    {
        $this->inbox[] = ['class' => $class, 'ability' => $ability];

        return $this;
    }

    /**
     * Adds lines to "Your site right now", on the Site section's first page: what's the case, and the one thing to
     * do about it.
     *
     * @internal Until something outside Quire's own packages needs it
     *
     * @param class-string<SiteStatementsInterface> $class    A service
     * @param string|null                           $ability  Who sees them, besides changing settings
     * @param bool                                  $overview False: only on the extension's own page, under "Right now"; the Site section's first page doesn't ask it, so it may take longer to work out
     */
    public function statements(string $class, ?string $ability = null, bool $overview = true): self
    {
        $this->statements[] = ['class' => $class, 'ability' => $ability, 'overview' => $overview];

        return $this;
    }

    /**
     * A column of the content lists, after the built-in ones.
     *
     * @param string                               $id    Unique among columns; start it with your extension's ID
     * @param class-string<ContentColumnInterface> $class A service
     * @param list<string>|null                    $types The content types whose lists get it; null for all
     * @param int                                  $order Position among the added columns, lowest first
     */
    public function contentColumn(string $id, string $class, ?array $types = null, int $order = 100): self
    {
        $this->contentList[] = ['id' => $id, 'kind' => 'column', 'class' => $class, 'types' => $types, 'order' => $order];

        return $this;
    }

    /**
     * A filter of the content lists, next to the search box.
     *
     * @param string                               $id    Unique among filters; it's the filter's name in the list's URL
     * @param class-string<ContentFilterInterface> $class A service
     * @param list<string>|null                    $types The content types whose lists get it; null for all
     */
    public function contentFilter(string $id, string $class, ?array $types = null, int $order = 100): self
    {
        $this->contentList[] = ['id' => $id, 'kind' => 'filter', 'class' => $class, 'types' => $types, 'order' => $order];

        return $this;
    }

    /**
     * An action of the content lists, for single items and for the selected ones.
     *
     * @param string                               $id    Unique among actions; start it with your extension's ID
     * @param class-string<ContentActionInterface> $class A service
     * @param list<string>|null                    $types The content types whose lists get it; null for all
     */
    public function contentAction(string $id, string $class, ?array $types = null, int $order = 100): self
    {
        $this->contentList[] = ['id' => $id, 'kind' => 'action', 'class' => $class, 'types' => $types, 'order' => $order];

        return $this;
    }

    /**
     * A next step of the content lists' items, e.g. for a transition your extension adds.
     *
     * @param string                          $id    Unique among next steps; start it with your extension's ID
     * @param class-string<NextStepInterface> $class A service
     * @param list<string>|null               $types The content types whose lists get it; null for all
     */
    public function contentNextStep(string $id, string $class, ?array $types = null, int $order = 100): self
    {
        $this->contentList[] = ['id' => $id, 'kind' => 'next-step', 'class' => $class, 'types' => $types, 'order' => $order];

        return $this;
    }

    /**
     * How the editor shows fields whose widget has this name, e.g. those of a field type that an
     * extension adds (see {@see \Quire\Content\Field\FieldTypeInterface::widget()}).
     *
     * @param string                             $name  E.g. "color"; core's widgets (text, number, …) can't be replaced
     * @param class-string<FieldWidgetInterface> $class A service
     */
    public function fieldWidget(string $name, string $class): self
    {
        $this->fieldWidgets[$name] = $class;

        return $this;
    }

    public function extend(ExtenderContext $context): void
    {
        if (!$context->isEnabled(self::EXTENSION)) {
            return;
        }

        $this->declareSettings($context);

        /** @var list<array{id: string, owner: string}> $declared */
        $declared = $context->container()->getParameterBag()->all()[self::MENU_PARAMETER] ?? [];
        $taken = array_column($declared, 'owner', 'id');

        foreach ($this->menu as $entry) {
            $where = \sprintf('Admin::menu("%s")', $entry['id']);

            if (!\in_array($entry['section'], self::SECTIONS, true)) {
                throw $context->error($where, \sprintf('Unknown section "%s". Use one of: %s.', $entry['section'], implode(', ', self::SECTIONS)));
            }

            if (null !== $entry['group'] && 'site' !== $entry['section']) {
                throw $context->error($where, \sprintf('Only the section "site" has groups, and the entry is in "%s".', $entry['section']));
            }

            if (null !== $entry['group'] && !\in_array($entry['group'], self::SITE_GROUPS, true)) {
                throw $context->error($where, \sprintf('Unknown group "%s". Use one of: %s.', $entry['group'], implode(', ', self::SITE_GROUPS)));
            }

            if (!array_all($entry['synonyms'], static fn (string $synonym): bool => '' !== trim($synonym))) {
                throw $context->error($where, 'Synonyms are words or phrases, none of them empty, e.g. ["ratings", "stars"].');
            }

            if ('site' === $entry['section'] && self::EXTENSION !== $context->id) {
                // The places above the groups are the admin's own.
                $entry['group'] ??= 'features';
            }

            if (isset($taken[$entry['id']])) {
                throw $context->error($where, \sprintf('The menu entry is already added by "%s".', $taken[$entry['id']]));
            }

            $taken[$entry['id']] = $context->id;
            $context->appendToParameter(self::MENU_PARAMETER, [...$entry, 'owner' => $context->id]);
        }

        foreach ($this->widgets as $widget) {
            $where = \sprintf('Admin::widget("%s")', $widget['class']);

            if (!class_exists($widget['class']) || !is_a($widget['class'], WidgetInterface::class, true)) {
                throw $context->error($where, \sprintf('Widgets are classes implementing %s.', WidgetInterface::class));
            }

            $context->service($widget['class'])->addTag(self::WIDGET_TAG);
            $context->appendToParameter(self::WIDGETS_PARAMETER, [...$widget, 'owner' => $context->id]);
        }

        $parameters = $context->container()->getParameterBag();

        // There for the home page and the site's, even when nothing adds to them.
        foreach ([self::WIDGETS_PARAMETER, self::INBOX_PARAMETER, self::STATEMENTS_PARAMETER] as $parameter) {
            $value = $parameters->all()[$parameter] ?? [];
            $context->container()->setParameter($parameter, \is_array($value) ? $value : []);
        }

        foreach ($this->inbox as $provider) {
            $where = \sprintf('Admin::inbox("%s")', $provider['class']);

            if (!class_exists($provider['class']) || !is_a($provider['class'], InboxProviderInterface::class, true)) {
                throw $context->error($where, \sprintf('Inbox providers are classes implementing %s.', InboxProviderInterface::class));
            }

            $context->service($provider['class'])->addTag(self::INBOX_TAG);
            $context->appendToParameter(self::INBOX_PARAMETER, [...$provider, 'owner' => $context->id]);
        }

        foreach ($this->statements as $provider) {
            if (!class_exists($provider['class']) || !is_a($provider['class'], SiteStatementsInterface::class, true)) {
                throw $context->error(\sprintf('Admin::statements("%s")', $provider['class']), \sprintf('What says how the site is are classes implementing %s.', SiteStatementsInterface::class));
            }

            $context->service($provider['class'])->addTag(self::STATEMENTS_TAG);
            $context->appendToParameter(self::STATEMENTS_PARAMETER, [...$provider, 'owner' => $context->id]);
        }

        /** @var list<array{id: string, kind: string, owner: string}> $added */
        $added = $context->container()->getParameterBag()->all()[self::CONTENT_LIST_PARAMETER] ?? [];
        // The admin's own extend.php runs this too, so the lists find the parameter even when nothing is added.
        $context->container()->setParameter(self::CONTENT_LIST_PARAMETER, $added);
        $owners = [];

        foreach ($added as $entry) {
            $owners[$entry['kind']][$entry['id']] = $entry['owner'];
        }

        foreach ($this->contentList as $entry) {
            $where = \sprintf('Admin::content%s("%s")', str_replace('-', '', ucwords($entry['kind'], '-')), $entry['id']);
            $interface = self::CONTENT_LIST_KINDS[$entry['kind']];

            if (1 !== preg_match(self::ID_PATTERN, $entry['id'])) {
                throw $context->error($where, 'IDs are lowercase letters and digits, with single hyphens or dots between them, e.g. "acme-reviews.rating".');
            }

            if (isset($owners[$entry['kind']][$entry['id']])) {
                throw $context->error($where, \sprintf('A %s with this ID is already added by "%s".', $entry['kind'], $owners[$entry['kind']][$entry['id']]));
            }

            if (!class_exists($entry['class']) || !is_a($entry['class'], $interface, true)) {
                throw $context->error($where, \sprintf('Content list %ss are classes implementing %s.', $entry['kind'], $interface));
            }

            if ([] === $entry['types']) {
                throw $context->error($where, 'Give the content types as a list of IDs, e.g. ["post"], or null for all types.');
            }

            $owners[$entry['kind']][$entry['id']] = $context->id;
            $context->service($entry['class'])->addTag(self::CONTENT_LIST_TAG);
            $context->appendToParameter(self::CONTENT_LIST_PARAMETER, [...$entry, 'owner' => $context->id]);
        }

        /** @var array<string, array{class: string, owner: string}> $widgets */
        $widgets = $context->container()->getParameterBag()->all()[self::FIELD_WIDGETS_PARAMETER] ?? [];

        foreach ($this->fieldWidgets as $name => $class) {
            $where = \sprintf('Admin::fieldWidget("%s")', $name);

            if (1 !== preg_match(self::ID_PATTERN, $name)) {
                throw $context->error($where, 'Widget names are lowercase letters and digits, with single hyphens or dots between them, e.g. "acme-maps.location".');
            }

            if (\in_array($name, CoreWidgets::NAMES, true)) {
                throw $context->error($where, 'This is one of the admin\'s own widgets. Give yours its own name, and name it in the field type\'s widget().');
            }

            if (isset($widgets[$name])) {
                throw $context->error($where, \sprintf('The widget is already added by "%s".', $widgets[$name]['owner']));
            }

            if (!class_exists($class) || !is_a($class, FieldWidgetInterface::class, true)) {
                throw $context->error($where, \sprintf('Field widgets are classes implementing %s.', FieldWidgetInterface::class));
            }

            $context->service($class)->addTag(self::FIELD_WIDGET_TAG);
            $widgets[$name] = ['class' => $class, 'owner' => $context->id];
        }

        $context->container()->setParameter(self::FIELD_WIDGETS_PARAMETER, $widgets);
    }

    /**
     * Notes which page shows the extension's settings, with a menu entry for the page the admin makes.
     */
    private function declareSettings(ExtenderContext $context): void
    {
        $pages = $context->container()->getParameterBag()->all()[self::SETTINGS_PARAMETER] ?? [];
        // There for the settings, even when no extension says where its own are.
        $pages = \is_array($pages) ? $pages : [];
        $context->container()->setParameter(self::SETTINGS_PARAMETER, $pages);

        if (null === $this->settingsOn && null === $this->settingsPage) {
            return;
        }

        $where = null === $this->settingsOn ? \sprintf('Admin::settingsPage("%s")', $this->settingsPage['label']) : \sprintf('Admin::settingsOn("%s")', $this->settingsOn);

        if (isset($pages[$context->id]) || (null !== $this->settingsOn && null !== $this->settingsPage)) {
            throw $context->error($where, 'An extension\'s settings are on one page: use settingsOn() or settingsPage(), once.');
        }

        if (null !== $this->settingsPage) {
            $id = $context->id.'.settings';
            $this->menu($id, $this->settingsPage['label'], self::SETTINGS_ROUTE, ['extension' => $context->id], SettingsController::ABILITY, 'site', $this->settingsPage['order'], 'features', $this->settingsPage['synonyms']);
        } else {
            $entry = array_find($this->menu, fn (array $entry): bool => $this->settingsOn === $entry['route'] && 'site' === $entry['section']);
            $id = $entry['id'] ?? throw $context->error($where, 'Declare the page in the same Admin(), with menu() in the section "site".');
        }

        $context->container()->setParameter(self::SETTINGS_PARAMETER, [...$pages, $context->id => $id]);
    }
}
