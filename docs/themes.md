# Themes

A theme decides how the site looks: it's a Composer package of templates and assets that the site uses instead of Quire's plain built-in templates. A site has one active theme. A theme can inherit from another and change only the templates it needs to.

## The default theme

New sites use `quire/theme-default` (ID `quire-theme-default`): plain semantic HTML and CSS, responsive, with a light and a dark look that follows the visitor's system setting. It meets WCAG 2.2 AA (contrast of at least 4.5:1, a skip link, landmarks, visible focus; checked with axe, and at 320 pixels with text at 200% nothing scrolls sideways but code and wide tables). It writes right-to-left languages mirrored, comes in English and German, and its fonts (Newsreader, Inter, and Source Serif 4 for Cyrillic, all under the SIL Open Font License) are served by the site, preloaded, and never swapped in while someone reads.

What it shows:

- **The home page** is the edition: the newest post leads, then the rest of its week by day ("This week", at most three a day), then the earlier posts by month, and "All posts". It has no pager. With `site.homepage` = `edition`, "All posts" is the list at its own address (`/blog`) from page 1. With `listing` (the default), that list has one address, the home page's, so "All posts" goes on from page 2.
- **"All posts"**, the archive: every post by month, with the pager (page numbers past five pages) and "Jump to a month". Each month links to the list page where it starts, and the months on the page say so.
- **A post**: where it lives (Posts › its month), the date and reading time, "On this page" from three headings up, footnotes in the margin, results tables as one row per match on phones, its public history ("Updated", "Corrected", with the author's notes for readers), then Newer and Older. It names no author until authors choose a public name (YorvoID).
- **A page**: its breadcrumb, when it was last updated, and the pages in its section.
- **The empty home page**: "Nothing here yet." for visitors; the setup steps for its owner (`quire_setup_steps()`).
- **Errors**: "Page not found" with the address asked for, quire/seo's suggestions when it's installed, and the latest posts; the error page reads nothing from the database.
- **The site's mark**: a monogram made from the site's name, in the accent color, until Quire can store a logo.

Its settings:

| Setting | Values | Default |
|---------|--------|---------|
| `theme.quire-theme-default.accent` | `blue`, `green`, `purple`, `orange`, `red`: the color of links and highlights | `blue` |
| `theme.quire-theme-default.show_dates` | Whether posts show their date. Without dates the home page has no week and no months | `true` |
| `theme.quire-theme-default.show_credit` | Whether "This site runs on Quire" shows at the bottom of every page | `true` |
| `theme.quire-theme-default.show_loads_nothing` | Whether the footer says "This site loads nothing from other companies." It shows only while it's true: the policy the site's pages are sent is enforced, every source is the site's own, nothing is reported or hinted to another site, and no template of the theme names another site's address (`quire_loads_only_from_this_site()`). A service visitors are asked about, a font or an image from another site removes it | `true` |

To change more, make a child theme with `"parent": "quire-theme-default"` (see [Writing a theme](#writing-a-theme)), or override single templates in the site's `templates/`. Its stylesheet is built on CSS custom properties, so a few lines restyle it:

```css
/* assets/styles/app.css of the site, or a child theme's stylesheet */
:root { --font-read: Georgia, serif; --measure: 40rem; }
```

How a list shows each post is its card, `content/_card.html.twig` (a row: day, title, excerpt). The home page, "All posts" and the 404 page all use it, and the admin shows it alone; it gets `dated`, `with_month` and `in_list` from lists, and must work without them. The layout has a `ribbon` block above the whole site (the preview notice) and takes `minimal: true` from pages that must render when the site can't (no navigation, nothing from the database), and `body_class` from a child theme's templates: classes added to `<body>` after the theme's own (`{% set body_class = 'product' %}` before `extends`, or passed down), so a child keeps the default layout and still marks its pages. A child whose design is light only sets `color_scheme` to `'light'` the same way (in its layout, for every page): the page then asks the browser for no dark colors (`<meta name="color-scheme" content="light">`), and the default theme's own dark colors stay off, whatever the reader's setting. A child theme can replace parts of the layout and keep the rest: `header` (the masthead), `brand` inside it (the link home), `footer` (the whole footer), and `footer_base` inside it (copyright and "This site runs on Quire"). For a company's own logo and legal line:

```twig
{# templates/layout.html.twig of a child theme #}
{% extends '@quire-theme-default/layout.html.twig' %}

{% block brand %}<a class="qd-brand" href="{{ quire_home_url() }}"><img src="{{ quire_asset('theme/logo.svg') }}" alt="{{ site.title }}"></a>{% endblock %}

{% block footer_base %}<p>© {{ quire_now()|date('Y') }} Acme Ltd · Reg. 123</p>{{ parent() }}{% endblock %}
```

Its templates are the reference for writing your own: each one starts with a comment listing the variables, blocks and slots it has.

### What a child theme may rely on

The default theme's own classes start with `qd-`, so a child theme's classes never meet its rules by accident (a child's `.lead` isn't the default theme's `.qd-lead`). Its stylesheet is in the cascade layer `quire-theme-default`, above quire/privacy's `quire-privacy`; a site's and a child theme's own CSS, outside any layer, wins over both whatever order they load in, so a child restyles with plain rules, no `!important` or long selectors. The few rules the theme marks `!important` (hidden elements, visually hidden text, reduced motion, print) stay as they are.

These are the default theme's interface for children, kept from one version to the next; a test fails if one disappears. Everything else in its stylesheet is internal and may change in any release.

- **Custom properties:** `--paper`, `--paper-2`, `--ink`, `--muted`, `--rule`, `--control`, `--accent`, `--on-accent`, `--notice`, `--notice-bg`, `--danger`, `--danger-bg`, `--font-read`, `--font-display`, `--font-ui`, `--font-mono`, `--measure`, `--container`, `--gutter`, `--radius`, `--band` (the accent band at the top of every page: `--band: 0` removes it).
- **Classes:** `.qd-masthead`, `.qd-brand`, `.qd-site-nav`, `.qd-page`, `.qd-container`, `.qd-site-footer`, `.qd-prose` (the text of an item, where the renderer's markup goes), `.qd-btn`, `.qd-btn--solid`, `.qd-kicker`; and two every theme shares, `.skip-link` and `.visually-hidden`.
- **Variables of the layout:** `body_class` (classes added to `<body>`), `color_scheme` (`'light'` for a design that is light only; otherwise the reader's setting), `minimal`.
- **Blocks of the layout:** `title`, `fonts` (replace it when the child brings its own fonts), `favicon` (replace it with the child's own icon, so the page names one), `head`, `ribbon`, `header`, `brand`, `content`, `footer`, `footer_base`.

## Using a theme

Install another theme with Composer, then make it the site's theme:

```bash
composer require acme/dark
bin/console quire:theme:list
bin/console quire:theme:use acme-dark
bin/console quire:theme:use --none    # Quire's minimal built-in templates
```

Admins can also choose the theme in the admin interface, under "Site" → "Look" (see [admin](admin.md#managing-the-site)).

`quire:theme:use` checks that the theme, the themes it inherits from and the extensions they require are installed, stores the choice in the `theme.active` setting, and rebuilds the application. When Quire runs on several servers, the others notice the change within a few seconds and rebuild by themselves, as they do when an extension is enabled.

If the active theme can't be used later, e.g. because the theme it inherits from was uninstalled, the site keeps working with Quire's built-in templates and `quire:theme:list` reports the problem.

### Previewing a theme

Admins (with `quire.themes.manage`) can see the site in another installed theme before using it: until they stop, the site's pages render with its templates, its stylesheets and its settings at their defaults, for them only; a bar at the top of each page says so and stops it. The admin's own pages stay as they are. Forms start and stop it by posting to the routes `quire_theme_preview` (with `theme`, the theme's ID) and `quire_theme_preview_stop`, with a CSRF token for `quire_theme_preview`; in code, use `Quire\Theme\ThemePreview`.

A theme can be previewed when it and the themes it inherits from add only templates, stylesheets, settings and template namespaces: what else a theme's `extend.php` does (services, slots, scripts, migrations…) only runs once the site is built with it, so for those `ThemePreview::reason()` says why it can't be previewed.

### Pinning the theme in production

When the extensions are pinned in configuration (see [extensions](extensions.md#pinning-extensions-in-production)), so is the theme:

```yaml
quire:
    extensions:
        pinned: true
        enabled: [acme-comments]
        theme: acme-dark
```

Changing it at runtime is then refused; edit the configuration and deploy again. To choose the theme in the admin again, stop pinning: see [Stop pinning](extensions.md#stop-pinning).

## Where templates come from

Quire looks for a template in these places, and uses the first it finds:

1. the site's `templates/` directory
2. the active theme's `templates/`
3. the `templates/` of the themes it inherits from, closest first
4. Quire's built-in templates

So to change one template, copy it to the same path in `templates/` and edit it there. Content templates are found by type and item, most specific first, e.g. `content/post/hello-world.html.twig`, then `content/post/single.html.twig`, then `content/single.html.twig` (see [content](content.md#templates)).

Lists show each item with its **card**: `content/<type>/_card.html.twig`, or `content/_card.html.twig`. To change how lists look, override just the card. The admin also shows the card alone, in the editor, as a preview of where an item will appear, so a card gets only `item`, `type`, `site` and `theme`, and must not use the request (`app.request` and the like); `quire:theme:lint` reports cards that do.

A template that replaces another can still build on it. Each theme's templates are also available under the theme's ID:

```twig
{# templates/content/single.html.twig in the site or a child theme #}
{% extends '@acme-dark/content/single.html.twig' %}

{% block body %}
    <p class="quire-notice">Comments are closed this week.</p>
    {{ parent() }}
{% endblock %}
```

### Changing an extension's templates

Extensions render templates of their own, e.g. `@reviews/summary.html.twig`. A site or a theme changes one by placing a file at `templates/extensions/<namespace>/<path>`, e.g. `templates/extensions/reviews/summary.html.twig`. The order is the same as above: the site's file wins over the theme's, which wins over the extension's. To build on the extension's own version, refer to it with `@!`:

```twig
<div class="card">{% include '@!reviews/summary.html.twig' %}</div>
```

### Functions of an optional extension

A theme that calls an extension's function doesn't compile while that extension is disabled: the function doesn't exist. Place the call inside Twig's `guard` tag, which checks for the function when the template compiles and leaves the call out without it:

```twig
<footer>
    {% guard function quire_consent_settings %}
        {{ quire_consent_settings({state: false}) }}
    {% endguard %}
</footer>
```

`{% else %}` inside the tag gives what to print instead. `quire_extension_enabled(id)` doesn't do this: it's checked when the page renders, after the template has compiled.

## Your first theme

Generate a theme, and the site uses it right away:

```bash
bin/console quire:make:theme acme/dark
```

This creates `themes/dark/`, a child of the default theme: it looks the same until you change it, installs it with Composer (from the local directory, so edits show up immediately), and makes it the site's theme. Then:

1. **Change the look** in `themes/dark/assets/styles.css`. The default theme is built on CSS custom properties, so a few lines go a long way:
   ```css
   :root { --font-body: Georgia, serif; --measure: 40rem; }
   ```
2. **Change a template** by giving the theme its own version: copy e.g. `content/single.html.twig` from the default theme (`vendor/quire/theme-default/templates/`) to `themes/dark/templates/content/single.html.twig` and edit it, or extend the original and change one block:
   ```twig
   {% extends '@quire-theme-default/content/single.html.twig' %}

   {% block content %}
       <p class="quire-notice">Comments are closed this week.</p>
       {{ parent() }}
   {% endblock %}
   ```
3. **Check it** with `bin/console quire:theme:lint` (see [Checking a theme](#checking-a-theme)), and run its tests with `vendor/bin/phpunit -c themes/dark`.
4. **Share it**: the theme is a Composer package. Push `themes/dark/` to a Git repository of its own, then install it on other sites from there (a `vcs` repository in their `composer.json`), from [Packagist](https://packagist.org) once you submit it, or from Private Packagist or Satis. Version it with Git tags.

To start from a blank page instead, without inheriting the default theme, pass `--no-parent`: the theme then has its own layout and content templates, which render every standard slot. `--parent=<id>` inherits from another theme, and `--no-install` only creates the files.

## Writing a theme

A theme is a Composer package of type `quire-theme`:

```
acme-dark/
├── composer.json
├── screenshot.png      (1200 × 900, shown when choosing a theme)
├── extend.php          (optional)
├── assets/
│   ├── style.css
│   └── logo.svg
└── templates/
    ├── layout.html.twig
    └── content/
        └── single.html.twig
```

```json
{
    "name": "acme/dark",
    "type": "quire-theme",
    "require": {
        "quire/core": "^0.6"
    },
    "extra": {
        "quire": {
            "title": "Dark",
            "requires": ["acme-slider"],
            "theme": {
                "parent": "quire-theme-default",
                "screenshot": "screenshot.png"
            }
        }
    }
}
```

`screenshot` is a picture of a page of a site with the theme, 1200 × 900 pixels (PNG, JPEG or WebP), which admin interfaces show when people choose a theme.

`menus` lists the menus the theme draws, by name, its main menu first (see [menus](#menus)).

`supports` lists what the theme draws beyond the templates every theme has. Today that's one thing, `"edition"`: its `content/list.html.twig` lays out a front page when `edition` is true (`site.homepage` = `edition`), unlike the list at its own address. A child theme inherits it from its parent. A site can only choose an edition with a theme that declares it. If a site with an edition switches to a theme that doesn't, the homepage is served as the list (as with `listing`), so the same list never has two addresses.

`extra.quire` takes the same keys as an extension's (see [extensions](extensions.md#the-extraquire-manifest)), with `requires` listing extensions the theme needs, plus a `theme` section:

| Key | Meaning |
|-----|---------|
| `theme.parent` | ID of the theme this one inherits from. Templates the theme doesn't have come from the parent. |
| `theme.menus` | The menus the theme draws, by name, e.g. `{"header": {"label": "Header", "description": "At the top of every page", "depth": 2}, "footer": {"label": "Footer"}}`: what the admin calls each, where it appears, and how many levels the theme draws (1 to 3, 1 by default). Names are up to 32 lowercase letters, digits and underscores. Needs `quire/core` 0.7 or later: earlier versions refuse the key. |
| `theme.parent_stylesheets` | `false` for a theme with a look of its own: the stylesheets of the themes it inherits from don't load, while their templates, settings and files are still used. Defaults to `true`, so a child theme's stylesheet adds to its parent's. |

The theme's ID comes from the package name (`acme/dark` becomes `acme-dark`) unless `extra.quire.id` sets one. IDs of themes and extensions share one namespace.

`templates/layout.html.twig` is the page around every page Quire renders. Quire's own templates extend it and fill the blocks `title`, `head` and `content`, and give it `canonical_url` when the page has one. A theme's templates must render the [standard slots](#slots).

### `extend.php`

A theme can have an `extend.php` like an extension's (see [extensions](extensions.md#extendphp-registering-behaviour)). It runs only while the theme is active, or is a parent of the active theme, after the extensions' and before the site's. The parent's runs before the child's.

### Testing a theme

`quire/testing` runs a theme the way it runs extensions:

```php
final class DarkThemeTest extends ExtensionTestCase
{
    protected static array $extensions = ['acme-slider'];

    protected static ?string $theme = 'acme-dark';

    public function testPostsUseTheThemesLayout(): void
    {
        // …
    }
}
```

## Slots

Slots are the places in a theme's templates where extensions add their parts, e.g. reviews below a post. A theme renders a slot with `quire_slot()`, passing what the slot is about:

```twig
<article>
    <h1>{{ content.title }}</h1>
    {{ body|raw }}
    {{ quire_slot('content.after_body', { content }) }}
</article>
```

Extensions fill slots in their `extend.php` (see [`Extend\Views`](extensions.md#extendviews)), with a template, which gets the context as variables, or with a PHP class:

```php
new Extend\Views()
    ->namespace('reviews', __DIR__.'/templates')
    ->slot('content.after_body', '@reviews/summary.html.twig', priority: 10)
```

A slot shows its fragments by priority, highest first. In debug mode, an HTML comment before each fragment names the extension it comes from, e.g. `<!-- slot content.after_body: acme-reviews -->`. When a fragment fails in production, it's left out and the error is logged, so one extension can't break every page.

Every theme renders these standard slots, so extensions work with any theme. Quire's built-in templates render them too:

| Slot | Where | Context |
|------|-------|---------|
| `head` | Inside `<head>`, e.g. meta tags and stylesheets | none |
| `body_start` | Right after `<body>` | none |
| `body_end` | Right before `</body>`, e.g. scripts | none |
| `header.nav` | The navigation in the site header | none |
| `content.before_title` | Before a content item's title | `content` |
| `content.after_title` | After the title, e.g. date and author | `content` |
| `content.before_body` | Before the body | `content` |
| `content.after_body` | After the body, e.g. reviews or share buttons | `content` |
| `content.footer` | At the end of the item, e.g. comments | `content` |
| `sidebar` | The sidebar, when the theme has one | none |
| `footer` | The site footer | none |
| `error404.suggestions` | On the "page not found" page: pages the visitor may have meant, as links (an SEO extension fills it). Render it only when it's filled: `{% if quire_slot_filled('error404.suggestions') %}{{ quire_slot('error404.suggestions', {path: app.request.pathInfo}) }}{% endif %}` | `path`, the requested path (print it escaped) |

The admin interface renders `admin.head` in its `<head>`: the stylesheets and scripts of the group `admin` (see [extensions](extensions.md#extendassets)). Themes don't render it.

Themes can add slots of their own; name them after the theme, e.g. `acme-dark.hero`. To leave out a wrapper when nothing fills a slot, check with `quire_slot_filled()`:

```twig
{% if quire_slot_filled('sidebar') %}<aside>{{ quire_slot('sidebar') }}</aside>{% endif %}
```

## The template API

Every template, of a theme, an extension or the site, has:

| Name | What it is |
|------|------------|
| `site` | `site.title`, `site.description`, `site.locale` (the site's language), `site.url` (the homepage's absolute URL) and `site.direction` (`ltr`, or `rtl` for languages such as Arabic and Hebrew) |
| `theme` | `theme.id`, `theme.title` and `theme.settings` (see [theme settings](#theme-settings)) |
| `quire_slot(name, context)`, `quire_slot_filled(name)` | Render a [slot](#slots), check whether anything fills it |
| `quire_setting(key)` | A setting's value, for settings exposed to templates; others raise an error, so private settings such as API keys can't end up in a page |
| `quire_extension_enabled(id)` | Whether an extension is enabled, e.g. to show a link to its page |
| `quire_asset(path)` | The versioned URL of an [asset](#assets), e.g. `quire_asset('theme/logo.svg')` |
| `quire_head()` | In the `<head>`: the page's description, canonical URL, Open Graph and Twitter tags, structured data, and the tags extensions add, each once (see [SEO](#seo)). It was called `quire_seo()` before 0.3; the old name works until 1.0. |
| `date\|quire_date(style)` | A date written the way the page's language writes it, e.g. "March 4, 2025" or "4. März 2025"; styles `long` (default), `medium`, `short`, `full`, with the time `long-time`, or parts in the language's own order: `month-year` ("November 2026"), `month` ("Nov"), `day-month` ("November 13"), `day-month-short` ("Nov 13"), `weekday-day` ("Wed, Nov 11"), `day` ("03") |
| `app.request.locale` | The page's language: the site's, or a content item's own, e.g. for `<html lang="…">` |
| `quire_content()`, `quire_url()`, `quire_listing_url()`, `quire_home_url()`, `quire_body()`, `quire_excerpt()` | Content and URLs (see [content](content.md)). Queries also read around an item, with the visitor's visibility: `quire_content('page').ancestorsOf(page)` (a breadcrumb, the top one first), `.siblingsOf(page)`, `quire_content('post').newerThan(post).first()` and `.olderThan(post).first()` (the neighbors; equal dates are broken by the id, so none is skipped) |
| `quire_navigation(menu)` | One of the site's [menus](#menus): the theme's main menu without a name, or one it declares, e.g. `quire_navigation('footer')`. Each `item.title`, `item.url`, `item.content` (the item it goes to, in the page's language, or null), `item.current` (`'page'`, `'section'` when the page shown is below it or under one of its `children`, or false), `item.children` (the links under it) and `item.external` (it leaves the site). Read once per request |
| `quire_history(item)` | A published item's public history, newest first: each `change.kind` (`update` or `correction`, `change.isCorrection()`), `change.note` (what its author told readers) and `change.publishedAt`. Only what was published with a note for readers, never the editors' own revision messages; add the item's own "Published" date as its first entry. Show "Corrected …" in the byline from the latest correction |
| `quire_headings(item)` | The item's sections for an "On this page" list: each heading (h2 to h4) of its text with `id`, `text` and `level`, read from the very HTML `quire_body()` prints |
| `quire_latest(limit)` | The latest published items of the listable types, from a cache dropped when an item is published, changed or trashed: for pages bots hit most, such as "page not found" |
| `quire_loads_only_from_this_site()` | Whether the page loads nothing from other sites, decided by the very Content-Security-Policy Quire sends (enforced, no other hosts, schemes or report endpoints), the page's head (no cross-site `preconnect` and the like) and the active theme's templates (no address of another site): for a sentence such as "This site loads nothing from other companies", which then can't drift from what browsers do. A proxy that replaces Quire's header isn't covered |
| `quire_setup_steps()` | The site's setup steps the person looking may take, while some aren't done (`{steps, done}`, each step's `title`, `text`, `done`, `url`, `action`), or null for visitors and once all are: for an empty home page that helps its owner start. The same list as the admin's home page. A page that shows them is the viewer's alone: private, never stored |
| `message|quire_trans(parameters, domain)` | A theme's visible text, translated, and marked as English where the site's language has no translation of it (see [languages](#languages)) |
| `message|quire_trans_html(parameters, domain)` | A translated message with HTML in its parameters (see [languages](#languages)) |
| `quire_file(item, field)` | With [`quire/media`](media.md#in-templates): the file of an item's field (`url`, `name`, `type`, `size`, `width`, `height`, `alt`), or null. `url` is null for a private file the visitor may not have |
| `quire_type_label(type, plural = false)` | A content type's name in the page's language, e.g. "Posts" |
| `quire_type_phrase(type, phrase, parameters)` | A sentence that names the type, worded whole: `'new'`, `'all'`, `'count'` (with `{count: n}`), `'search'`, `'empty'` |
| `quire_role_label(name)`, `quire_setting_label(definition)` | A role's or setting's name in the page's language |

## Menus

A theme declares the menus it draws in its `composer.json` (`extra.quire.theme.menus`, see [writing a theme](#writing-a-theme)); a child theme that declares none draws its parent's. The default theme draws two: `header`, its main menu, two levels deep, and `footer`.

Site owners edit them in the admin (Site › Navigation menu, see [admin](admin.md#managing-the-site)), and publish them when they're ready. Until a menu is published it shows the visible top-level pages in their order, as a theme without menus does; a menu published empty stays empty. Each menu is stored by its name, not the theme's, so another theme that draws a menu of the same name shows it, and switching to a theme that doesn't keeps it ("quire:theme:use" says which).

```twig
<nav aria-label="{{ 'Main'|quire_trans({}, domain) }}"><ul>
    {% for item in quire_navigation() %}
        <li><a href="{{ item.url }}"{% if item.current %} aria-current="{{ item.current == 'page' ? 'page' : 'true' }}"{% endif %}>{{ item.title }}</a>
        {% if item.children|length > 0 %}<ul>{% for child in item.children %}<li><a href="{{ child.url }}">{{ child.title }}</a></li>{% endfor %}</ul>{% endif %}
        </li>
    {% endfor %}
</ul></nav>
```

A menu's entries go to an item (it follows the item's renames and moves, and shows its translation in the page's language when visitors can see one), a content type's list, or a link. What visitors can't see isn't shown: an entry whose item is a draft, in the trash, deleted or without a page of its own, or whose list is gone, makes way for the entries under it. A name the theme doesn't declare gives an empty menu, and logs a warning.

From the console, `quire:navigation:show` lists the menus and prints one as JSON, and `quire:navigation:publish header --file=header.json` publishes one (`--draft` the draft edited in the admin, `--default` the top-level pages again). Publishing is recorded in the [audit log](audit.md), and undone from the admin's Activity page. Where a menu's items come from is `Quire\Theme\Navigation\NavigationProviderInterface`: an extension can decorate it, as Quire's stored menus decorate the top-level pages.

## Class names

Every class Quire puts on a site's pages has a namespace, so a theme's own `.form` or `.table` never meets Quire's: the default theme's own classes start with `qd-`, core's with `quire-`, and an extension's with its id (`quire-search`, `quire-search__results`), except two blocks extensions printed before this rule, `quire-form` and `quire-download` (quire/forms) and `quire-consent` (quire/privacy). Core never uses a name that starts with an extension's id. `skip-link` and `visually-hidden` are shared by every design. A test holds every package to this.

The classes core and extensions print are a public API: they're renamed only in a release that says so.

| Class | Printed on | Meaning |
|---|---|---|
| `quire-heading-row`, `quire-heading-anchor` | `div` around a heading, its `a` | A heading in an item's text and the link to it |
| `quire-footnote`, `quire-footnote-back` | `span`, `a` | A footnote set beside its reference, and its link back |
| `quire-table` | `div` around a `table` | A table a keyboard can scroll (also quire/privacy's list of services) |
| `quire-task-text` | `span` | A task list item's text |
| `quire-ext-image`, `__icon`, `__alt`, `__why` | `figure` or `span` | An image from another site, shown as a link |
| `quire-notice` | `p` | A message on an account page, or the preview notice of a theme that keeps core's template |
| `quire-sign-in`, `quire-account` | `section` | The sign-in page; every account page |
| `quire-account-form`, `-field`, `-check`, `-error`, `-hint`, `-ok`, `-summary` | `form`, `p`, `span` | The account pages' form, its fields and messages |
| `quire-account-password`, `-password-toggle` | `span`, `button` | A password field and its show-password button |
| `quire-account-intro`, `-links`, `-actions`, `-action`, `-action--main`, `-email` | `p`, `div`, `a`, `span` | An account page's intro, links, actions and the address it's about |
| `quire-sign-in-options` | `div` | Other ways to sign in, from extensions |
| `quire-consent`, `quire-consent-dialog`, `quire-consent-embed` (and their `__`/`--` parts) | banner, dialog, placeholder | quire/privacy: see [privacy](privacy.md) |
| `quire-privacy-services` | `div` | quire/privacy's list of services in a page's text |
| `quire-form`, `quire-download` (and their parts) | forms, download page | quire/forms, also quire/newsletter's sign-up |

### Renamed in 0.7

Before 0.7 these classes had no namespace. A theme that styles or selects them renames them; there are no aliases.

| Before | From 0.7 |
|---|---|
| `heading-row`, `heading-anchor` | `quire-heading-row`, `quire-heading-anchor` |
| `footnote`, `footnote-back` | `quire-footnote`, `quire-footnote-back` |
| `table` (the renderer's and quire/privacy's wrapper) | `quire-table` |
| `task-text` | `quire-task-text` |
| `ext-image`, `ext-image__icon`, `ext-image__alt`, `ext-image__why` | `quire-ext-image`, `quire-ext-image__icon`, `quire-ext-image__alt`, `quire-ext-image__why` |
| `sign-in account` (the account pages' section) | `quire-sign-in quire-account` |
| `sign-in-options` | `quire-sign-in-options` |
| `form` (on the account pages) | `quire-account-form` |
| `form-field`, `form-check`, `form-error`, `form-hint`, `form-ok`, `form-summary`, `form-password` | `quire-account-field`, `quire-account-check`, `quire-account-error`, `quire-account-hint`, `quire-account-ok`, `quire-account-summary`, `quire-account-password` |
| `password-toggle` | `quire-account-password-toggle` |
| `account-intro`, `account-links`, `account-actions`, `account-action`, `account-action--main` | `quire-account-intro`, `quire-account-links`, `quire-account-actions`, `quire-account-action`, `quire-account-action--main` |
| `email` (the address on the account pages) | `quire-account-email` |
| `notice` | `quire-notice` |
| `consent`, `consent--bar`, `consent--corner`, `consent__…` | `quire-consent`, `quire-consent--bar`, `quire-consent--corner`, `quire-consent__…` |
| `consent-dialog`, `consent-dialog__…` | `quire-consent-dialog`, `quire-consent-dialog__…` |
| `consent-embed`, `consent-embed__…` | `quire-consent-embed`, `quire-consent-embed__…` |
| `icon-close` (the dialog's close icon) | `quire-consent__close-icon` |
| `consent-shown` (on `<html>` while the banner shows, from quire/privacy's script) | `quire-consent-shown` |
| `privacy-services` | `quire-privacy-services` |

The `data-consent-*` attributes, the ids and `window.quire.consent` are unchanged.

The default theme no longer styles these classes, which nothing in Quire prints; a child theme that used them in its own markup styles them itself: `alert`, `alert--ok`, `article-cover`, `auth-links`, `avatar`, `brand-block`, `change`, `change-summary`, `check`, `chip`, `day`, `dot`, `edition-meta`, `err`, `field`, `from`, `ghost`, `ghosts`, `hint`, `icon`, `intro`, `is-empty`, `is-long`, `is-next`, `is-now`, `is-past`, `legend`, `line`, `loads-nothing`, `mail-chip`, `owner-tag`, `plate` (with `__label`, `__score`), `pw` (with `__toggle`), `quiet`, `ref-line`, `row-covers`, `sample-del`, `sample-ins`, `sep`, `shape-data`, `short`, `slot-box`, `soon`, `state`, `stories`, `story`, `suggest`, `suggest-title`, `sw-blue`, `sw-green`, `sw-orange`, `sw-purple`, `sw-red`, `swatch`, `swatches`, `thread` (with `__head`, `__legend`), `title-change`, `upcoming-note`, `w2`, `what`, `who`, and the consent banner's `consent-embed__kind` and `consent__saved`.

## What the renderer prints

An item's text (`quire_body(item)`) comes from Quire's renderer, the same for every theme. A theme styles what it prints, and decides nothing from the words: these classes, roles and attributes are the contract.

- **Headings** get an id prefixed with `h-` (`<h2 id="h-how-it-works">`), so they never meet a theme's own ids, and a link beside them: `<div class="quire-heading-row"><h2 id="h-…">…</h2><a class="quire-heading-anchor" href="#h-…" aria-label="Link to the section “…”">#</a></div>`. The link is outside the heading, so the heading's name stays its own.
- **Footnotes** (`text[^1]` with `[^1]: the note`) are set right after their first reference, not in a list at the end: `<sup><a href="#fn-1" aria-label="Note 1" id="fnref-1">1</a></sup><span class="quire-footnote" id="fn-1" role="note"><b><span class="visually-hidden">Note </span>1</b> the note</span>`. Put `.footnote` in the margin on wide screens and leave it in place on narrow ones; define `.visually-hidden`. Only editors' text has footnotes, never visitors' comments.
- **Tables** are in `<div class="quire-table" role="region" tabindex="0">`, named by the heading before them (`aria-labelledby`) or "Table N", so a wide one scrolls by keyboard. They keep their roles (`table`, `rowgroup`, `row`, `columnheader`, `rowheader`, `cell`) when CSS changes their display. Every cell has `data-label`, its column's header, for a label-above-value layout; the first cell of a body row is a row header (`<th scope="row">`); a column's cells, header included, say what it holds with `data-kind`: `num` (numbers: "4,200", "−3", "12%") or `pair` (pairs of numbers: "2–1"), and nothing for text or mixed columns; the table has `data-columns`. These kinds are the contract: a new one comes only with a Quire release that says so. Choose a layout with a container query and these attributes, e.g. `table:has(td[data-kind="pair"])` for results.
- **Task lists** (`- [x] Done`) are a state, not controls: each box is disabled and named by its state ("Done", "Still to come"), and its item has `data-task="done"` or `"open"` and the state's words, in the item's language, in `data-state` (write them with `content: attr(data-state) / ""`, so screen readers don't hear them twice; as an attribute they never reach feeds or excerpts). What follows the box, up to a list of sub-tasks, is one `<span class="quire-task-text">`, so a layout can treat the item's text as one cell however much it holds: a link, a note read in place.
- **Code blocks** are `<pre role="region" tabindex="0" aria-label="Code 2: php">`, numbered in page order like tables, so no two share a name.
- **Images from other sites that the page's security policy blocks** are a link, not a broken picture: `<figure class="quire-ext-image">` (an image alone in its paragraph) or `<span class="quire-ext-image">` (in text), with `.quire-ext-image__icon`, `.quire-ext-image__alt` (its description), `.quire-ext-image__why` and a link to the image. The editor's checks warn about them; copying the image into the site shows it.

Its texts ("Note 1", "Link to the section …") are in the item's own language. HTML an author writes goes through the sanitiser first, and none of this can come from it: the author's `role` attributes are dropped, and the author's own ids get a namespace, `u-…` (with their `#…` links), so no id an author writes can be a heading's, a footnote's, the theme's or one a script looks up.

## The page bar

The bars only their viewer sees (previewing a theme, seeing the site as someone else) come from core, above the theme's page. A theme gives them its look with these CSS custom properties, set on `:root` or `body`; each has core's value when the theme sets none. They're a contract, versioned like the rest of the template API:

| Property | Core's value |
|---|---|
| `--quire-bar-background` | `#1d1a24` |
| `--quire-bar-color` | `#fff` |
| `--quire-bar-button-background` | `#f0b04a` |
| `--quire-bar-button-color` | `#1d1a24` |
| `--quire-bar-font` | `600 15px/1.4 system-ui, sans-serif` |
| `--quire-bar-radius` | `999px` |

Keep the contrast of text and button at 4.5:1 at least.

## Theme settings

A theme declares its settings, such as colours or toggles, in its `extend.php`. Their keys start with `theme.`, the theme's ID and a dot:

```php
return [
    new Extend\Settings()
        ->define('theme.acme-dark.accent', 'string', '#7c3aed', label: 'Accent colour', widget: 'color')
        ->define('theme.acme-dark.show_dates', 'bool', true, label: 'Show dates on posts'),
];
```

Site admins change them like other settings (`quire:settings:set theme.acme-dark.accent "#0ea5e9"`), and templates read them without the prefix:

```twig
<style>:root { --accent: {{ theme.settings.accent }}; }</style>
{% if theme.settings.show_dates %}…{% endif %}
```

`theme.settings` includes the settings of the themes the active theme inherits from. When a child theme declares a setting with the same name as its parent's, the child's wins.

## Assets

A theme's `assets/` directory holds its stylesheets, scripts, images and fonts. They're handled by Symfony's AssetMapper, with no Node.js and no build step: every file gets a version in its URL (`/assets/acme-dark/style-3f2a1b.css`), so browsers cache it for good and fetch it again only when it changes.

Files are available as `<theme-id>/<path>`, and as `theme/<path>` for the active theme: that's the active theme's file, or its parent's when it doesn't have one. So a child theme replaces a file of its parent by having one at the same path, just like templates.

A child theme's stylesheets load after its parent's, so its rules build on the parent's look. A theme with a design of its own, which only wants its parent's templates, sets `"parent_stylesheets": false` in `extra.quire.theme`: then its parents' stylesheets don't load at all, and it doesn't have to undo their rules one by one. Their templates' class names stay, with nothing styling them but the theme's own stylesheet. So it must style what those templates print for every page, at least:

- `[hidden]`, e.g. `[hidden] { display: none !important; }`: without it, elements that should be hidden show;
- `.visually-hidden`: text for screen readers only, which would otherwise show;
- `.skip-link`: the default layout's "Skip to content", which should show only while it has keyboard focus.

It also needs a [card](#where-templates-come-from) of its own (`content/_card.html.twig`), or rules for the one it inherits: the site's lists show items with it, and so does the admin's preview of where an item will appear.

`quire:theme:lint` warns when a theme that leaves out its parents' stylesheets has no rule for one of them, or shows its parent's card without styling it. It should also replace the layout's `fonts` block, which otherwise preloads its parent's fonts for nothing.

Add the stylesheets and scripts every page needs in the theme's `extend.php`:

```php
return [
    new Extend\Assets()
        ->stylesheet('theme/style.css')
        ->script('theme/menu.js'),
];
```

They're added to the [`head` slot](#slots), so the layout only has to render it. Link other files with `quire_asset()`:

```twig
<img src="{{ quire_asset('theme/logo.svg') }}" alt="{{ site.title }}">
```

A stylesheet can refer to its neighbors with relative URLs (`url('fonts/inter.woff2')`), and a script can import its neighbors with relative paths (`import './menu-toggle.js'`); AssetMapper versions those too. `quire_asset()` raises an error for a file that doesn't exist, rather than linking to nothing.

A theme's scripts import npm packages by name when it lists them in `extra.quire.importmap` of its `composer.json`, e.g. `{"@hotwired/stimulus": "3.2.2"}`: sites download them, so don't copy libraries into `assets/`. See [JavaScript packages](extensions.md#javascript-packages).

The site has its own `assets/` directory and `importmap.php`, loaded on every page after the theme's: put site-specific styles in `assets/styles/app.css`, and add JavaScript packages with `bin/console importmap:require <package>`.

Themes that want Sass, Tailwind or a bundler can use Symfony's `symfonycasts/tailwind-bundle`, `symfonycasts/sass-bundle` or `pentatrion/vite-bundle` and ship the built files in `assets/`; Quire neither requires nor prevents them.

## Content-Security-Policy

The site's pages get a Content-Security-Policy from Quire, which lets them load scripts, styles, images and fonts from the site itself, and run no inline code. So a theme keeps its code in files:

- scripts in `assets/`, added with `Extend\Assets`, never `<script>` with code inside, `onclick=` and the like, or `javascript:` links;
- styles in its stylesheet, with classes, never `<style>` elements or `style` attributes;
- fonts and images in `assets/` too, rather than from a font service or another site.

Emails (`templates/email/`) aren't pages: mail clients apply no such policy and ignore most stylesheets, so style them inline, and the policy's checks leave them out.

Structured data (`<script type="application/ld+json">`) isn't code, and the importmap Quire prints is allowed by its hash. `quire:theme:lint` warns about each line the policy would block, and about each URL of another site a template loads that the policy doesn't allow. What else a site may load, and how to try a policy out first, is in [security.md](security.md).

A service of another company that visitors are asked about (fonts from a font service, analytics, a video player) is declared through `quire/privacy` and loaded by the service's script, which runs once the visitor allows it: never by a URL in a template, which would load before they're asked. The site refuses to build with such a template (a theme switch rolls back and says why, a deploy fails), and `quire:theme:lint` names the line. See [Declaring a service](privacy.md#declaring-a-service).

## Previews

Users who may preview unpublished items (see [permissions](permissions.md#abilities-of-content)) see them at their URL. The content template then gets `preview` set to true. A theme's own `content/single.html.twig` should say so on the page, as the default theme does with a `.quire-notice`, so nobody mistakes a draft for what visitors see.

## The sign-in page

Quire's sign-in page, `security/login.html.twig`, extends the theme's `layout.html.twig`, so it looks like the rest of the site; style it with the classes it uses (`quire-sign-in`, `quire-account-form`, `quire-account-field`, `quire-account-check`, `quire-account-error`), or replace it with a `templates/security/login.html.twig` of the theme. A replacement keeps:

- the form posting `_username`, `_password`, `_remember_me` and `_csrf_token` (`csrf_token('authenticate')`) to `path('quire_login')`, and `_target_path` when `target_path` is set;
- the error, `error.messageKey|trans(error.messageData, 'security')`;
- the slot `auth.login_options`, with `{ target_path }`, where extensions add other ways to sign in, e.g. "Continue with Google".

The variables are listed at the top of Quire's template.

**Showing a password.** The password fields of the sign-in, register and new-password pages have a "Show" button beside them, `security/_password_toggle.html.twig`, revealed by `quire/show-password.js` (a file of the site, loaded by the page, not an inline script). Without JavaScript it stays hidden, and the field is a plain password field. It says whether the password shows with `aria-pressed`, and the field is a password field again before its form is sent. Style it with `.quire-account-password-toggle`, and keep `[hidden]` hidden (`[hidden] { display: none !important; }`): a `button` rule that sets `display` would otherwise show it without its script; a replacement page keeps the button (`data-quire-password-toggle`, `aria-controls` naming the field, `type="button"`) and the script. After a failed sign-in, both fields carry `aria-invalid="true"` and point to the error.

Each account page puts everything it shows in the block `account`, with `account_heading` (its heading and intro, `.quire-account-intro`) inside: a theme frames the block and keeps all of it, the form, its checks and the show-password script, as the default theme does with its card (`{% block content %}…{{ block('account') }}…{% endblock %}` in a template that extends `@Quire/security/login.html.twig`). Other classes the pages print: `.quire-account-password` (a password field with its Show), `.quire-account-summary` (the fields to fix, each a link), `.quire-account-ok`, `.quire-account-links`, `.quire-account-actions` with `.quire-account-action` and `.quire-account-action--main`, and `.email` (an address or username in a sentence).

The account pages work the same way, with the same classes plus `quire-account-hint`, and can be replaced the same way: `security/register.html.twig`, `forgot_password.html.twig`, `reset_password.html.twig`, `resend_verification.html.twig`, `check_inbox.html.twig` and `link_expired.html.twig`. Each form posts its `_csrf_token` (`csrf_token('register')`, `'forgot_password'`, `'reset_password'`, `'resend_verification'`) and its fields, as Quire's templates show. So do the emails (see [Emails](#emails)).

## Languages

Quire's pages are in the site's language (`site.locale`), and an item's page in the item's own language when it's a translation. Write the theme's texts in English in the templates and translate them with Symfony's translator, in a domain named after the theme:

```twig
<a class="skip-link" href="#content">{{ 'Skip to content'|trans({}, 'acme-dark') }}</a>
{{ 'Page {page} of {count}'|trans({ page: 2, count: 5 }, 'acme-dark') }}
```

**Print a theme's visible texts with `quire_trans`.** It translates like `trans`, and when the site's language has no translation of a text, the English one it falls back to comes isolated and marked, `<bdi lang="en">…</bdi>`: screen readers read it as English, and on a right-to-left site its punctuation stays where English puts it. Write a line with a value in it as one message with a placeholder (`'Runs on {quire}'`), never as pieces side by side, which a right-to-left row would swap. In attributes and `<title>`, which can't hold markup, use `trans`.

**A translation is text, never HTML.** Print it with `|trans`, which Twig escapes. When a message needs HTML in a value (a `<time>`, a link), give that value as HTML the code made, a `Markup` (e.g. from `quire_admin_when` in the admin), and print the message with `quire_trans_html`: the translation is escaped, and only those values go in as they are.

```twig
{{ 'Updated {when}'|quire_trans_html({when: when_markup}, 'acme-dark') }}
```

Never `|trans(…)|raw`: a translation someone wrote carelessly, or on purpose, would then be markup and script on every page that shows it. A test refuses it in Quire's own templates.

The translations go in the theme's `translations/` directory, in ICU MessageFormat, one file per language: `acme-dark+intl-icu.en.yaml` (the English texts as they are, which other languages fall back to) and e.g. `acme-dark+intl-icu.de.yaml`. Extensions do the same with their ID as the domain. When several have the same text, the active theme's translation wins over its parent's, and the site's own `translations/` win over all of them, so a site can change any wording.

Set `<html dir="{{ site.direction }}">` and use logical CSS properties (`margin-inline-start` rather than `margin-left`), and the theme works for right-to-left languages too.

## SEO

`quire_head()` in the layout's `<head>` prints what search engines and social networks read: the description (the item's excerpt, or the site description), the canonical URL, Open Graph and Twitter tags, and structured data (JSON-LD), a `BlogPosting` for posts and a `WebSite` for the homepage. Extensions add tags of their own with a head contributor ([`Extend\Head`](extensions.md#extendhead)), and change these by listening to `Quire\Theme\Event\SeoTagsBuilding`:

```php
#[AsEventListener]
public function __invoke(SeoTagsBuilding $event): void
{
    $event->tags->imageUrl ??= $this->covers->url($event->content);
    $event->tags->meta['robots'] = 'max-image-preview:large';
}
```

A layout prints the page's `<title>` itself (the `title` block) and leaves the other tags to `quire_head()`: a description or canonical link written by hand would be on the page twice, and `quire:theme:lint` warns about it. Tags `quire_head()` prints only when something sets them, like `robots` or `og:image`, would be there twice on those pages: set them in a `SeoTagsBuilding` listener, as above (e.g. `noindex` on error pages, whose context has `status_code`).

Pages without an image of their own share the site's: the setting `site.share_image`, a URL or a path on the site (1200 × 630 pixels works everywhere).

To show how an item will look in search results and when shared before it's published, e.g. in an admin interface, `Quire\Theme\ContentPreviews` gives its tags without a page (`seo()`), and its card as the theme draws it, alone (`card()`), or as a page of its own with the theme's stylesheets and no scripts, for a sandboxed iframe (`cardDocument()`).

## Emails

Every email the site sends, core's and extensions', is wrapped in two layouts a theme or site can replace in its `templates/`, so restyling them restyles every email ([mail](mail.md)):

| Layout | Blocks | What it is |
|--------|--------|------------|
| `email/layout.html.twig` | `body` | The HTML part: a full HTML document around the email's body. Quire's is a white card with the site's title. Style it inline: email clients ignore most CSS, and the [Content-Security-Policy](#content-security-policy) doesn't apply to emails. |
| `email/layout.txt.twig` | `body`, `signature` | The text part: the body, a blank line, then the signature (the site's title). Text isn't escaped. |

Both get these variables, which no email's own variables can replace:

| Variable | What it holds |
|----------|---------------|
| `site` | The site, as in pages: `site.title`, `site.locale`, `site.direction`, … |
| `email` | The email: `email.subject`, and its recipients and sender (Symfony's `WrappedTemplatedEmail`). |
| `recipient` | `{address, name}` of who it's for. |

An email's own templates are `email/<name>.html.twig` and `.txt.twig` for core's (`password_reset`, `verify_email`, `account_exists`, `invitation`, `password_change`, `email_changed`, `strict_grant`, `mail_test`), and `templates/extensions/<namespace>/…` for an extension's, overridden like any of its templates ([changing an extension's templates](#changing-an-extensions-templates)). Each extends its layout and fills `body`. A replacement keeps the links the original prints, e.g. `url` in a password reset.

## Error pages

A theme's `error404.html.twig` that fails (a query, a template error) gives a plain "Page not found" with status 404, never a 500, and the failure is logged. List posts there with `quire_latest()`, which is cached, and render the `error404.suggestions` slot only when it's filled (`quire_slot_filled`): an SEO extension puts the pages the visitor may have meant there, as links.

A theme provides the pages for errors in `templates/bundles/TwigBundle/Exception/`: `error404.html.twig` for addresses where nothing is published, `error.html.twig` for everything else, as in any Symfony application. They're shown in production; development shows the error itself. The default theme has both. A child theme's error pages win over its parent's, and those it doesn't have come from its parent.

## Content without a page

Since 0.7, an item can have no page of its own (see [content](content.md#content-without-a-page)), and `quire_url(item)` is null for it. Link it only when it has a URL, and name it without a link otherwise:

```twig
{% set url = quire_url(item) %}
{% if url %}<a href="{{ url }}">{{ item.title }}</a>{% else %}{{ item.title }}{% endif %}
```

Printed as it is, a null URL makes `href=""`, a link back to the page it's on; `quire:theme:lint` warns about it. The default theme names such items in lists, sections and breadcrumbs without a link (`.qd-unlinked` in a section's map), and leaves out "Read the story" for them.

## Checking a theme

```bash
bin/console quire:theme:lint             # the site's theme
bin/console quire:theme:lint acme-dark   # any installed theme
```

It checks, without rendering a page, the templates the site would use with the theme: the theme's, its parents' where it has none, and Quire's built-in ones where neither has one. It reports templates that don't compile (including functions nothing provides, e.g. of an extension that isn't enabled), standard slots no template renders, files linked with `quire_asset()` that don't exist, cards that use the request, and a screenshot that's missing or not an image; it warns when no template calls `quire_head()`, when a template still uses its old name `quire_seo()`, when a template writes by hand a tag `quire_head()` prints (a description, canonical link, robots, Open Graph or Twitter tag), when a template has code the site's [Content-Security-Policy](#content-security-policy) blocks (an inline script or `<style>`, a `style` or `on…=` attribute, a `javascript:` link; emails' templates aren't checked for these), when a template loads a URL of another site the policy doesn't allow, when a link prints `quire_url()` without checking it (it's null for [an item without a page](#content-without-a-page); a check on the same line is seen, one on an earlier line isn't), when a list stops at 10 without saying so (`quire_content(…)…get()`, or a `{% for %}` over `quire_content(…)`, with none of `limit()`, `paginate()`, `page()`, `first()`, `count()` or `countBy()`: templates read 10 items unless told otherwise; a query kept in a variable and listed later isn't followed), and when the theme has no screenshot or one of another size. With `quire/privacy`, it also reports a template that loads a service visitors are asked about directly, and a theme's own cookie banner that doesn't keep the choice fair (see [privacy.md](privacy.md#theming)). It exits with an error code when something is wrong, so it can run in CI.

The admin's themes page shows what it finds for the theme in use.

It reads templates as they're written: a URL made in Twig (`{{ … }}`, `asset()`, a variable) isn't seen, so a clean run isn't proof of everything a page loads.

Extensions add checks of their own with a service implementing `Quire\Theme\ThemeCheckInterface`: it's given every template the site would use with the theme, by name and file, and returns `ThemeProblem::warning()` or `ThemeProblem::error()` for what it finds. `Quire\Theme\TemplateUrls::find()` lists the URLs a template loads from other sites, with the directive of the policy that decides about each.

The theme generated by `quire:make:theme` runs it in its own tests.

### Accessibility

The default theme is checked with [axe-core](https://github.com/dequelabs/axe-core) against WCAG 2.2 A and AA, in light and dark mode and at desktop and phone widths, in Quire's CI. Check your own theme the same way: with the site running, run the script in `tests/Accessibility/` in the Playwright image, passing the site's address and the pages to check:

```bash
playwright=$(sed -n 's/.*"playwright": "\([^"]*\)".*/\1/p' tests/Accessibility/package.json)
docker run --rm --network host -v "$PWD/tests/Accessibility:/work" -w /work "mcr.microsoft.com/playwright:v${playwright}-noble" \
    sh -c 'npm ci && node check.mjs https://quire.localhost / /blog/hello-world /about'
```

The image's version has to be the one of the `playwright` package in `tests/Accessibility/package.json`, because the package only works with its own browsers; the first line reads it from there.

Automated checks find only some accessibility problems: also use the site with the keyboard alone and with a screen reader.
