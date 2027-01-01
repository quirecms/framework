<?php

declare(strict_types=1);

namespace Quire\Admin\Twig;

use Quire\Admin\Content\ContentLists;
use Quire\Admin\Dashboard\Inbox;
use Quire\Admin\Dashboard\InboxItem;
use Quire\Admin\Navigation\AdminMenu;
use Quire\Admin\Navigation\MenuItem;
use Quire\Admin\Preferences\AdminPreferences;
use Quire\Admin\Preferences\UnderTheHood;
use Quire\Admin\Schema\SchemaProblems;
use Quire\Admin\Site\SettingsForm;
use Quire\Admin\Site\SiteStatements;
use Quire\Content\Type\ContentTypeDefinition;
use Quire\Extension\InstalledExtensions;
use Quire\Permission\ViewAs;
use Quire\Translation\Labels;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Attribute\AsTwigFilter;
use Twig\Attribute\AsTwigFunction;
use Twig\Environment;
use Twig\Markup;

/**
 * Twig functions of the admin's templates.
 *
 * @internal
 */
final readonly class AdminExtension
{
    public function __construct(
        private AdminMenu $menu,
        private ContentLists $contentLists,
        private UnderTheHood $hood,
        private AdminPreferences $preferences,
        private TranslatorInterface $translator,
        private RelativeTime $time,
        private Security $security,
        private UrlGeneratorInterface $urls,
        private Inbox $inbox,
        private Labels $labels,
        private SchemaProblems $schemaProblems,
        private InstalledExtensions $installed,
        private SettingsForm $settings,
        private RequestStack $requests,
        private ViewAs $viewAs,
        private SiteStatements $statements,
    ) {
    }

    /**
     * Content types made in the admin that the build left out, and why: for those who may change them.
     *
     * @return list<string>
     */
    #[AsTwigFunction(name: 'quire_admin_schema_problems')]
    public function schemaProblems(): array
    {
        return $this->schemaProblems->forCurrentUser();
    }

    /**
     * How many things wait for the current user, for the count beside Home.
     */
    #[AsTwigFunction(name: 'quire_admin_inbox_count')]
    public function inboxCount(): int
    {
        return $this->inbox->count();
    }

    /**
     * Text with what it's about marked with **…** (see {@see InboxItem}): escaped, the marked parts bold.
     */
    #[AsTwigFilter(name: 'quire_admin_marked')]
    public function marked(string $text): Markup
    {
        $html = htmlspecialchars($text, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8');

        return new Markup((string) preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $html), 'UTF-8');
    }

    /**
     * @return array<string, list<MenuItem>>
     */
    #[AsTwigFunction(name: 'quire_admin_menu')]
    public function menu(): array
    {
        return $this->menu->sections();
    }

    /**
     * The list of the Site section's pages, by group (see {@see AdminMenu::site()}).
     *
     * @return array<string, list<MenuItem>>
     */
    #[AsTwigFunction(name: 'quire_admin_site_menu')]
    public function siteMenu(): array
    {
        return $this->menu->site();
    }

    /**
     * What the current user may create, for the "New" menu.
     *
     * @return list<array{label: string, url: string}>
     */
    #[AsTwigFunction(name: 'quire_admin_new')]
    public function new(): array
    {
        return array_values(array_map(
            fn (ContentTypeDefinition $type): array => ['label' => $this->labels->type($type), 'url' => $this->urls->generate('quire_admin_content_new', ['type' => $type->id])],
            array_filter($this->contentLists->listableTypes(), fn (ContentTypeDefinition $type): bool => $this->security->isGranted('content.'.$type->id.'.create')),
        ));
    }

    /**
     * "Right now" on an extension's own page: what it says with {@see \Quire\Admin\Extend\Admin::statements()}, what
     * needs attention first. Nothing when it says nothing.
     */
    #[AsTwigFunction(name: 'quire_admin_right_now', needsEnvironment: true)]
    public function rightNow(Environment $twig, string $extension): Markup
    {
        $statements = $this->statements->of($extension, $this->requests->getMainRequest()?->getPathInfo() ?? '');

        return new Markup([] === $statements ? '' : $twig->render('@quire_admin/site/_right_now.html.twig', ['statements' => $statements]), 'UTF-8');
    }

    /**
     * The card with an extension's settings, for the page it named with {@see \Quire\Admin\Extend\Admin::settingsOn()}.
     * Nothing for who may not change settings.
     *
     * @param array<string, string> $said Sentences to use instead of the settings' own, by key: translated, the part that
     *                                    says the value in square brackets
     */
    #[AsTwigFunction(name: 'quire_admin_settings_card', needsEnvironment: true)]
    public function settingsCard(Environment $twig, string $extension, array $said = []): Markup
    {
        $sentences = $this->settings->of($extension, $said);

        return new Markup([] === $sentences ? '' : $twig->render('@quire_admin/site/settings_card.html.twig', [
            'id' => $extension,
            'name' => $this->owner($extension),
            'sentences' => $sentences,
            'back' => $this->requests->getMainRequest()?->getRequestUri() ?? '',
        ]), 'UTF-8');
    }

    /**
     * Whose unsaved text the page keeps (see unsaved.js), or null when nobody is signed in with an account.
     *
     * @return array{user: string, seeing_as: bool}|null
     */
    #[AsTwigFunction(name: 'quire_admin_unsaved')]
    public function unsaved(): ?array
    {
        $user = $this->security->getUser()?->getUserIdentifier();

        return null === $user ? null : ['user' => $user, 'seeing_as' => null !== $this->viewAs->ids()];
    }

    #[AsTwigFunction(name: 'quire_admin_hood')]
    public function hood(): bool
    {
        return $this->hood->isOn();
    }

    /**
     * The name of the extension or theme something comes from, by ID, e.g. "Privacy and cookies".
     */
    #[AsTwigFunction(name: 'quire_admin_owner')]
    public function owner(string $id): string
    {
        return ($this->installed->extensionsAndThemes()[$id] ?? null)->title ?? $id;
    }

    /**
     * What something is called behind the admin, e.g. its ID, package, setting key or environment variable: each as
     * code, for who switched on "Developer details", and nothing for others. Pages say such names only with this,
     * and commands only where quire_admin_hood() is true.
     */
    #[AsTwigFunction(name: 'quire_admin_technical')]
    public function technical(?string ...$names): Markup
    {
        $names = $this->hood->isOn() ? array_filter($names, static fn (?string $name): bool => null !== $name && '' !== $name) : [];
        $codes = array_map(static fn (string $name): string => '<code>'.htmlspecialchars($name, \ENT_QUOTES | \ENT_SUBSTITUTE, 'UTF-8').'</code>', $names);

        return new Markup([] === $codes ? '' : '<span class="q-technical">'.implode(' · ', $codes).'</span>', 'UTF-8');
    }

    /**
     * The person's preferences of the admin: the attributes of <html>, each choice, and the languages.
     *
     * @return array{attributes: array<string, string>, values: array<string, string>, languages: array<string, string>, language: ?string, site_language: string, single_keys: bool}
     */
    #[AsTwigFunction(name: 'quire_admin_preferences')]
    public function preferences(): array
    {
        return [
            'attributes' => $this->preferences->attributes(),
            // By the form's fields: "theme" => "dark".
            'values' => array_map($this->preferences->get(...), array_filter(AdminPreferences::FIELDS, static fn (string $name): bool => isset(AdminPreferences::CHOICES[$name]))),
            'languages' => $this->preferences->languages(),
            'language' => $this->preferences->language(),
            'site_language' => $this->preferences->siteLanguage(),
            'single_keys' => $this->preferences->singleKeys(),
        ];
    }

    /**
     * A number as the admin's language writes it, e.g. "2,140" or "2.140".
     */
    #[AsTwigFilter(name: 'quire_admin_number')]
    public function number(int|float $number): string
    {
        return (string) new \NumberFormatter($this->translator->getLocale(), \NumberFormatter::DECIMAL)->format($number);
    }

    /**
     * A date in the admin's language, by an ICU pattern, e.g. "LLLL y" for "October 2026"; in the date's
     * own time zone.
     */
    #[AsTwigFilter(name: 'quire_admin_date')]
    public function date(\DateTimeImmutable $at, string $pattern): string
    {
        return (string) new \IntlDateFormatter($this->translator->getLocale(), \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $at->getTimezone(), null, $pattern)->format($at);
    }

    /**
     * A day, e.g. "14 Nov", in a <time> with the exact time: HTML for quire_trans_html's parameters.
     */
    #[AsTwigFilter(name: 'quire_admin_day')]
    public function day(\DateTimeInterface $at, ?string $timezone = null): Markup
    {
        $local = \DateTimeImmutable::createFromInterface($at);

        if (null !== $timezone && '' !== $timezone) {
            $local = $local->setTimezone(new \DateTimeZone($timezone));
        }

        return new Markup(\sprintf('<time datetime="%s">%s</time>', htmlspecialchars($at->format('c'), \ENT_QUOTES), htmlspecialchars($local->format('j M'), \ENT_QUOTES)), 'UTF-8');
    }

    /**
     * A time as people say it, e.g. "2 h ago" or "Tue 09:00", in a <time> with the exact time.
     */
    #[AsTwigFilter(name: 'quire_admin_when')]
    public function when(\DateTimeImmutable $at): Markup
    {
        return $this->time->html($at);
    }
}
