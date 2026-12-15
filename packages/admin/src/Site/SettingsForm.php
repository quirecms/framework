<?php

declare(strict_types=1);

namespace Quire\Admin\Site;

use Quire\Admin\Content\Form\CoreWidgets;
use Quire\Admin\Content\Form\FieldControl;
use Quire\Admin\Content\Form\InvalidInputException;
use Quire\Admin\Controller\SettingsController;
use Quire\Admin\Navigation\MenuItem;
use Quire\Content\Check\ContentChecker;
use Quire\Content\Content;
use Quire\Content\ContentRepository;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Field\FieldType;
use Quire\Content\Permalink\Permalinks;
use Quire\Content\Type\ContentTypeRegistry;
use Quire\Extension\InstalledExtensions;
use Quire\Mail\MailSettings;
use Quire\Permission\Permissions;
use Quire\Permission\StrictGrants;
use Quire\SecurityTxt\SecurityTxt;
use Quire\Settings\Exception\InvalidSettingValueException;
use Quire\Settings\SettingAccess;
use Quire\Settings\SettingDefinition;
use Quire\Settings\SettingFormat;
use Quire\Settings\Settings;
use Quire\Settings\SettingsSchema;
use Quire\Settings\SettingType;
use Quire\Theme\Themes;
use Quire\Translation\Labels;
use Quire\User\AccountSettings;
use Quire\User\Mail\MailSetup;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Markup;

/**
 * The settings of the site as forms, a group at a time: each setting with the widget its type takes
 * (the editor's), its label and help from its declaration.
 *
 * Settings with their own pages (the theme, permissions) aren't here. Settings an environment variable
 * sets are shown, not changed; sensitive ones, e.g. API keys, are never shown, only replaced.
 *
 * @internal
 *
 * @phpstan-type Entry array{definition: SettingDefinition, label: string, help: ?string, warning: ?string, html: Markup, source: string, environment: ?string, sensitive: bool, error: ?string, fieldset: bool}
 * @phpstan-type Sentence array{entry: Entry, group: string, control: string, anchor: string, before: string, close: string, after: string, shown: string, changed: bool, default: string}
 * @phpstan-type Part array{id: string, label: string, folded: bool, summary: ?string, sections: list<array{label: ?string, sentences: list<Sentence>}>}
 */
final readonly class SettingsForm
{
    /** Core's settings in the order they read best; others follow, by key */
    private const array READING_ORDER = [
        'site.title', 'site.description', 'site.locale', 'site.timezone', 'site.homepage', 'site.homepage_listing', 'site.homepage_page', 'site.homepage_route', 'site.share_image',
        'site.security_contacts', 'site.security_policy', 'site.security_reviewed_at',
        'quire.content.changes_need_approval', 'quire.content.check_levels', 'quire.content.revisions_keep', 'quire.content.per_page',
        'quire.auth.password_login', 'quire.auth.registration', 'quire.auth.email_verification', 'quire.auth.password_reset', 'quire.mail.from', 'quire.audit.retention_days', 'quire.jobs.failed_retention_days',
    ];

    /** Core's settings about the site itself, in smaller groups than they're declared in: General starts with them */
    private const array ABOUT = [
        'site.title' => 'name', 'site.description' => 'name', 'site.locale' => 'name', 'site.share_image' => 'name',
        'site.timezone' => 'time', 'site.homepage' => 'time', 'site.homepage_listing' => 'time', 'site.homepage_page' => 'time', 'site.homepage_route' => 'time',
        MailSettings::FROM => 'contact',
        SecurityTxt::CONTACTS => 'security', SecurityTxt::POLICY => 'security', SecurityTxt::REVIEWED_AT => 'security',
    ];

    /** The groups of what content and accounts do, in this order */
    private const array MORE = [SettingHomes::GROUP.'content', SettingHomes::GROUP.'permalinks', SettingHomes::GROUP.'users', SettingHomes::GROUP.'storage'];

    /** Settings with pages of their own */
    private const array ELSEWHERE = [Themes::SETTING, Permissions::SETTING, Permissions::ROLES_SETTING, StrictGrants::CONTACT];

    public function __construct(
        private SettingsSchema $schema,
        private Settings $settings,
        private CoreWidgets $widgets,
        private MailSetup $mail,
        private ContentChecker $checker,
        private TranslatorInterface $translator,
        private InstalledExtensions $installed,
        private SettingAccess $access,
        private Security $security,
        private Themes $themes,
        private Labels $labels,
        private SettingHomes $homes,
        private ContentRepository $content,
        private ContentTypeRegistry $types,
        private Permalinks $permalinks,
    ) {
    }

    /**
     * Whether the setting is one of the group's, as its page shows it: for a "back to the default" of it.
     */
    public function inGroup(string $group, string $key): bool
    {
        return isset($this->definitions()[$key]) && $group === $this->group($this->definitions()[$key]);
    }

    /**
     * Why the signed-in person may not change the setting to the value, or null (see {@see SettingAccess}).
     */
    public function refusal(string $key, mixed $value): ?string
    {
        $actor = $this->security->getUser();

        return $actor instanceof \Symfony\Component\Security\Core\User\UserInterface ? $this->access->refusal($actor, $key, $value) : 'Only someone signed in changes settings.';
    }

    /** Core's groups, in this order; extensions' come after, by label */
    private const array ORDER = ['site', 'content', 'permalinks', 'users', 'appearance', 'storage'];

    /**
     * The groups of settings: the group a setting declares, or the extension that declares it.
     *
     * @param bool $general Only those with settings in General, not on a page of their own
     *
     * @return array<string, string> Labels, by group
     */
    public function groups(bool $general = false): array
    {
        $groups = [];

        foreach ($this->definitions() as $definition) {
            if ($general && $this->homes->page($definition->owner) instanceof MenuItem) {
                continue;
            }

            $group = $this->group($definition);
            $groups[$group] ??= $this->groupLabel($group);
        }

        uksort($groups, static function (string $a, string $b) use ($groups): int {
            $position = static fn (string $group): int => false === ($index = array_search($group, self::ORDER, true)) ? \count(self::ORDER) : $index;

            return [$position($a), $groups[$a]] <=> [$position($b), $groups[$b]];
        });

        return $groups;
    }

    /**
     * @param array<string, string> $errors By key
     * @param array<string, mixed>  $values What was entered, by key, to show again
     *
     * @return list<Entry>
     */
    public function entries(string $group, array $errors = [], array $values = []): array
    {
        $entries = [];

        foreach ($this->definitions() as $definition) {
            if ($group !== $this->group($definition)) {
                continue;
            }

            $entries[] = $this->entry($definition, $errors, $values);
        }

        return $entries;
    }

    /**
     * @param array<string, string> $errors By key
     * @param array<string, mixed>  $values What was entered, by key, to show again
     *
     * @return Entry
     */
    private function entry(SettingDefinition $definition, array $errors = [], array $values = []): array
    {
        $key = $definition->key;
        $source = $this->settings->source($key);
        $value = \array_key_exists($key, $values) ? $values[$key] : $this->settings->get($key);
        $warning = $this->warning($key, $value);
        $describedBy = array_filter([null !== $definition->help ? $this->id($key).'-help' : null, null !== $warning ? $this->id($key).'-warning' : null, isset($errors[$key]) ? $this->id($key).'-error' : null]);
        $control = new FieldControl(
            name: 'settings['.$key.']',
            id: $this->id($key),
            invalid: isset($errors[$key]),
            describedBy: [] === $describedBy ? null : implode(' ', $describedBy),
        );

        return [
            'definition' => $definition,
            'label' => $this->labels->setting($definition),
            'help' => $this->labels->settingHelp($definition),
            'warning' => $warning,
            'html' => match (true) {
                ContentChecker::LEVELS_SETTING === $key => $this->checkLevels($value, $control),
                $definition->sensitive => new Markup(\sprintf('<input type="password" %s value="" autocomplete="new-password">', $control->attributes()), 'UTF-8'),
                default => $this->widgets->render($this->widget($definition), $this->field($definition), $value, $control),
            },
            'source' => $source,
            'environment' => 'environment' === $source ? $definition->environmentVariable() : null,
            'sensitive' => $definition->sensitive,
            'error' => $errors[$key] ?? null,
            // Several controls: a fieldset with a legend instead of a label.
            'fieldset' => ContentChecker::LEVELS_SETTING === $key,
        ];
    }

    /**
     * What the site does other than the setting says, e.g. an edition as the homepage with a theme that
     * draws none, which serves the list instead (as "quire:permalink:list" warns).
     */
    private function warning(string $key, mixed $value): ?string
    {
        return match (true) {
            'site.homepage' === $key && 'edition' === $value && !$this->themes->supports('edition') => $this->translator->trans('The homepage is set to be an edition, but the theme in use draws none, so the homepage is the list.', [], 'quire-admin'),
            AccountSettings::EMAIL_VERIFICATION === $key && !$this->mail->configured() => $this->translator->trans('Email isn\'t set up on this site, so people can\'t confirm their address yet.', [], 'quire-admin'),
            default => null,
        };
    }

    /**
     * General: the settings as a document. First small groups of sentences about the site, then, folded, what's set once
     * and the settings of the theme and of extensions without a page for them (see {@see SettingHomes}). What content and
     * accounts do is apart, "more".
     *
     * @return array{general: list<Part>, more: list<Part>}
     */
    public function document(): array
    {
        $parts = [];

        foreach ($this->inReadingOrder() as $definition) {
            if (!$this->homes->page($definition->owner) instanceof MenuItem) {
                $parts[self::ABOUT[$definition->key] ?? $this->homes->part($definition)][] = $definition;
            }
        }

        $document = ['general' => [], 'more' => []];
        $positions = ['general' => [], 'more' => []];

        foreach ($parts as $id => $definitions) {
            $more = array_search($id, self::MORE, true);
            [$label, $position] = match (true) {
                SettingHomes::OTHERS === $id => [$this->translator->trans('Other extensions', [], 'quire-admin'), 6],
                SettingHomes::OWN === $id => [$this->translator->trans('This site\'s own settings', [], 'quire-admin'), 4],
                str_starts_with($id, 'theme.') => [$this->translator->trans('From the {name} theme', ['name' => $this->ownerTitle($definitions[0]->owner)], 'quire-admin'), 5],
                'name' === $id => [$this->translator->trans('Name', [], 'quire-admin'), 0],
                'time' === $id => [$this->translator->trans('Time and homepage', [], 'quire-admin'), 1],
                'contact' === $id => [$this->translator->trans('Contact', [], 'quire-admin'), 2],
                'security' === $id => [$this->translator->trans('Security contacts', [], 'quire-admin'), 3],
                false !== $more => [$this->groupLabel(substr($id, \strlen(SettingHomes::GROUP))), $more],
                // A group the site made
                default => [$this->groupLabel(substr($id, \strlen(SettingHomes::GROUP))), 4],
            };
            $byOwner = [];

            foreach ($definitions as $definition) {
                $byOwner[SettingHomes::OTHERS === $id ? $definition->owner : ''][] = $definition;
            }

            $sections = [];

            foreach ($byOwner as $extension => $its) {
                $sentences = $this->sentences($its);

                if ([] !== $sentences) {
                    $sections[] = ['label' => '' === $extension ? null : $this->ownerTitle($extension), 'sentences' => $sentences];
                }
            }

            usort($sections, static fn (array $a, array $b): int => $a['label'] <=> $b['label']);

            if ([] !== $sections) {
                $place = false === $more ? 'general' : 'more';
                $folded = false === $more ? $position > 2 : SettingHomes::GROUP.'permalinks' === $id;
                $document[$place][] = ['id' => str_replace('.', '-', $id), 'label' => $label, 'folded' => $folded, 'summary' => $folded ? $this->summary(array_merge(...array_column($sections, 'sentences')), false !== $more) : null, 'sections' => $sections];
                $positions[$place][] = [$position, $label];
            }
        }

        array_multisort($positions['general'], $document['general']);
        array_multisort($positions['more'], $document['more']);

        return $document;
    }

    /**
     * What a fold has, before it's opened: how many are changed, or how many are set.
     *
     * @param list<Sentence> $sentences
     */
    private function summary(array $sentences, bool $changed): string
    {
        if ($changed) {
            return $this->translator->trans('{count, plural, =0 {not changed} one {# changed} other {# changed}}', ['count' => \count(array_filter($sentences, static fn (array $sentence): bool => $sentence['changed']))], 'quire-admin');
        }

        $set = \count(array_filter($sentences, fn (array $sentence): bool => !\in_array($this->settings->get($sentence['entry']['definition']->key), [null, '', []], true)));

        return $this->translator->trans('{unset, plural, =0 {{set, plural, one {# set} other {# set}}} other {{set, plural, =0 {{unset, number} not set} other {{set, number} set, {unset, number} not set}}}}', ['set' => $set, 'unset' => \count($sentences) - $set], 'quire-admin');
    }

    /**
     * An extension's settings, for the page they're on; empty for who may not change settings.
     *
     * @param array<string, string> $said Sentences to use instead of the settings' own, by key (see {@see sentences()})
     *
     * @return list<Sentence>
     */
    public function of(string $owner, array $said = []): array
    {
        return $this->security->isGranted(SettingsController::ABILITY) && $this->homes->page($owner) instanceof MenuItem
            ? $this->sentences(array_filter($this->inReadingOrder(), static fn (SettingDefinition $definition): bool => $owner === $definition->owner), $said)
            : [];
    }

    /**
     * Every setting as a sentence, wherever it is.
     *
     * @return list<Sentence>
     */
    public function all(): array
    {
        return $this->sentences($this->inReadingOrder());
    }

    /**
     * Each setting in its own sentence (its phrase, or its label), with its value as it reads and what it is by
     * default. Those that say nothing now, e.g. which page is the homepage while the list is, are left out.
     *
     * @param array<SettingDefinition> $definitions
     * @param array<string, string>    $said        Sentences to use instead, by key, e.g. one that says what an empty value does
     *                                              now: translated, the part that says the value in square brackets
     *
     * @return list<Sentence>
     */
    private function sentences(array $definitions, array $said = []): array
    {
        $sentences = [];

        foreach ($definitions as $definition) {
            if (!$this->settings->applies($definition->key)) {
                continue;
            }

            $entry = $this->entry($definition);
            $value = $this->settings->get($definition->key);
            [$before, $shown, $after] = $this->sentence($definition, $value, $said[$definition->key] ?? null);

            // A homepage that's a page reads as one sentence, each of the two settings on its own words:
            // "Its homepage shows [the page] [“Venues”]."
            if ($this->homepageIsAPage()) {
                [$homepage, $page] = $this->homepagePage($this->settings->get('site.homepage_page'));

                if ('site.homepage' === $definition->key) {
                    [$before, $shown, $after] = $this->sentence($definition, $value, $homepage);
                } elseif ('site.homepage_page' === $definition->key) {
                    [$before, $after] = array_pad(explode('{page}', $this->translator->trans('{page}.', [], 'quire-admin'), 2), 2, '');
                    $shown = $page;
                }
            }
            // Punctuation stays on the value's line
            $close = 1 === preg_match('/^\p{P}+/u', $after, $mark) ? $mark[0] : '';
            $sentences[] = [
                'entry' => $entry,
                'group' => $this->group($definition),
                'control' => $this->id($definition->key),
                'anchor' => SettingHomes::anchor($definition->key),
                'before' => $before,
                'close' => $close,
                'after' => substr($after, \strlen($close)),
                'shown' => $shown,
                'changed' => 'database' === $entry['source'] && $value !== $definition->default,
                'default' => $this->shown($definition, $definition->default),
            ];
        }

        return $sentences;
    }

    /**
     * The setting's sentence for a value: what's before the value, the value as it reads, and what's after it.
     *
     * @return array{string, string, string}
     */
    private function sentence(SettingDefinition $definition, mixed $value, ?string $said = null): array
    {
        $said ??= $this->inWholeSentence($definition, $value);

        // A whole sentence, the value in square brackets: "Who did what is kept [for 1 day]."
        if (null !== $said && 1 === preg_match('/^([^\[]*)\[(.+?)\](.*)$/su', $said, $parts)) {
            return [$parts[1], $parts[2], $parts[3]];
        }

        $phrase = null === $definition->phrase || !str_contains($definition->phrase, '{value}')
            ? $this->translator->trans('{label}: {value}.', ['label' => $this->labels->setting($definition)], 'quire-admin')
            : $this->translator->trans($definition->phrase, [], Labels::domainOf($definition->owner));
        [$before, $after] = array_pad(explode('{value}', $phrase, 2), 2, '');

        return [$before, $this->shown($definition, $value), $after];
    }

    private function homepageIsAPage(): bool
    {
        return 'page' === $this->settings->get('site.homepage') && $this->settings->applies('site.homepage_page') && $this->schema->has('site.homepage_page');
    }

    /**
     * A number's sentence, worded for that number, or null for settings that declare none.
     */
    private function inWholeSentence(SettingDefinition $definition, mixed $value): ?string
    {
        $sentence = 0 === $value && null !== $definition->unlimited ? $definition->unlimited : $definition->phrase;

        return \is_int($value) && null !== $sentence && str_contains($sentence, '[') ? $this->translator->trans($sentence, ['value' => $value], Labels::domainOf($definition->owner)) : null;
    }

    /**
     * Core's as they read best, others in the order they're declared.
     *
     * @return list<SettingDefinition>
     */
    private function inReadingOrder(): array
    {
        $definitions = array_values($this->definitions());
        $position = static fn (SettingDefinition $definition): int => false === ($index = array_search($definition->key, self::READING_ORDER, true)) ? \count(self::READING_ORDER) : $index;
        usort($definitions, fn (SettingDefinition $a, SettingDefinition $b): int => [$position($a), $this->schema->position($a->key)] <=> [$position($b), $this->schema->position($b->key)]);

        return $definitions;
    }

    private function ownerTitle(string $id): string
    {
        return ($this->installed->extensionsAndThemes()[$id] ?? null)->title ?? $id;
    }

    /**
     * How a value reads in a sentence: its label, the value itself, or what it is; short for a list.
     */
    public function shown(SettingDefinition $definition, mixed $value, bool $short = false): string
    {
        // Short, e.g. in a list of changes: "on" instead of "need a reviewer's approval".
        $label = $short && \is_bool($value) ? null : $definition->valueLabel($value);

        if (!$definition->sensitive && 1 === preg_match('/\[(.+?)\]/su', (string) $this->inWholeSentence($definition, $value), $said)) {
            return $said[1];
        }

        return match (true) {
            null !== $label => $this->translator->trans($label, [], Labels::domainOf($definition->owner)),
            $definition->sensitive => $this->translator->trans(null === $value || '' === $value ? 'not set' : 'set · hidden', [], 'quire-admin'),
            ContentChecker::LEVELS_SETTING === $definition->key && \is_array($value) => $this->levelsShown($value),
            null === $value, '' === $value, [] === $value => $this->translator->trans('not set', [], 'quire-admin'),
            'site.homepage_page' === $definition->key && \is_string($value) => $this->pageShown($value),
            'site.homepage_listing' === $definition->key && \is_string($value) && $this->types->has($value) => $this->typeShown($value),
            'site.locale' === $definition->key && \is_string($value) => '' !== (string) \Locale::getDisplayName($value, $this->translator->getLocale()) ? (string) \Locale::getDisplayName($value, $this->translator->getLocale()) : $value,
            \is_bool($value) => $this->translator->trans($value ? 'on' : 'off', [], 'quire-admin'),
            \is_array($value) => $this->listShown($value),
            // Longer text, as it's said: in quotes.
            SettingType::String === $definition->type && 'textarea' === $definition->widget && \is_string($value) => '“'.$value.'”',
            default => \is_scalar($value) ? (string) $value : '',
        };
    }

    /**
     * A page by its title, never by its ID. The title of one that isn't published is only for who may see drafts.
     */
    private function pageShown(string $value): string
    {
        [$state, $title] = $this->page($value);

        return match ($state) {
            'title' => '“'.$title.'”',
            'gone' => $this->translator->trans('a page that no longer exists', [], 'quire-admin'),
            'unpublished' => $this->translator->trans('a page that isn\'t published', [], 'quire-admin'),
            default => $value,
        };
    }

    /**
     * What a page setting's value names: a page by its title, one that no longer exists, one that isn't
     * published (for who may not see drafts), or another path, e.g. of another site in a file brought in.
     *
     * @return array{'title'|'gone'|'unpublished'|'other', ?string}
     */
    private function page(string $value): array
    {
        $isHomepage = 'page' === $this->settings->get('site.homepage') && $value === $this->settings->get('site.homepage_page');
        $id = $isHomepage ? $this->permalinks->homepageId() : $value;
        $page = null === $id ? null : $this->content->find($id);

        return match (true) {
            !$page instanceof Content && !$isHomepage => ['other', null],
            !$page instanceof Content, 'page' !== $page->type, $page->deletedAt instanceof \DateTimeImmutable => ['gone', null],
            $this->security->isGranted('content.page.view_drafts'), $this->content->query('page')->where('id', '=', $page->id)->first() instanceof Content => ['title', $page->title],
            default => ['unpublished', null],
        };
    }

    /**
     * A homepage that's a page, in one sentence: "Its homepage shows [the page] [“Venues”]." Its words for
     * what the homepage shows, and the page's own words.
     *
     * @return array{string, string}
     */
    private function homepagePage(mixed $value): array
    {
        [$state, $title] = \is_string($value) && '' !== $value ? $this->page($value) : ['none', null];
        $said = fn (string $text): string => $this->translator->trans($text, [], 'quire-admin');

        return match ($state) {
            'title' => [$said('Its homepage shows [the page]'), '“'.$title.'”'],
            'gone' => [$said('Its homepage shows [a page]'), $said('that no longer exists')],
            'unpublished' => [$said('Its homepage shows [a page]'), $said('that isn\'t published')],
            'none' => [$said('Its homepage shows [a page]'), $said('not chosen yet')],
            default => [$said('Its homepage shows [the page]'), \is_string($value) ? $value : ''],
        };
    }

    /**
     * A type inside a sentence: "posts". German writes nouns with a capital there too.
     */
    private function typeShown(string $type): string
    {
        $name = $this->labels->type($this->types->get($type), plural: true);

        return 'de' === \Locale::getPrimaryLanguage($this->translator->getLocale()) ? $name : mb_strtolower($name);
    }

    /**
     * A list as words, e.g. "news, results"; anything else as JSON.
     *
     * @param array<mixed> $value
     */
    private function listShown(array $value): string
    {
        if (array_is_list($value)) {
            return implode(', ', array_map(strval(...), array_filter($value, \is_scalar(...))));
        }

        $json = json_encode($value, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE);

        return false === $json ? '' : $json;
    }

    /**
     * The checks that aren't at their default level, e.g. "Images have a description: error".
     *
     * @param array<mixed> $levels
     */
    private function levelsShown(array $levels): string
    {
        $checks = array_column($this->checker->checks(), null, 'id');
        $shown = [];

        foreach ($levels as $id => $level) {
            if (\is_string($level)) {
                $check = $checks[$id] ?? null;
                $label = null === $check ? (string) $id : $this->labels->owned($check['label'], $check['owner']);
                $shown[] = $label.' — '.('off' === $level ? $this->translator->trans('Off', [], 'quire-admin') : $this->translator->trans('check.'.$level, [], 'quire-admin'));
            }
        }

        return [] === $shown ? $this->translator->trans('each at its default level', [], 'quire-admin') : implode('; ', $shown);
    }

    /**
     * Saves the group's settings that changed.
     *
     * @param array<mixed>                  $submitted By key, as the form sent them
     * @param \Closure(string, mixed): bool $confirmed Whether the person confirmed giving the setting the value, for one that
     *                                                 keeps less than now; those they didn't aren't changed, and are in "lowered"
     *
     * @return array{changed: list<string>, errors: array<string, string>, values: array<string, mixed>, lowered: array<string, mixed>}
     */
    public function save(string $group, array $submitted, \Closure $confirmed): array
    {
        [$changed, $errors, $values, $lowered] = [[], [], [], []];

        foreach ($this->definitions() as $key => $definition) {
            // Only what the form sent: a form can be one setting's, e.g. in the settings document.
            if ($group !== $this->group($definition) || 'environment' === $this->settings->source($key) || !\array_key_exists($key, $submitted)) {
                continue;
            }

            $sent = $submitted[$key];

            // A sensitive setting changes only when a new value is entered.
            if ($definition->sensitive && (null === $sent || '' === $sent)) {
                continue;
            }

            try {
                $value = ContentChecker::LEVELS_SETTING === $key ? $this->levels($sent) : $this->value($definition, $sent);
            } catch (InvalidInputException $e) {
                $errors[$key] = $e->getMessage();
                $values[$key] = $sent;

                continue;
            }

            if ($this->normalized($value) === $this->normalized($this->settings->get($key))) {
                continue;
            }

            $refusal = $this->refusal($key, $value) ?? $this->rangeInWords($definition, $value);

            if (null !== $refusal) {
                $errors[$key] = $refusal;
                $values[$key] = $value;

                continue;
            }

            if ($definition->lowers($this->settings->get($key), $value) && !$confirmed($key, $value)) {
                $lowered[$key] = $value;

                continue;
            }

            try {
                $this->settings->set($key, $value);
                $changed[] = $key;
            } catch (InvalidSettingValueException $e) {
                $errors[$key] = $e->getMessage();
                $values[$key] = $value;
            }
        }

        return ['changed' => $changed, 'errors' => $errors, 'values' => [...$values, ...$lowered], 'lowered' => $lowered];
    }

    /**
     * Why the setting can't be set to the value, in the admin's language where Quire says it, or null when
     * {@see Settings::set()} takes it: what Ctrl K says before anything is saved.
     */
    public function problem(SettingDefinition $definition, mixed $value): ?string
    {
        $problem = $this->settings->problem($definition->key, $value);

        return match (true) {
            null === $problem => null,
            null !== $this->settings->lockedBy($definition->key) => $this->translator->trans('It’s set by whoever runs the site.', [], 'quire-admin'),
            null !== $definition->validate($value) => $this->typeInWords($definition),
            default => $this->rangeInWords($definition, $value) ?? $problem,
        };
    }

    /**
     * What kind of value the setting takes, in words, for one that isn't.
     */
    private function typeInWords(SettingDefinition $definition): string
    {
        [$message, $parameters] = match (true) {
            SettingType::Int === $definition->type && null !== $definition->unlimited && null === $definition->max => ['Must be a whole number, {min} or more. 0 keeps everything.', ['min' => $definition->min ?? 0]],
            SettingType::Int === $definition->type => ['Enter a whole number.', []],
            SettingType::Float === $definition->type => ['Enter a number.', []],
            SettingType::Bool === $definition->type => ['Say on or off.', []],
            SettingType::Enum === $definition->type => ['That isn’t one of its choices.', []],
            default => ['It always needs a value.', []],
        };

        return $this->translator->trans($message, $parameters, 'quire-admin');
    }

    /**
     * Why a number or a text can't be the setting's, in the admin's language, or null when its range and format
     * allow it (the rest {@see Settings::set()} checks).
     */
    private function rangeInWords(SettingDefinition $definition, mixed $value): ?string
    {
        if (null !== $definition->validate($value) || null === $definition->refusal($value)) {
            return null;
        }

        [$message, $parameters] = match (true) {
            SettingFormat::Email === $definition->format => ['Enter an email address, e.g. name@example.com.', []],
            SettingFormat::Sender === $definition->format => ['Enter an email address, with a name if you like: News <news@example.com>.', []],
            SettingFormat::Url === $definition->format => ['Enter a web address that starts with https:// or http://.', []],
            null !== $definition->unlimited && null === $definition->max => ['Must be a whole number, {min} or more. 0 keeps everything.', ['min' => $definition->min ?? 0]],
            null === $definition->max => ['Must be {min} or more.', ['min' => $definition->min]],
            null === $definition->min => ['Must be {max} or less.', ['max' => $definition->max]],
            default => ['Must be from {min} to {max}.', ['min' => $definition->min, 'max' => $definition->max]],
        };

        return $this->translator->trans($message, $parameters, 'quire-admin');
    }

    /**
     * The value with object keys sorted: JSON settings come back with their keys in PostgreSQL's order.
     */
    private function normalized(mixed $value): mixed
    {
        if (!\is_array($value)) {
            return $value;
        }

        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map($this->normalized(...), $value);
    }

    public function id(string $key): string
    {
        return 'setting-'.str_replace('.', '-', $key);
    }

    /**
     * @return array<string, SettingDefinition>
     */
    private function definitions(): array
    {
        return array_diff_key($this->schema->all(), array_flip(self::ELSEWHERE));
    }

    private function group(SettingDefinition $definition): string
    {
        return $definition->group ?? $definition->owner;
    }

    /**
     * A group named after an installed extension takes its title from the extension's texts, as its settings'
     * labels do; the groups core and the admin define, from the admin's. (By the group's name, not by whose
     * setting comes first; core's names are no extension's, see ManifestParser::CORE_NAMESPACES.).
     */
    private function groupLabel(string $group): string
    {
        $key = 'settings.group.'.$group;
        $label = $this->translator->trans($key, [], $this->installed->has($group) ? $group : 'quire-admin');

        return $label !== $key ? $label : ucfirst(str_replace(['-', '_'], ' ', $group));
    }

    /**
     * The field a setting is edited as, for the editor's widgets.
     */
    private function field(SettingDefinition $definition): FieldDefinition
    {
        $type = match ($definition->type) {
            SettingType::String => FieldType::String,
            SettingType::Bool => FieldType::Bool,
            SettingType::Int => FieldType::Int,
            SettingType::Float => FieldType::Float,
            SettingType::Enum => FieldType::Enum,
            SettingType::List => FieldType::List,
            SettingType::Json => FieldType::Json,
        };

        return new FieldDefinition($definition->key, $type, $definition->owner, choices: $definition->choices, min: $definition->min, max: $definition->max, widget: $definition->widget);
    }

    private function widget(SettingDefinition $definition): string
    {
        $widget = $this->field($definition)->widget();

        return $this->widgets->has($widget) ? $widget : 'text';
    }

    /**
     * @throws InvalidInputException
     */
    private function value(SettingDefinition $definition, mixed $sent): mixed
    {
        $value = $this->widgets->value($this->widget($definition), $this->field($definition), $sent);

        return match (true) {
            null !== $value || $definition->nullable => $value,
            // Empty text is a value when the setting can't be empty-as-null.
            SettingType::String === $definition->type => '',
            SettingType::List === $definition->type => [],
            default => $value,
        };
    }

    /**
     * A choice per check: its default, or a level.
     */
    private function checkLevels(mixed $value, FieldControl $control): Markup
    {
        $levels = \is_array($value) ? $value : [];
        $html = '<table class="q-table check-levels"><tbody>';

        foreach ($this->checker->checks() as $check) {
            $name = htmlspecialchars($control->name.'['.$check['id'].']');
            $id = htmlspecialchars($control->id.'-'.str_replace('.', '-', $check['id']));
            $current = \is_string($levels[$check['id']] ?? null) ? $levels[$check['id']] : '';
            $options = '';

            foreach (['' => $this->translator->trans('Default ({level})', ['level' => $this->translator->trans('check.'.$check['default']->value, [], 'quire-admin')], 'quire-admin'), 'error' => $this->translator->trans('check.error', [], 'quire-admin'), 'warning' => $this->translator->trans('check.warning', [], 'quire-admin'), 'off' => $this->translator->trans('Off', [], 'quire-admin')] as $level => $label) {
                $options .= \sprintf('<option value="%s"%s>%s</option>', $level, $level === $current ? ' selected' : '', htmlspecialchars($label));
            }

            $html .= \sprintf('<tr><th scope="row"><label for="%s">%s</label> <span class="q-meta">%s</span></th><td><select name="%s" id="%s">%s</select></td></tr>', $id, htmlspecialchars($this->labels->owned($check['label'], $check['owner'])), htmlspecialchars($check['id']), $name, $id, $options);
        }

        return new Markup($html.'</tbody></table>', 'UTF-8');
    }

    /**
     * @return array<string, string>
     */
    private function levels(mixed $sent): array
    {
        $levels = [];

        foreach (\is_array($sent) ? $sent : [] as $check => $level) {
            if (\is_string($level) && \in_array($level, ['error', 'warning', 'off'], true)) {
                $levels[(string) $check] = $level;
            }
        }

        ksort($levels);

        return $levels;
    }
}
