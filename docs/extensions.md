# Extensions

Almost everything in Quire beyond the core engine is an extension: the admin panel, single sign-on, comments, reviews. Extensions are Composer packages, so you install them like any other PHP dependency, then enable them.

> Extensions are full PHP code with the same access as Quire itself. Only install extensions you trust.

## Managing extensions

### List extensions

```bash
bin/console quire:extension:list
```

```
 --------------- ------------- -------------- --------------- --------- ----------- ---------------
  ID              Status        Title          Package         Version   Type        Requires
 --------------- ------------- -------------- --------------- --------- ----------- ---------------
  acme-comments   enabled (1)   Comments       acme/comments   1.0.0     Extension
  acme-reviews    enabled (2)   Star reviews   acme/reviews    1.0.0     Extension   acme-comments
  acme-seo        disabled      Seo            acme/seo        2.1.0     Extension
 --------------- ------------- -------------- --------------- --------- ----------- ---------------
```

| Status | Meaning |
|--------|---------|
| `enabled (n)` | Runs. `n` is its position in the boot order: extensions load after the extensions they depend on. |
| `disabled` | Installed, but not enabled |
| `broken` | Enabled, but can't run, for example because an extension it requires isn't enabled. The reason is printed below the table. The rest of the site keeps working. |
| `missing` | Enabled, but its package is no longer installed |

Add `--format=json` for output that scripts can read.

### Enable extensions

```bash
bin/console quire:extension:enable acme-reviews
```

Admins can also enable and disable extensions in the admin interface, under "Site" → "Extensions" (see [admin](admin.md#managing-the-site)).

If the extension requires other extensions that aren't enabled yet, Quire lists them and asks before enabling them too. Pass `--no-interaction` to skip the question, or `--dry-run` to see what would change without changing anything.

You can enable several extensions at once: `bin/console quire:extension:enable acme-reviews acme-seo`.

Enabling rebuilds the application and runs the extensions' database migrations. If that fails, for example because a migration has an error, the extensions are disabled again and the error is shown.

### Disable extensions

```bash
bin/console quire:extension:disable acme-seo
```

Disabling keeps the extension's data, so enabling it again restores it as it was.

An extension can't be disabled while another enabled extension requires it. Disable both together instead:

```bash
bin/console quire:extension:disable acme-comments acme-reviews
```

### Extensions the site requires

When the site's own `extend.php` uses what an extension provides (a field of its type, say `quire-media.file`), the site needs that extension from its first start. List it in the site's `composer.json`, as extensions list theirs:

```json
"extra": {
    "quire": {
        "requires": ["quire-media"]
    }
}
```

The listed extensions, and those they require in turn, are then always enabled: on a fresh install before anything is in the database, when the application is built without a database (a Docker image), and in the admin. Their migrations run with Quire's (`quire:migrations:migrate`, at installation and on every deploy), also when you add an ID to the list later; when one fails, the install or deploy fails, since nothing would disable the extension again. An extension that's listed but not installed stops the build, naming it: install the package, or remove the ID.

They can't be disabled, nor can an extension they require: `quire:extension:disable` refuses with exit code 4, and the admin shows "Required by the site" instead of Disable. `quire:about --format=json` marks each extension `required_by_site`. To disable one, remove it from the list and deploy first; it stays enabled, now as an ordinary extension you can disable.

While a field of an extension's type is used by a site that doesn't require it, the error names the extension to add.

### Uninstalling an extension

Disable it first, then remove the package:

```bash
bin/console quire:extension:disable acme-seo
composer remove acme/seo
```

This keeps the extension's data in the database, in case you install it again. To delete the data for good, disable it with `--purge` before removing the package:

```bash
bin/console quire:extension:disable acme-seo --purge
composer remove acme/seo
```

`--purge` lets the extension clean up after itself, rolls back its database migrations (dropping its tables) and deletes its settings. It can't be undone, so back up the database first if you might need the data. You'll be asked to confirm; in scripts and other places without a terminal, add `--force`.

Only extensions that are currently running can be purged, because their migrations must be loaded to roll them back.

If you remove a package that's still enabled, it shows up as `missing` in the list. Quire keeps running without it. Disable it to clear the warning.

### Pinning extensions in production

By default, the enabled extensions are stored in the database, so they can be changed while the site runs. For production images that should never change at runtime, fix the list in `config/packages/quire.yaml` instead:

```yaml
quire:
    extensions:
        pinned: true
        enabled: [acme-comments, acme-reviews]
```

With `pinned: true`, the enable and disable commands refuse to make changes. The list is the whole set: the extensions the site requires ([above](#extensions-the-site-requires)) must be in it, or the build fails naming those that aren't; they aren't added silently. To change the enabled extensions, edit the list and deploy again. The site's theme is then pinned too, with `theme:` next to `enabled:` (see [themes](themes.md#pinning-the-theme-in-production)).

While the site is pinned, every time its migrations run (`quire:migrations:migrate`, on each start of its container and at installation) Quire records the pinned extensions and theme in the database. Nothing uses that record while it stays pinned.

A pinned application is built without the database, so without content types made in the admin. While a pinned site has some, `quire:about` shows an error and exits with a failure (in JSON, the report's `errors` list it); the site keeps serving its other pages, and `/_quire/health` stays healthy. Stop pinning, or move them into the site's code.

### Stop pinning

To manage the extensions and the theme in the admin again, remove `pinned`, `enabled` and `theme` from the configuration and deploy. The site keeps what it ran pinned: the first time its migrations run unpinned, Quire enables the extensions it recorded (with those they require), disables any others, makes the recorded theme the site's theme, and rebuilds the site. It does this the way the admin would, so the changes are checked and in the audit log, and it does it once: from then on, the database decides.

- **Run Quire 0.3.1 or later, pinned, at least once before you unpin**, so there's a record. A site that was installed pinned and unpinned on an earlier version has none: it comes up with no extension enabled, not even the admin, and on the default theme. `quire:about` warns about that; enable the extensions with `bin/console quire:extension:enable` and choose the theme with `bin/console quire:theme:use`.
- When something recorded can't be carried over (an extension that's no longer installed is skipped and named; a theme that can't be used leaves the site on its current theme, and says why), the migrate command says so. When an extension can't be enabled, it fails and changes nothing, so the deploy fails rather than leaving the site half done.
- Settings set by environment variables (`QUIRE_SETTING__…`) aren't part of pinning, and stay where they are: while one is set, the admin and `quire:settings:set` refuse to change that setting. To hand one to the admin, remove the variable, deploy, and set the value again in the admin or with `bin/console quire:settings:set`; in between, the setting has its default.

## Writing an extension

Classes and interfaces marked `@api` are covered by semantic versioning: what you call on them keeps working within a release line. Their constructors aren't: get Quire's services injected, as the examples here do, rather than creating them with `new`, and a service that needs something more keeps working.

### Quick start

```bash
bin/console quire:make:extension acme/reviews
```

This creates a working extension in `extensions/reviews/`, installs it with Composer and enables it. The extension has:

- a page at `/reviews`: a route, a controller and a Twig template;
- a setting, `acme-reviews.greeting`, shown on that page;
- a database migration creating a table the page reads from;
- passing tests, using [`quire/testing`](#testing-your-extension).

Open `/reviews`, then change the files to build your feature. Run the extension's tests with `vendor/bin/phpunit -c extensions/reviews`.

| Option | Purpose |
|--------|---------|
| `--title "Product Reviews"` | Human-readable name, instead of one derived from the package name |
| `--dir path/to/dir` | Create the extension somewhere else, e.g. for its own repository |
| `--no-install` | Only create the files |

Extensions in `extensions/` are installed through a Composer path repository, so changes to their files apply immediately. To publish one later, move its directory into its own repository: the generated files work there as they are.

### How an extension is structured

An extension is a Composer package with the type `quire-extension`. Themes use `quire-theme`.

```json
{
    "name": "acme/reviews",
    "type": "quire-extension",
    "description": "Star ratings and reviews for any content.",
    "require": {
        "quire/core": "^0.7"
    },
    "extra": {
        "quire": {
            "title": "Reviews",
            "requires": ["acme-comments"],
            "optional": ["acme-seo"]
        }
    }
}
```

### The `extra.quire` manifest

Every key is optional.

| Key | Default | Description |
|-----|---------|-------------|
| `id` | Derived from the package name: `acme/reviews` → `acme-reviews` | Stable identifier, used in commands and by other extensions. Lowercase letters, digits and single hyphens only. Don't change it after release. |
| `title` | Derived from the package name: `acme/quire-reviews` → `Reviews` | Human-readable name |
| `description` | The package's Composer `description` | One-sentence summary |
| `category` | none | Grouping for admin interfaces, e.g. `content` |
| `icon` | none | Icon name for admin interfaces, e.g. `star` |
| `requires` | `[]` | IDs of extensions that must be enabled for this one to run. They're enabled automatically, after confirmation. |
| `optional` | `[]` | IDs of extensions that, when enabled, load before this one. Use it when your extension integrates with another but works without it. |
| `importmap` | `{}` | npm packages that your scripts import, with exact versions, e.g. `{"@hotwired/turbo": "8.0.23"}`. See [JavaScript packages](#javascript-packages). |
| `translations` | English texts, bundled, in the domain of your ID | What your texts are and how other languages reach sites, e.g. `{"version": 1, "delivery": "hub", "domains": ["acme-shop"]}`. See [Texts and languages](#texts-and-languages). |

`requires` and `optional` list extension **IDs** (`acme-comments`), not package names (`acme/comments`). Also add required extensions to your Composer `require` section, so Composer installs them.

Mistakes in the manifest are reported with the package name and how to fix them, for example:

```
[acme/reviews] Invalid Quire manifest in composer.json: "extra.quire.require" is not a known key. Did you mean "requires"?
```

### `extend.php`: registering behaviour

An extension declares what it adds in an `extend.php` file at the root of its package. The file returns a list of **extenders**:

```php
<?php // extend.php

declare(strict_types=1);

use Acme\Reviews;
use Quire\Extend;

return [
    new Extend\Services()
        ->autoload('Acme\\Reviews\\', __DIR__.'/src', exclude: [__DIR__.'/src/Entity']),

    new Extend\Routes()
        ->get('/reviews', 'acme_reviews_index', Reviews\ListReviews::class)
        ->post('/reviews', 'acme_reviews_store', [Reviews\ReviewsController::class, 'store']),

    new Extend\Views()
        ->namespace('reviews', __DIR__.'/templates'),

    new Extend\Events()
        ->listen(SomeEvent::class, Reviews\OnSomeEvent::class),
];
```

Quire runs `extend.php` while it builds the application, in boot order. The result is compiled and cached, so extensions add no work to each request. The order of the extenders in the list doesn't matter: a class that `Extend\Services::autoload()` (or `Extend\Routes::controllers()`) finds keeps what other extenders made of it, before or after, such as being a check, a listener or a job's handler.

Mistakes are reported with the extension's ID and how to fix them:

```
[acme-reviews] Extend\Routes::add("acme_reviews_index"): The controller class "Acme\Reviews\ListReview" doesn't exist. Check the class name and that your package's Composer autoload covers it.
```

> Don't declare functions or classes inside `extend.php`. Put them in your package's `src/` directory, so Composer autoloads them.

#### `Extend\Routes`

Adds pages and endpoints.

| Method | Purpose |
|--------|---------|
| `get($path, $name, $controller)` | A `GET` (and `HEAD`) route |
| `post($path, $name, $controller)` | A `POST` route |
| `add($path, $name, $controller, $methods, $requirements, $defaults)` | Any HTTP methods, with requirements (e.g. `['id' => '\d+']`) and default values |
| `controllers($namespace, $directory, $prefix)` | Registers every controller in a directory and loads routes declared on them with Symfony's `#[Route]` attribute. `$prefix` is added to their paths. |

A controller is an invokable class (`Reviews\ListReviews::class`) or a `[class, method]` pair. Controllers are registered as services automatically, so constructor dependencies are injected.

Routes belong to a group: `site` (the default) for the public pages, or `admin` for the admin interface, `new Extend\Routes(group: 'admin')`. Admin routes are under the admin's path, `/admin` by default, and only users with the ability `quire.admin.access` can open them (see [admin pages](#admin-pages)).

A route with the same name as an existing one replaces it. Extensions can override core routes, and the site's own `extend.php` can override extension routes.

#### `Extend\Assets`

Adds stylesheets and JavaScript modules to the site's pages. Put the files in your extension's `assets/` directory: they're available as `<extension-id>/<path>`, with a version in their URL so browsers cache them for good.

```php
new Extend\Assets()
    ->stylesheet('acme-reviews/reviews.css')
    ->script('acme-reviews/reviews.js'),
```

| Method | Purpose |
|--------|---------|
| `stylesheet($path, $group = 'site')` | A `.css` file, linked in the `<head>` of every page |
| `script($path, $group = 'site')` | A `.js` module, loaded through the importmap. Files it imports with relative paths (`import { chart } from './chart.js'`) get versioned URLs and are preloaded; packages of the site's importmap can be imported by name. |
| `entrypoint($name, $group = 'site')` | An entrypoint of the site's `importmap.php`; mostly for the site's own `extend.php` |

`$group` is `site` for the public pages and `admin` for the admin interface. Quire adds the files to the `head` slot, in the order extensions boot, then themes, then the site, so the site's styles can override everyone's. Templates link other files with `quire_asset()`, e.g. `<img src="{{ quire_asset('acme-reviews/star.svg') }}">`. No Node.js is needed. See [themes](themes.md#assets).

The site's pages run no inline code and load nothing from other sites (their [Content-Security-Policy](security.md)): keep scripts and styles in these files, not in `<script>`, `<style>`, `style` or `onclick=` in templates. Other sites' hosts can't be added by an extension; a service that loads from one is declared through `quire/privacy`, so visitors are asked first. Inline code only one viewer sees can use the response's nonce (see [For extensions and themes](security.md#for-extensions-and-themes)).

##### JavaScript packages

Don't copy libraries into `assets/`. List the npm packages your scripts import in the manifest instead, with exact versions, and import them by name:

```json
"extra": {
    "quire": {
        "importmap": {
            "chart.js": "4.5.0",
            "@kurkle/color": "0.3.4"
        }
    }
}
```

```js
// assets/reviews.js
import { Chart } from 'chart.js';
```

Sites download the packages of every installed extension and theme when Composer installs them, and again when an extension is enabled, into `assets/vendor/`, like the packages of their own `importmap.php` (Symfony's [AssetMapper](https://symfony.com/doc/current/frontend/asset_mapper.html) does it, from the jsDelivr CDN). Production images download them when they're built, so they need no network access when they run. `bin/console importmap:audit` reports known vulnerabilities in them, and `importmap:outdated` newer versions. A download whose host doesn't answer is tried twice more.

The packages that Quire's admin lists come with it, checked against their checksums, so a site without others is built without the CDN. If your site's `importmap.php` lists one of them in another version, that one is downloaded.

- **List what the packages import too.** Packages that import other packages need those in the list as well, e.g. `chart.js` imports `@kurkle/color`. To find them, run `bin/console importmap:require chart.js` in a site and look at what it adds to `importmap.php`. A missing one is reported when the page is built, in development.
- **One version per site.** When two extensions list a package in different versions, the site can't be built, and the error names them. The site settles it by listing the package in its own `importmap.php` (`bin/console importmap:require chart.js@4.5.0`): its own version always wins.
- **CSS packages** are listed with the file, e.g. `"bootstrap/dist/css/bootstrap.min.css": "5.3.8"`, and imported from a script (`import 'bootstrap/dist/css/bootstrap.min.css';`).

#### `Extend\Views`

| Method | Purpose |
|--------|---------|
| `namespace($name, $directory)` | Makes the Twig templates in `$directory` available as `@name/...`, e.g. `{% include '@reviews/stars.html.twig' %}`. Sites and themes can override them (see [themes](themes.md#changing-an-extensions-templates)). |
| `slot($slot, $fragment, $priority = 0)` | Adds a fragment to a slot of the theme, e.g. `content.after_body`: a template (`'@reviews/summary.html.twig'`) or a class implementing `Quire\Theme\SlotRendererInterface`. Higher priorities come first. See [slots](themes.md#slots). |
| `global($name, $value)` | Adds a variable to every template. Values must be scalars or arrays of scalars. |

#### `Extend\Head`

Adds tags to the `<head>` of the site's pages, the ones the theme's `{{ quire_head() }}` prints: meta tags, links and structured data. A contributor implements `Quire\Head\HeadContributorInterface`:

```php
new Extend\Head()
    ->contributor(VerificationTag::class);

final readonly class VerificationTag implements HeadContributorInterface
{
    public function contribute(Head $head, array $context): void
    {
        $head->meta('google-site-verification', $this->settings->getString('acme-console.token'));
    }
}
```

| Method | Purpose |
|--------|---------|
| `contributor($class, $priority = 0)` | Adds a contributor. Contributors run lowest priority first, so a later one can change or remove what an earlier one set. Quire's own tags (description, canonical URL, Open Graph, structured data) run at -100. |

Every tag has a key, so a page never has two of the same: `meta('description', …)` is `meta:description`, `property('og:image', …)` is `property:og:image`, `link('canonical', …)` is `link:canonical`, and `jsonLd('organization', […])` is `json-ld:organization`. Setting a key again replaces the tag where it was; `null` (or `remove('meta:robots')`) removes it. A name a page has several of takes a list: `metaList('citation_author', ['Ada Lovelace', 'Grace Hopper'])` prints one tag per value (keys `meta:citation_author#0`, `#1`, …) and replaces every earlier tag of that name, one or a list, where the first was; `remove('meta:citation_author')` removes them all. Links a page has several of take their own key, e.g. `link('alternate', $url, ['hreflang' => 'de'], key: 'alternate:de')`. `$context` holds the variables of the template that prints the head, e.g. `content` on an item's page and `canonical_url`.

#### `Extend\PublicUrls`

Lists an extension's pages that anyone may see, for the [sitemap](seo.md#the-sitemap) and whatever else lists the site's pages. Content items, lists and the homepage are listed already. A provider implements `Quire\PublicUrl\PublicUrlProviderInterface`:

```php
new Extend\PublicUrls()
    ->provider('newsletter', NewsletterUrls::class);

final readonly class NewsletterUrls implements PublicUrlProviderInterface
{
    public function urls(): iterable
    {
        yield new PublicUrl('/newsletter');
        yield new PublicUrl('/newsletter/archive', $this->issues->lastSentAt());
    }
}
```

| Method | Purpose |
|--------|---------|
| `provider($key, $class)` | Adds a provider. The key names its part of the sitemap (`/sitemap-newsletter-1.xml`): lowercase letters, digits and single hyphens, at most 64 characters. `home`, and keys starting with `content-` or `list-`, are Quire's own. |

- **List only what a visitor who isn't signed in may open.** Providers are asked as such a visitor, whoever's request asks, so a check of who's signed in sees nobody. A page only some users may see doesn't belong in the list: its address would be public. Hide content from visitors with a [visibility rule](#extendquery), which every list of content follows, not with a listener that denies a page.
- **A `PublicUrl`** is a path relative to where Quire is mounted, starting with `/`, and the last change readers see (`null` when unknown). The path is RFC 3986's path characters only: percent-encode anything else (`rawurlencode()` each segment), and leave out queries and fragments. A path that isn't valid is left out and logged, and so is a provider that fails, so the rest of the sitemap is still served.
- Read them with `Quire\PublicUrl\PublicUrls::all()`: every part's pages, by key, listed as a visitor.

#### `Extend\Events`

| Method | Purpose |
|--------|---------|
| `listen($event, $listener, $method = '__invoke', $priority = 0)` | Calls `$listener` (a service) when `$event` is dispatched. Higher priorities run earlier. |
| `subscribe($subscriber)` | Registers a Symfony `EventSubscriberInterface` |

Classes with Symfony's `#[AsEventListener]` attribute work too, when they're registered through `Extend\Services::autoload()`.

#### `Extend\Console`

| Method | Purpose |
|--------|---------|
| `command($class)` | Adds a `bin/console` command. The class needs Symfony's `#[AsCommand]` attribute. |

Commands registered through `Extend\Services::autoload()` are picked up without this extender.

#### `Extend\Services`

| Method | Purpose |
|--------|---------|
| `autoload($namespace, $directory, $exclude = [])` | Registers every class in a directory as an autowired, autoconfigured service. Exclude directories holding non-services, such as entities and value objects, but not an interface with `#[AutoconfigureTag]`: it tags the classes that implement it only while it's loaded here. |
| `load($file)` | Loads a Symfony service configuration file (`.php` or `.yaml`) |
| `compilerPass($pass, $type, $priority)` | Adds a compiler pass, for advanced container changes: before optimization (the default), optimize, or before removing, never later. It runs after Quire's own passes of its type; its priority orders it among extensions' passes only |

#### `Extend\Settings`

Declares settings that site admins can change at runtime (see [Settings](settings.md)).

```php
new Extend\Settings()
    ->define('acme-reviews.require_approval', 'bool', true, label: 'Require approval', help: 'New reviews stay hidden until a moderator approves them.',
        phrase: 'New reviews {value}.', valueLabels: ['on' => 'wait for a moderator', 'off' => 'show right away'])
    ->define('acme-reviews.per_page', 'int', 20, label: 'Reviews per page', min: 1, max: 100)
    ->define('acme-reviews.sort', 'enum', 'newest', choices: ['newest', 'oldest'])
    ->define('acme-reviews.api_key', 'string', null, nullable: true, sensitive: true),
```

| Argument | Description |
|----------|-------------|
| `key` | Must start with your extension's ID and a dot, e.g. `acme-reviews.per_page`, so it can't clash with other extensions. Lowercase words separated by dots. |
| `type` | `string`, `bool`, `int`, `float`, `enum`, `list` (of strings) or `json` |
| `default` | Used until someone changes the setting. Must fit the type. |
| `label`, `help`, `group`, `widget` | How admin interfaces present the setting: the admin shows settings by `group` (your extension's ID when not given), with `label` and `help` translated in your extension's translation domain. `widget` is the admin's control for it, e.g. `textarea`. |
| `choices` | The allowed values, for `enum` settings |
| `ability` | An ability changing it takes, besides `quire.settings.manage`: for a setting another part of your extension owns, e.g. `acme-shop.prices.manage`, so managing settings isn't a way around it. The settings page, the import, `setting.set` and undo all check it. |
| `nullable` | Whether the setting may be empty (`null`) |
| `sensitive` | Hides the value in listings, e.g. for API keys |
| `exposed` | Lets templates read it with `quire_setting()`, e.g. a footer text. Sensitive settings can't be exposed. |
| `phrase`, `valueLabels` | The setting as a sentence, for admin interfaces that show settings as a document: `phrase` says where the value goes with `{value}`, e.g. `'Quantities are shown in {value} units.'`, and `valueLabels` how values read in it, by choice for `enum` settings, `on`/`off` for `bool` ones and `''` for an empty `string`. For an `int`, the phrase can be a plural instead, with the part that says the value in square brackets in each form: `'{value, plural, one {Reviews are kept [for # day].} other {Reviews are kept [for # days].}}'`. Every translation keeps the brackets. Both are translated in your extension's domain. Without them, the setting reads as its label and value. |
| `min`, `max` | The lowest and highest value an `int` or `float` setting can be set to |
| `format` | What the text of a `string` setting has to be: `email` (`news@example.com`), `sender` (an address, with or without a name: `News <news@example.com>`) or `url` (`https://` or `http://`). Empty is allowed where it's the default. |
| `onlyWhen` | Other settings of yours, declared before it, that it depends on, with the values it says something with, e.g. `['acme-reviews.sort' => ['newest']]`, or `null` for any value but an empty one. Otherwise the admin doesn't show it. Its value is kept, and `get()` still returns it. |
| `lowering` | For an `int` whose lower value deletes something for good, e.g. how long you keep reviews: the sentence that says what and when, with `{value}` for the new value, also in a plural. The admin shows it and asks before the setting is lowered, whether on its page, from the intent bar, by going back to the default or by undoing; an import shows it beside the change. The command line and environment variables don't ask. |
| `unlimited` | For an `int` where 0 means no limit: the sentence then, with the part that says the value in square brackets, e.g. `'Reviews are kept [forever].'`. Any other number is then less than 0. In the intent bar, "all", "everything" and "forever" mean 0. |
| `synonyms` | Other words people may search for it by, e.g. `['noindex', 'hide my site from google']`, translated in your extension's domain like the label. The intent bar finds the setting by its label, these, or its key, also inside a question ("how do I hide my site from google"). |

Ranges and formats are checked whenever a value is set: in the admin, by an import and on the command line. They're for new values only. When an update of yours declares one, a site keeps the value it had, even outside the range, so treat a stored value as you did before. A check that needs more than this, e.g. of two settings together, is a service implementing `Quire\Settings\SettingValidatorInterface`.

Read settings by injecting `Quire\Settings\Settings`:

```php
final readonly class ListReviews
{
    public function __construct(private Settings $settings) {}

    public function __invoke(): Response
    {
        $perPage = $this->settings->getInt('acme-reviews.per_page');
        // ...
    }
}
```

`get()` returns any type. The typed getters `getString()`, `getBool()`, `getInt()`, `getFloat()` and `getList()` save you from checking the type yourself. `problem($key, $value)` says why `set()` would refuse a value, without setting it, and `lockedBy($key)` whether the server's environment sets it. When a setting changes, Quire dispatches `Quire\Settings\Event\SettingChanged`.

The site's own `extend.php` declares settings under `custom.`, e.g. `custom.footer_text`.

#### `Extend\Preferences`

Settings are the site's; preferences are each person's, e.g. how your page sorts for them. They follow the person to every device:

```php
new Extend\Preferences()
    ->define('acme-reviews.sort', 'enum', 'newest', choices: ['newest', 'oldest'])
    ->define('acme-reviews.show_spam', 'bool', false),
```

The types are those of settings. Read and change them with `Quire\User\Preference\UserPreferences`: `mine($name)` for the signed-in person (the default for visitors), `get($user, $name)`, `set($user, $name, $value)` and `restoreDefault($user, $name)`. Only what someone changed is stored, so a new default reaches everyone who kept the old one, and a stored value that no longer fits, e.g. a choice you took away, reads as the default. Core's own is `quire.language`, the language a person reads the admin in (null for the site's).

#### `Extend\ContentType`

Registers a content type (see [Content](content.md)):

```php
use Quire\Content\Type\Capability;

new Extend\ContentType('product')
    ->label('Product', 'Products')
    ->capabilities(Capability::REVISIONS, Capability::LISTABLE, Capability::SEARCHABLE)
    ->field('price', 'float', required: true, min: 0, sortable: true, label: 'Price')
    ->field('color', 'enum', choices: ['red', 'green', 'blue'], filterable: true)
    ->permalink('/products/{slug}')
    ->sortBy('title'),
```

| Method | Description |
|--------|-------------|
| `label($singular, $plural)` | Names shown in admin interfaces. Defaults to the ID, e.g. `Product` and `Products`. |
| `phrases([...])` | The sentences that name the type, worded whole so each language can translate them: `new` ("New product"), `all` ("All products"), `count` (`{count, plural, one {# product} other {# products}}`), `search` (`Search {count, plural, …}…`) and `empty` ("No products yet."). Any left out reads "New: Product", "Products: 4". Each is an ICU message, checked when the site boots (a brace meant as text is quoted, `'{'`), and `count` must use `{count}`. See [Texts and languages](#texts-and-languages). |
| `capabilities(...)` | What the type can do. Use the `Capability` constants for core's flags, and plain strings for your own (e.g. `'reviewable'`). Defaults to none. |
| `permalink($pattern)` | Default URL pattern, made of static text and the placeholders `{slug}`, `{path}` (the slugs of the item's ancestors and its own, for hierarchical types), `{id}`, `{year}`, `{month}` and `{day}`. It needs `{slug}`, `{path}` or `{id}`. Defaults to `/{type}/{slug}`, or `/{type}/{path}` for hierarchical types. Sites change it with the setting `quire.permalinks.<type>` (see [URLs](content.md#urls)). Listable types also get a list, by default at the pattern's static start (`/products`). |
| `pages(false)` | Its items have no pages of their own: no URL, no sitemap or feed entry, no search result. They're still read, listed by queries and related to, e.g. people named as authors. Such a type can't be listable. One item can still be given its page in the admin. See [Content without a page](content.md#content-without-a-page). |
| `urls($class)` | Its items' URLs come from your class implementing `Quire\Content\Permalink\ContentUrlsInterface` (`path(Content $item): string`, e.g. `/products/acme/docs/1.2.0/install`, and `listed(Content $item): bool`, whether the sitemap lists it) instead of a pattern, and your own [routes](#extendroutes) serve them: for URLs a pattern can't express. `quire_url()`, the sitemap, feeds and search link there. Build the path, and whether it's listed, from the item's own fields, never a query per item: the sitemap asks for every item. An item that isn't listed (an older version's docs) keeps its page and its URL, and its page says noindex. Your controller answers 404 for any other path and marks the item it shows with `$request->attributes->set(Navigation::CONTENT_ATTRIBUTE, $item)`; prove both with the `ContentUrlsContract` test trait (see [Testing your extension](#testing-your-extension)). Such a type has no pattern, no permalink setting, and can't be listable. *Experimental.* See [URLs given by an extension](content.md#urls-given-by-an-extension). |
| `versionedBy($field, of: [...], newest: '...')` | Its items are versions of one another, e.g. a doc of each release: those whose `of` fields are equal. The admin's search shows each thing once, as its newest version, and an item's page links the others. *Experimental.* See [Versions of one thing](content.md#versions-of-one-thing). |
| `field($name, $type, ...)` | Declares a typed field (see below) |
| `sortBy($field, $direction)` | Default order of listings: `published_at`, `created_at`, `updated_at`, `title`, `position` or a sortable field such as `fields.price`, `asc` or `desc`. Defaults to newest first, or by position for hierarchical types. |

Type IDs are lowercase letters, digits and underscores, starting with a letter, e.g. `product` or `recipe_card`. They must be unique across the site.

To add capabilities or fields to a type registered by core or another extension, use `existing()`:

```php
Extend\ContentType::existing('post')
    ->addCapabilities('commentable')
    ->field('subtitle', 'string', maxLength: 200),
```

Only capabilities and fields can be added this way. When the type comes from another extension, require that extension in your `composer.json`, so it boots first.

##### Fields

Fields hold an item's structured data, next to its title and body. Values are stored in the item's `fields` (JSONB) and checked against the declaration on every save. Read them with `$content->field('price')`.

| Type | Values | Stored as |
|------|--------|-----------|
| `string` | One line of text | text |
| `text` | Longer text | text |
| `int`, `float` | Numbers | numbers (a float stays a float, e.g. `4.0`) |
| `bool` | `true` or `false` | boolean |
| `enum` | One of `choices` | the choice |
| `list` | A list of texts, e.g. tags | array |
| `date` | A date, or a `DateTimeInterface` | `"2026-12-24"` |
| `datetime` | A `DateTimeInterface`, or ISO 8601 text with an offset | UTC text, `"2026-12-24T17:00:00+00:00"` |
| `json` | Anything JSON can hold | as is |
| `relation` | Other content items, or their IDs | the IDs (see [content](content.md#relation-fields)) |

| Option | Description |
|--------|-------------|
| `default` | Set on new items that don't provide a value |
| `required` | New items need a value, and it can't be removed. In a group with a condition (below), only items of the kinds it applies to |
| `choices` | The allowed values, for `enum` |
| `min`, `max` | The allowed range, for `int` and `float` |
| `maxLength` | Most characters, for `string`, `text` and each item of a `list` |
| `sortable`, `filterable` | Listings can sort or filter by the field, and it gets a database index. Not available for `text` and `json`; `list` fields can be filtered but not sorted. Indexed `string` fields have a `maxLength` of 255 unless you set one, and at most 1000. |
| `label`, `help`, `group`, `widget`, `order` | How admin forms present the field. Without a `widget`, the type's own is used. |
| `options` | The type's own options: `types`, `multiple`, `limit` and `inverse` for `relation` (see [content](content.md#relation-fields)), and those of extensions' types (see [below](#extendfieldtypes)) |
| `id` | The field's stable ID, a lowercase UUID. By default it's made from the type's and the field's names, so it's the same on every build and wherever the type is declared (the site's `extend.php` or an extension). Renaming a field without saying what it was before reads as one field removed and another added. Give it only to keep a field exported from the admin as the same field. |

Field names are lowercase letters, digits and underscores, and unique per type: if two extensions declare the same field for a type, Quire refuses to start and names both.

**Groups for a kind of item.** A type whose items come in kinds, e.g. a publication that is a paper, a whitepaper or a technical note, shows each kind only its own fields. Give the kind an `enum` field, put each kind's fields in a group, and declare the group with the kinds it applies to:

```php
new Extend\ContentType('publication')
    ->field('kind', 'enum', required: true, choices: ['Paper', 'Technical note'], label: 'Kind')
    ->field('doi', 'string', required: true, label: 'DOI', group: 'Paper')
    ->field('verified_against', 'string', label: 'Verified against', group: 'Technical note')
    ->group('Paper', onlyWhen: ['kind' => ['Paper']])
    ->group('Technical note', onlyWhen: ['kind' => ['Technical note']]);
```

- Admin forms show a group with a condition only for items of those kinds. It's presentation: values of every group are kept, checked and returned, whatever the item's kind, and changing the kind never deletes them.
- A required field of such a group is required only of items of its kinds, decided from the item as it's saved. Changing an item to a kind whose group has a required field needs a value for it; a note doesn't need a paper's DOI, and may drop it.
- An item whose kind is empty gets no group with a condition. Make the kind field required to always have one.
- `onlyWhen` names one `enum` field of the type and one or more of its choices. All of a type's groups with a condition name the same field: one field decides an item's kind, and Quire refuses to start, naming the type and both fields, when they name two. That field can't be in a group with a condition itself, another extension may declare it (Quire checks once every extension has declared its fields), and every declared group must be used by a field. A group is declared once: the same declaration again changes nothing, a different one is refused.
- The editor's details are headed by the item's kind ("Paper details"), so a group's label needn't repeat it: "Paper" says it. A group whose label is the heading's text anyway is named for screen readers only, so it isn't shown twice.
- A group nobody declares stays what it always was: a name that admin forms show its fields under.
- Groups and their conditions are declared in code only: content types made in the admin (their schema documents) have no groups for now. `bin/console quire:content-type:show <type>` names each field's group and when it applies, and `ContentTypeDefinition::$groups`, `group()` and `applies()` give them to code.

Only the values being saved are checked. Values an item already has stay as they are, even when no enabled extension declares them any more, so disabling an extension never makes content unsaveable. Purging an extension (`quire:extension:disable --purge`) deletes the values of the fields it declares, also from revisions and pending revisions.

Quire creates and drops the database indexes of sortable and filterable fields itself: when the container starts and after an extension is enabled. In development, run `bin/console quire:content:sync-indexes` after changing a declaration. Indexes are built without blocking writes.

A field renamed in the admin keeps its ID, and its values move to the new name in the background (the `quire.apply-schema-steps` [job](jobs.md#scheduled-tasks)). Until they have, the field reads its value under the new name, or else under the first of its former names (`$field->names()` lists them all), saves under the new name only, and is filtered and sorted under any of them through `Quire\Content\Field\FieldExpression`, which its index uses too. Once the values have moved, a second revision of the admin's schema drops the former names. Other changes to the schema wait until then, except one that undoes the rename. A field retired in the admin is left out of the build and its values stay, until it's renamed back or its values are removed (purged) the same way. Only the admin renames fields for now; a field renamed in code reads as one removed and another added.

An extension that keeps values of a type's fields outside the item, e.g. one row per field of a form's submission, moves them too by implementing `Quire\Schema\SchemaDataParticipantInterface` (experimental). Quire calls `count()`, then `rename()` or `purge()` in batches until nothing is left, with every name the field's values may be under. A batch can be repeated after an interruption, so it must change only rows still holding an old name, and a row holding both the new name and an old one keeps the new one.

**Kinds of documents made in the admin.** Content types are one kind; an extension adds another, e.g. forms, with `new Extend\SchemaKinds()->kind(FormKind::class)` (experimental). A kind (`Quire\Schema\SchemaKindInterface`) lists the keys its documents and fields may have beyond the shared ones, the field types they may use and the names they can't, checks its own parts as untrusted input, and returns the extenders a document is built with (`Quire\Schema\SchemaField::of()` reads its fields). Quire checks the shared parts first: the format, an ID and a name of its own (names are unique per kind), and each field's ID, name, type, label, help, "required", options, former names and "retired". While the extension is disabled, its documents are left out of the build and named to those who may change the schema; their data stays. The participant above is called with the step's kind, so it acts only on its own kind's documents.

Read the registered types by injecting `Quire\Content\Type\ContentTypeRegistry`:

```php
foreach ($registry->withCapability('commentable') as $id => $type) {
    // ...
}
```

#### `Extend\ContentChecks`

Checks content before it's published (see [checks](content.md#checks-before-publishing)): a check is a service implementing `Quire\Content\Check\ContentCheckInterface`, which yields a `Finding` for each problem, with the property it's about.

```php
new Extend\ContentChecks()
    ->check('acme-shop.price', PriceCheck::class, 'Products have a price', level: Level::Error, types: ['product']),
```

```php
final readonly class PriceCheck implements ContentCheckInterface
{
    public function check(Content $item): iterable
    {
        if (null === $item->field('price')) {
            yield new Finding('Products need a price before they\'re sold.', 'fields.price');
        }
    }
}
```

| Argument | Purpose |
|----------|---------|
| `$id` | Starts with your extension's ID, e.g. `acme-shop.price`; sites set its level with it |
| `$label` | What it checks, as lists of checks show it |
| `$level` | `Level::Warning` (the default) or `Level::Error`, which blocks publishing; sites can change it |
| `$types` | The content types it checks; null for all |

The item a check gets may not be saved: it's what would be published, e.g. while it's being written. Checks run while editing, so keep them quick, and they must not change anything.

#### `Extend\SetupSteps`

Steps of setting a new site up, which the admin's home page and a theme's empty home page show from one list (`Quire\Setup\SetupSteps`): e.g. "Connect your shop".

```php
new Extend\SetupSteps()
    ->step('acme-shop.connect', ConnectShopStep::class, priority: 50),
```

A step is a service implementing `Quire\Setup\SetupStepInterface`. Its `step()` returns a `SetupStep` (id, title, text, done, url, action) for the person looking, or null when it isn't theirs to take. "Done" is read from the site each time, never stored, so a step comes back when what it did is undone. Higher priorities come first; the admin's own steps use 400 to 100. Visitors get no steps, and a page that shows them is made private and never stored.

#### `Extend\Actions`

Adds **actions**: things people do with the site, e.g. approve a review or refund an order. Admin interfaces offer them, APIs run them and the audit log describes them, each with who may do it and the console command that does the same. Core's own are in the catalogue too: `content.transition`, `content.review_changes`, `user.invite`, `role.grant`, `setting.set` and more (list them with `Quire\Action\Actions::ids()`).

```php
new Extend\Actions()
    ->action('acme-reviews.approve', ApproveReview::class),
```

An action is a service implementing `Quire\Action\ActionInterface`:

```php
final readonly class ApproveReview implements ActionInterface
{
    public function definition(): ActionDefinition
    {
        return new ActionDefinition('Approve a review', [
            new Parameter('review', ParameterType::Text, 'Review'),
            new Parameter('notify', ParameterType::Bool, 'Tell its author', required: false),
        ], command: 'acme-reviews:approve');
    }

    // Who may: null, or why not, in a sentence for them.
    public function denied(Arguments $arguments): ?string
    {
        return $this->security->isGranted('acme-reviews.moderate') ? null : 'Approving reviews takes the right to moderate them.';
    }

    public function run(Arguments $arguments): Review
    {
        return $this->reviews->approve($arguments->string('review'), notify: $arguments->bool('notify'));
    }

    public function commandLine(Arguments $arguments): string
    {
        return CommandLine::of('acme-reviews:approve', [$arguments->string('review')], ['notify' => $arguments->bool('notify') ? true : null]);
    }
}
```

Run actions through `Quire\Action\Actions`, which checks the arguments against the parameters, asks `denied()` as the signed-in user, and only then calls `run()`:

```php
$actions->denied('content.transition', ['content' => $id, 'transition' => 'publish']);  // null, or why not
$actions->run('content.transition', ['content' => $id, 'transition' => 'publish']);     // or ActionDeniedException
$actions->commandLine('content.transition', ['content' => $id, 'transition' => 'publish']);
// bin/console quire:content:transition 0192… publish
```

Arguments are values JSON can hold, and references are IDs or names, so they can come from a form, an API or the audit log. Do the work through your services, so whatever records or reacts to it sees it however it was done; and record it in the [audit log](#recording-actions-in-the-audit-log) with `$actions->commandLine()` as its command. Mark parameters that are passwords or keys `secret: true`, and keep them out of the command line: the command asks for them. Mark actions that delete for good `destructive: true`, so interfaces confirm them first.

#### `Extend\FieldTypes`

Adds kinds of values fields can hold, next to core's. A type decides how values are checked and stored, how queries compare them, whether they can be indexed, and which admin widget edits them:

```php
new Extend\FieldTypes()
    ->type('acme-maps.location', Maps\LocationField::class),

Extend\ContentType::existing('post')
    ->field('venue', 'acme-maps.location', filterable: true, options: ['precision' => 6]),
```

A type extends `Quire\Content\Field\AbstractFieldType` and overrides what differs:

```php
final class ColorField extends AbstractFieldType
{
    public function options(): array
    {
        return ['palette'];                     // its own options, passed as field(options: [...])
    }

    public function normalize(mixed $value, FieldDefinition $field): mixed
    {
        return \is_string($value) ? strtolower($value) : $value;   // the stored form: "#FF8800" → "#ff8800"
    }

    public function validate(mixed $value, FieldDefinition $field): ?string
    {
        return \is_string($value) && 1 === preg_match('/^#[0-9a-f]{6}$/', $value) ? null : 'Expected a color such as "#ff8800".';
    }

    public function widget(FieldDefinition $field): string
    {
        return 'color';
    }
}
```

| Method | Decides |
|--------|---------|
| `options()` | Which options of `field()` apply: any of `choices`, `min`, `max` and `maxLength`, and its own. Others are refused. |
| `definitionError()` | Whether a field's declaration suits the type, e.g. that an option is valid |
| `storage()` | How values are stored and compared (`FieldStorage::Text`, `Number`, `Boolean`, `TextList` or `Unindexed`), and so whether the field can be sorted, filtered and indexed. `Text` by default. |
| `normalize()`, `validate()` | The stored form of a value, and why a value isn't valid |
| `queryValue()`, `expected()` | What a query compares the field with: by default the normalized value, so `where('fields.accent', '=', '#FF8800')` finds `#ff8800` |
| `widget()` | The admin widget, unless the field names one |

- **Names** start with your extension's ID and a dot (the site's own with `custom.`). Declare a type before the fields that use it. An extension that uses another extension's type requires that extension.
- **Types are plain classes**, created with `new` and used while the application is built too (to check declared defaults). So they have no constructor arguments and keep no state: what they need comes from the field's definition. Checks that need services, e.g. that a referenced record exists, belong in listeners of the [content events](#reading-and-writing-content).
- **Values that refer to stored files**: implement `Quire\Content\Field\HoldsStorageObjectsInterface` too, whose `objectIds($value, $field)` lists the [storage objects](storage.md) a value uses. Quire records them with the item, its kept revisions and its pending changes in the same transaction, refuses a save that names a file that doesn't exist, and the storage collector keeps the files while anything records them. To let a file be replaced everywhere at once, implement `ReplacesStorageObjectsInterface` instead (experimental): it also says whether the field takes a new file, and puts it in a value. A type that starts to implement either when content has values of it already must fill `quire.content_object` itself: a revision whose file isn't recorded is restored without it. A field that names a file people choose must also check that the person may use that file, with a guard (next item).
- **Checking what a person writes**: a service implementing `Quire\Content\Field\WrittenValueGuardInterface` (experimental) names a field type in `fieldType()` and answers `refusal($field, $new, $current, $contentId, $actorId)`: why the person may not save the value, in their language, or null. Quire asks it for every changed field of the type, after one call of `prepare($values)` with all of them, for locking rows the answers depend on in one order. It asks in every write made on someone's behalf (the editor's saves, pending changes, publishing them, restoring a revision), and refuses the write with the message under the field. Writes that name no one (console commands, PHP code) are the operator's and aren't checked. [`quire/media`](media.md#uploads) checks this way that a file field names only a file the item already uses, one the person just uploaded, or one of the library.
- **Keeping files that several items use**: `Quire\Content\ContentFiles` (experimental) tells which items and pending changes use a stored file, and which texts have its address in them; `unused()` which of many files nothing uses, and `inFields()` which files given fields have. `ContentFileWriter` puts another file in all of those places, or in none, and removes a file from content and its history. The `ContentUpdated` and `PendingRevisionSaved` events of such a change name it in `partOf`, and the audit log leaves them out: record the change once yourself.

#### Personal data

An extension that keeps personal data (form submissions, subscriptions, orders) takes part in [personal data requests](personal-data.md) by implementing two interfaces in a service. No extender is needed: the Services extender loads the service, and the interfaces tag it.

```php
use Quire\PersonalData\{EmailAddress, ErasePage, ExportGroup, ExportPage, PersonalDataEraserInterface, PersonalDataExporterInterface};

final readonly class OrderData implements PersonalDataExporterInterface, PersonalDataEraserInterface
{
    public function id(): string { return 'acme-shop.orders'; }   // the extension's ID, a dot, a name
    public function label(): string { return 'Orders'; }

    public function export(EmailAddress $email, int $page): ExportPage
    {
        $rows = /* SELECT number, total, ordered_at … WHERE lower(email) = $email->value LIMIT 100 OFFSET ($page - 1) * 100 */;

        return new ExportPage([new ExportGroup('Orders', $rows)], done: count($rows) < 100);
    }

    public function erase(EmailAddress $email, int $page): ErasePage
    {
        // Keep invoices the law requires; erase the rest, a page at a time
        return new ErasePage(removed: $deleted, retained: $kept, reasons: ['Invoices are kept 10 years by law.'], done: $deleted < 100);
    }
}
```

- **Match with `lower(column) = $email->value`**, and give the column a `lower(email)` index, so a request doesn't scan the table.
- **Pages:** keep each call to about 100 rows. Quire calls again until a page says it's done, and keeps its progress after each page, so a long request survives a restart. An eraser removes "the first rows of what's left" each time.
- **The person's own data only:** never other people's names, addresses or details.
- **Say why you keep anything**, in words for the person. The admin translates the label and the reasons with your extension's own texts. With `needsAdmin: true`, the request stays open until an admin acts.
- Erase in a transaction per page. The interfaces are `@experimental`.

#### Warnings in the site report

A service implementing `Quire\Runtime\SiteWarningsInterface` adds the extension's warnings to the site report (`bin/console quire:about`, the admin's "Server setup" page): something set up so that what the extension offers can't work, in a sentence that says how to fix it. It's tagged automatically. A warning never fails the report or the health check; `warnings()` shouldn't throw, and if it does, the report says the check couldn't run. Experimental.

#### `Extend\Formatter`

Extends how text becomes HTML. The pipeline is: source → pre-processors → format (Markdown, text, HTML, …) → post-processors → sanitizer. Each class you register becomes an autowired service.

```php
new Extend\Formatter()
    ->shortcode('gallery', GalleryShortcode::class)
    ->shortcode('video', VideoShortcode::class, trusted: true)
    ->commonMark(FootnoteExtension::class, profiles: ['content'])
    ->preProcessor(Emoji::class)
    ->postProcessor(LazyImages::class)
    ->format('asciidoc', AsciidocFormat::class, profiles: ['content'])
    ->profile('review', formats: ['markdown'], sanitizer: 'basic', linkRel: ['nofollow', 'ugc']),
```

| Method | Registers |
|--------|-----------|
| `shortcode($name, $class, $trusted)` | A `ShortcodeInterface` that renders `[[name …]]`. Its output is sanitized unless `trusted: true`, which only suits output that never contains unescaped user input (e.g. an embed's iframe): a trusted shortcode with a body prints only `renderBody()`'s result, never `$shortcode->body`. Shortcodes aren't cached: they run each time the text is shown. |
| `commonMark($class, $profiles)` | A [league/commonmark extension](https://commonmark.thephpleague.com/2.x/customization/overview/): new syntax, nodes, renderers or document changes |
| `preProcessor($class, $profiles)` | A `SourceProcessorInterface` that changes the source before parsing |
| `postProcessor($class, $profiles)` | An `HtmlProcessorInterface` that changes the HTML before it's sanitized |
| `format($name, $class, $profiles)` | A `FormatInterface` for another markup language, allowed in the given profiles |
| `profile($name, ...)` | A set of rules for one kind of text (see below) |

`$profiles` limits a registration to some profiles; by default it applies to all.

```php
use Quire\Formatter\FormatContext;
use Quire\Formatter\Shortcode;
use Quire\Formatter\ShortcodeInterface;

final readonly class GalleryShortcode implements ShortcodeInterface
{
    public function __construct(private Environment $twig) {}

    public function render(Shortcode $shortcode, FormatContext $context): string
    {
        // Attribute values are written by the author: treat them as user input.
        return $this->twig->render('@acme-gallery/gallery.html.twig', ['id' => (int) $shortcode->attribute('id')]);
    }
}
```

A shortcode written with a body, `[[tiles]]…[[/tiles]]` on lines of their own, gets it as `$shortcode->body`: the source, in the text's format, or null when there's none. `$context->renderBody($shortcode)` renders it as the text around it is rendered (same format and profile, sanitized by the profile, its own shortcodes run), one level deeper; past 8 levels, it returns the body escaped, as written. Put its HTML in your own markup:

```php
return '<div class="acme-tiles">'.$context->renderBody($shortcode).'</div>';
```

The body's HTML is safe as it comes; what you put around it is sanitized like any shortcode's output unless the shortcode is trusted. **Never print `$shortcode->body` itself**: it's the source as the author wrote it, or as it was imported, unsanitized. Only `renderBody()`'s result goes on the page, and trusted shortcodes are no exception, since their output isn't sanitized at all.

**Profiles** let different text get different features. Core has two:

| Profile | For | Formats | Allows |
|---------|-----|---------|--------|
| `content` | Content written by editors | markdown, text, html | Everything safe: headings (with anchors), tables, images, all shortcodes |
| `comment` | Text written by visitors | markdown, text | Paragraphs, emphasis, links (marked `rel="nofollow ugc"`), lists, quotes, code. No images or shortcodes. |

Profile options: `formats`, `shortcodes` (names, or `['*']`), `sanitizer` (`rich` or `basic`), `headingAnchors`, `images`, `rawHtml` (let Markdown contain HTML, still sanitized), `linkRel` and `footnotes` (CommonMark footnotes, set beside their references; core's `content` profile has them, never give them to visitors' text). A `rich` profile also gets the structure every theme relies on (see "What the renderer prints" in docs/themes.md).

Render text with `Quire\Formatter\Formatter`, and content with `Quire\Content\ContentRenderer`, which caches:

```php
$html = $formatter->render($comment->body, 'markdown', 'comment');

$html = $renderer->body($post);         // the whole body
$teaser = $renderer->teaser($post);     // the part before <!--more-->, or null
$summary = $renderer->excerpt($post);   // plain text, at most 200 characters
```

`Formatter::compile()` and `expand()` split rendering in two, for text you cache yourself: compiled text keeps placeholders where its shortcodes go, and `expand()` renders them.

#### `Extend\ContentWorkflow`

Adds statuses and transitions to the content workflow (see [Statuses](content.md#statuses)), e.g. an editorial review step:

```php
new Extend\ContentWorkflow()
    ->status('in_review')
    ->transition('submit', from: ['draft'], to: 'in_review')
    ->transition('reject', from: ['in_review'], to: 'draft')
    ->transition('publish', from: ['in_review'], to: 'published'),
```

Status and transition names are lowercase letters, digits and underscores, up to 32 characters. A transition can reuse an existing name (like `publish` above) from statuses that don't have it yet. Statuses that extensions add are never public: visitors only see published items.

The workflow is a Symfony [state machine](https://symfony.com/doc/current/workflow.html) named `content`, so you can make transitions conditional with guard listeners:

```php
use Quire\Content\Workflow\ContentSubject;
use Symfony\Component\Workflow\Event\GuardEvent;

#[AsEventListener('workflow.content.guard.publish')]
final class RequireAnExcerpt
{
    public function __invoke(GuardEvent $event): void
    {
        $subject = $event->getSubject();

        if ($subject instanceof ContentSubject && null === $subject->content->excerpt) {
            $event->setBlocked(true, 'Write an excerpt first.');
        }
    }
}
```

#### `Extend\Query`

Extends content queries (see [Querying content](content.md#querying-content)) with named scopes, visibility rules and relations:

```php
new Extend\Query()
    ->scope('top_rated', Reviews\TopRatedScope::class, types: ['product'])
    ->visibility(Reviews\HideUnapproved::class, types: ['review'])
    ->relation('reviews', Reviews\ReviewsLoader::class, types: ['product']),
```

A **scope** is a reusable filter that code calls with `->scope('top_rated')` and templates with `.scope('top_rated')`. It's an invokable class that takes the query, plus any arguments, and returns it refined:

```php
final readonly class TopRatedScope
{
    public function __invoke(ContentQuery $query, int $minimum = 4): ContentQuery
    {
        return $query
            ->join('LEFT JOIN quire.acme_reviews_stats rs ON rs.content_id = c.id')
            ->select('rating_avg', 'rs.average')
            ->whereSql('rs.average >= ?', [$minimum])
            ->orderBy('rating_avg', 'desc');
    }
}
```

Scopes may use SQL, which templates can't: `whereSql()` adds a condition, `join()` joins a table that has at most one row per item, and `select()` adds a value to each item, which templates read as `{{ product.rating_avg }}` and PHP as `$product->attribute('rating_avg')`. The content table is aliased `c`, your own tables are written with the schema (`quire.acme_reviews_stats`), and values are passed as `?` placeholders.

A **visibility rule** is a condition that every query applies automatically, for example to hide reviews nobody has approved. It's an invokable class like a scope, without arguments, and it may only add conditions. A rule for some types leaves other types in the same query alone. Only code that calls `withoutVisibilityScope()`, such as an admin interface, sees what it hides.

A **relation** loads related data for many items at once, so a listing doesn't query the database once per item. Implement `Quire\Content\Query\RelationLoaderInterface` and return a value for each item ID:

```php
final readonly class ReviewsLoader implements RelationLoaderInterface
{
    public function __construct(private Connection $connection) {}

    public function load(array $items, ContentQuery $query): array
    {
        $reviews = array_fill_keys(array_map(fn (Content $item) => $item->id, $items), []);
        $rows = $this->connection->fetchAllAssociative(
            'SELECT * FROM quire.acme_reviews_review WHERE content_id IN (?) ORDER BY created_at',
            [array_keys($reviews)],
            [ArrayParameterType::STRING],
        );

        foreach ($rows as $row) {
            $reviews[$row['content_id']][] = $row;
        }

        return $reviews;
    }
}
```

`quire_content('product').with('reviews')` then calls the loader once for the whole page of products. For relations to other content items, query them with `$query->related('product')`, which applies the same visibility rules as the query that asked for the relation. Relation names can't be the names of content properties such as `title`.

#### `Extend\Auth`

Adds ways to sign in, as Symfony authenticators (services; autowired when not registered otherwise). The firewall that lists `Quire\User\Security\ExtensionAuthenticators` uses them, so extensions don't edit `security.yaml`. Each request goes to the first one whose `supports()` accepts it.

```php
new Extend\Auth()
    ->authenticator(Sso\OidcAuthenticator::class),
```

Link the accounts they sign in to users with `UserWriter::linkIdentity()`, and show a link on the sign-in page with the `auth.login_options` slot. See [users](users.md#other-ways-to-sign-in).

#### `Extend\Permissions`

Declares roles, abilities and rules that decide what users may do. Check them with Symfony's `is_granted()`.

```php
new Extend\Permissions()
    ->role('moderator', 'Moderator')
    ->ability('acme-reviews.moderate', 'Moderate reviews', roles: ['moderator', 'editor'])
    ->rule(Reviews\BannedReviewersRule::class),
```

See [permissions](permissions.md#declaring-them).

#### `Extend\Storage`

Declares the disks your extension keeps files on. They work without configuration, as directories under the site's `storage/`, and the site can move each one, e.g. to S3, without your code changing.

```php
new Extend\Storage()
    ->disk('acme-gallery', public: true, label: 'Gallery photos')
    ->disk('acme-gallery-originals', public: false, label: 'Full-size originals'),
```

Start disk names with your extension's ID. Store files with `Quire\Storage\ObjectStore`, and refer to them from your tables with a foreign key to `quire.storage_object (id) ON DELETE RESTRICT`, so they're kept while you use them and cleaned up afterwards. See [storage](storage.md).

#### `Extend\Jobs`

Registers handlers of [background jobs](jobs.md), and schedules jobs:

```php
new Extend\Jobs()
    ->handler(GenerateVariantsHandler::class)
    ->schedule('acme-feeds.fetch', 'every 15 minutes', FetchFeeds::class)
    ->schedule('acme-reports.weekly', '0 6 * * 1', SendWeeklyReport::class, timezone: 'Europe/Berlin'),
```

A job is a message implementing `Quire\Jobs\Job`; dispatch it on the message bus, and a worker handles it. Handlers that `Extend\Services` loads need no `handler()` call when they're marked `#[AsMessageHandler]`.

A schedule's frequency is a cron expression (`30 3 * * *`, `@hourly`) or an interval (`every 15 minutes`, `every 2 hours`, `every 1 day`). Intervals count from midnight UTC, so they fall at the same times on every server; cron times are in the given time zone, or PHP's (usually UTC). The message is created without arguments. Start task names with your extension's ID. Each occurrence runs once, however many workers there are. See [background jobs](jobs.md#scheduled-tasks).

#### Admin pages

Pages of the admin interface are routes in the group `admin`. Their paths are relative to the admin's (`/reviews` is `/admin/reviews`), and Quire lets only users with the ability `quire.admin.access` open them, asking guests to sign in. Extend the admin's layout, so the page has its menu and look:

```php
new Extend\Routes(group: 'admin')
    ->get('/reviews', 'acme_reviews_admin', ReviewsAdminController::class),
```

```twig
{% extends '@quire_admin/layout.html.twig' %}

{% block title %}Reviews{% endblock %}

{% block content %}
    <div class="q-scroll">
        <table class="q-table">…</table>
    </div>
{% endblock %}
```

Use **Quire UI**, the admin's design system, so the page looks like the rest of the admin: classes such as `q-card` (with `q-card--parts` for a panel with a header, a body and a footer), `q-btn`, `q-table`, `q-field`, `q-tag` and `q-notice`, and macros for the content lifecycle (`{% import '@quire_admin/_ui.html.twig' as ui %}{{ ui.status(item.status) }}`). With "Developer details" switched on, the account menu links to **Components** (`/admin/ui`): every component with the markup to copy. Names only a developer needs, e.g. an ID or an environment variable, go through `{{ quire_admin_technical('ACME_API_KEY') }}`: it shows them to people with "Developer details" on, and nothing to others. Quire UI's styles are in cascade layers, so your own stylesheet in the group `admin` always wins over them; use its tokens (`var(--q-accent)`, `var(--q-space-4)`, …) to stay in tune with light, dark and high contrast.

A page that's a task of its own, such as writing or reviewing, can take the whole screen on phones, without the top bar and the menu at the bottom, as the editor and the review do. It then needs its own way back, e.g. a link at the top:

```twig
{% block body_class %}q-admin--task{% endblock %}
```

Keep a page's queries the same however many rows it shows: load what the rows need for all of them at once, e.g. `ContentRepository::findMany($ids)` and `UserRepository::findMany($ids)` (by ID, in one query), or `select()` and `with()` on a content query. The admin's own pages are held to budgets like that (`packages/admin/tests/QueryBudgetTest.php`); `ExtensionTestCase::assertQueryCount()` checks yours.

The [actions](#extendactions) your extension declares are run from its pages like everyone else's, recorded in the audit log with their commands. The admin's intent bar ("Find anything, or say what to do") understands the core's actions in a fixed set of phrases; it finds an extension's content, but doesn't run an extension's actions yet.

The admin's own extender, `Quire\Admin\Extend\Admin`, adds the page to its menu, what waits for moderators to Home, and a card beside it:

```php
use Quire\Admin\Extend\Admin;

new Admin()
    ->menu('acme-reviews', 'Reviews', 'acme_reviews_admin', ability: 'acme-reviews.moderate')
    ->inbox(ReviewsToModerate::class, ability: 'acme-reviews.moderate')
    ->widget(PendingReviewsWidget::class, ability: 'acme-reviews.moderate'),
```

| Method | Purpose |
|--------|---------|
| `menu($id, $label, $route, $parameters, $ability, $section, $order, $group, $synonyms)` | A menu entry, shown to users with `$ability` (if given). `$section` is one of the admin's rail: `general` (Home), `content`, `media`, `users` (People), `activity`, `site` or `extensions` ("More", the default); the entries of a section are tabs above its pages, and those of `site` a list beside them. There, yours are under "Features", or under "For whoever runs the site" with `group: 'operator'`. The label is translated in your extension's domain, and so are `$synonyms`, other words the intent bar finds the page by, e.g. `['ratings', 'stars']`. |
| `settingsOn($route)` | Your settings are on this page of yours, a menu entry in the section `site`, not among the site's. Show them in its template with `{{ quire_admin_settings_card('acme-reviews') }}`, usually below what the page is about. A second argument replaces a setting's sentence, by key, with one your page works out, e.g. who really gets messages while no address is set. Who may not change settings sees the page without the card. Who may change settings but not open the page finds them in General. |
| `settingsPage($label, $order, $synonyms)` | A page under "Features" with your settings, made by the admin, for an extension with settings and no page of its own to show them on; `$synonyms` as for `menu()`. Without this or `settingsOn()`, your settings are in General, under "Other extensions". |
| `inbox($class, $ability)` | Adds to what needs the user: Home's "Needs you", and the count beside Home in the menu. A service implementing `Quire\Admin\Dashboard\InboxProviderInterface`, whose `items()` are `InboxItem`s: a text (with `**…**` around what it's about, e.g. `InboxItem::about($title)`), the one thing to do (a label and a URL), since when it waits, a priority (30 for what others wait for, 20 for what failed, 10 by default), and optionally who it's from, the item's stage, tags and a detail (a tag with the tone `warning` or `danger` marks an item that's from no one). It's asked on every page, so keep it to a query or two. |
| `widget($class, $ability, $order)` | A card on Home, beside what needs the user: a service implementing `Quire\Admin\Dashboard\WidgetInterface`, with a `title()` and the HTML it `render()`s. An empty string hides it. |
| `contentColumn($id, $class, $types, $order)` | A column of the [content lists](admin.md#content), after the built-in ones: a service implementing `Quire\Admin\Content\ContentColumnInterface`. `$types` limits it to content types, e.g. `['product']`. |
| `contentFilter($id, $class, $types, $order)` | A filter of the content lists: a service implementing `ContentFilterInterface`, with a label, the `choices()` and how a choice narrows the query. |
| `contentAction($id, $class, $types, $order)` | An action of the content lists, for an item or the selected ones: a service implementing `ContentActionInterface`. |
| `contentNextStep($id, $class, $types, $order)` | A next step of the content lists' items, e.g. for a transition your extension adds ("Send to translators"): a service implementing `Quire\Admin\Content\NextStepInterface`, which returns a `NextStep` (a label, and a URL or one of the list's actions) or null. The lists ask after their own steps that need someone, and before "Publish". |
| `fieldWidget($name, $class)` | How the editor shows fields whose widget has this name, e.g. those of a [field type](#extendfieldtypes) you add: a service implementing `Quire\Admin\Content\Form\FieldWidgetInterface`. |

Content types, fields and abilities are all the lists need: an extension that only declares a content type gets a list of it in the admin, with no admin code. Columns, filters and actions are for more:

```php
final readonly class RatingColumn implements ContentColumnInterface
{
    public function label(): string { return 'Rating'; }

    // Prepare the list's query once for all its rows, e.g. with select() or with().
    public function query(ContentQuery $query): ContentQuery
    {
        return $query->select('review_count', 'SELECT count(*) FROM acme_review r WHERE r.content_id = c.id');
    }

    // A string is escaped; return a \Twig\Markup for HTML.
    public function value(Content $item): string { return (string) $item->attribute('review_count'); }

    // What choosing the column's heading sorts by; null when it can't sort.
    public function sortBy(): ?string { return 'review_count'; }
}
```

A field type names its widget in `widget()`, e.g. `"acme-maps.location"`; core's widgets are `text`, `textarea`, `markdown`, `number`, `checkbox`, `select` (typed into past about 12 choices), `tags`, `date`, `datetime`, `json`, `relation` (typed into) and `page` (a published page by its title, saved as its ID; e.g. for a string setting). A widget renders the control and reads what was entered:

```php
final readonly class LocationWidget implements FieldWidgetInterface
{
    // Give the control $control->attributes(): its name, id, required and the ARIA attributes the editor's labels, help and errors need.
    public function render(FieldDefinition $field, mixed $value, FieldControl $control): string|\Stringable
    {
        return new Markup(sprintf('<input type="text" %s value="%s" inputmode="decimal">', $control->attributes(), htmlspecialchars(is_string($value) ? $value : '')), 'UTF-8');
    }

    // Throw InvalidInputException for what can't be read; the field type checks the value when it's saved.
    public function value(FieldDefinition $field, mixed $submitted): mixed
    {
        return is_string($submitted) && '' !== $submitted ? $submitted : null;
    }
}
```

Fields can also name one of core's widgets, e.g. `field('summary', 'text', widget: 'markdown')` for a Markdown editor. A widget nothing provides falls back to a text box.

A widget that takes a file implements `Quire\Admin\Content\Form\AcceptsFilesInterface` too. The editor's form is then sent as `multipart/form-data`, and the widget's file input is named after the control with `[file]` appended (`name="{{ control.name }}[file]"`), so the control can send other values beside it. When a file was chosen, `valueWithFile($field, $submitted, $file, $item)` is called instead of `value()`, with the item being edited (null for a new one). Files aren't sent with autosaves and previews.

A widget that has something to do once the item is saved, e.g. for a checkbox beside the value, implements `Quire\Admin\Content\Form\AfterSaveInterface` (experimental). `saved($field, $submitted, $fileSent, $item, $changes)` is called after each save in the editor that isn't an autosave, with the item as stored and, for a published item, the pending changes the value went into. The save stands whatever the widget then does, so check the right to anything beyond it there. It must not change the item or its changes: what the editor does next, e.g. publishing, is for the version it was given. When it throws, that's logged, the person is told, and the editor goes on.

An action changes the item, so the list offers it only on items the user may edit (`ContentAccess::mayEdit()`, which asks rules about the item), and there only when `isAvailable($item)` says so: check the action's own abilities there, e.g. with `Security::isGranted()`, passing the item. When `apply($item)` throws a `ContentActionException`, its message is shown for that item; other exceptions are logged, and the editor sees that something went wrong.

When the admin isn't enabled, `Admin` does nothing, so you don't need to require it. If it may not be installed at all, wrap it in `Extend\Conditional`. Stylesheets and scripts for admin pages go in the group `admin` of [`Extend\Assets`](#extendassets). Scripts can register [Stimulus](https://stimulus.hotwired.dev) controllers on `window.QuireAdmin`, whether they load before or after the admin's: give a function that receives Stimulus's `Controller` class and returns your controller.

```js
(window.QuireAdmin ??= { controllers: [] }).controllers.push(
    ['acme-chart', (Controller) => class extends Controller {
        connect() { this.element.textContent = 'Chart'; }
    }],
);
```

Then `<div data-controller="acme-chart">` on an admin page uses it.

##### Text that isn't saved yet

The admin looks after every form on its pages that's sent with `POST` and has a field to fill in, your extension's too, so nobody loses typed text without a word. A link or another form asks "Leave without saving?" first, and after Back or Forward the text is put back, with a line above the form that says so. It's kept in the browser's tab, for the person who typed it, for at most a day, and never holds passwords, chosen files or hidden fields.

A form needs nothing for this. These attributes change it:

| Attribute | Use it for |
|---|---|
| `<form data-unsaved="off">` | A form that saves by itself, or only carries a selection. It's left alone. |
| `<form data-unsaved="private">` | Text about someone else, e.g. their email address. It asks, and keeps only that something was typed, never what. `data-unsaved-lost` replaces the sentence shown after Back. |
| `<form data-unsaved="rows">` | A form with repeated rows, whose fields go by position. When what it changes has another version by then, the text is shown to copy, not put back into the wrong row. |
| `<input type="hidden" name="version" … data-unsaved-version>` | The version of what the form changes. It's compared, and never put back. |
| `<input type="hidden" … data-unsaved-field>` | A hidden field that holds what a person chose, e.g. in a picker of your own. |
| `<input type="hidden" … data-unsaved-field="context">` | A hidden field your page fills in for what's typed, e.g. the passage a comment is about: kept with it, but not a change on its own. |
| `<form data-unsaved="saves">` | A question before saving, with what the first form sent in its hidden fields: sending it saves that form. |

After a form is sent, its text is forgotten, unless the answer is an error (a status from 400) or the next page says that nothing was saved: an `error` flash message says so, and so does `{% set keep_unsaved = true %}` in a page that asks something first.

A field whose value is put back gets a `change` event. A widget that draws the value itself, e.g. as chips, listens to it and draws again.

#### `Extend\Migrations`

Registers database migrations ([Doctrine Migrations](https://www.doctrine-project.org/projects/doctrine-migrations/en/stable/)) that create and change your extension's tables:

```php
new Extend\Migrations('Acme\\Reviews\\Migrations', __DIR__.'/migrations'),
```

```php
<?php // migrations/Version20261101120000.php

declare(strict_types=1);

namespace Acme\Reviews\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261101120000 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE quire.acme_reviews_review (id SERIAL PRIMARY KEY, content_id UUID NOT NULL REFERENCES quire.content (id) ON DELETE CASCADE, rating SMALLINT NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE quire.acme_reviews_review');
    }
}
```

- Migrations run when the extension is enabled, and when it's updated and the container starts (or when you run `bin/console quire:migrations:migrate`).
- `down()` must undo `up()`: it runs when the extension is disabled with `--purge`.
- Use your own namespace, and keep the directory out of your Composer autoload paths. Doctrine loads migration files itself.
- Create your tables in Quire's `quire` schema and prefix their names with your extension's ID, e.g. `quire.acme_reviews_review`, so they can't clash with other extensions or with the application's tables. Always write the schema in your SQL. See [docs/database.md](database.md).
- Migrations run in dependency order: Quire core first, then extensions in boot order. Your migrations can rely on the tables of the extensions you require. They're kept apart from the application's own migrations (`doctrine:migrations:*`).

#### `Extend\Conditional`

Applies extenders only when a condition holds, for example to integrate with an optional extension:

```php
new Extend\Conditional()
    ->whenExtensionEnabled('acme-seo', fn () => [
        new Extend\Events()->listen(SeoTagsCollected::class, Reviews\AddRatingToSeoTags::class),
    ]),
```

List such extensions under `optional` in your manifest, so they load before yours.

### Reading and writing content

Inject `Quire\Content\ContentWriter` to create and change content. The admin interface, the command line and APIs all use it, so the same rules and events apply everywhere:

```php
use Quire\Content\Command\CreateContent;
use Quire\Content\Command\UpdateContent;
use Quire\Content\Status;

$post = $writer->create(new CreateContent('post', 'Hello world', body: 'My *first* post.'));
$post = $writer->transition($post->id, $post->version, Status::PUBLISH);
$post = $writer->update(new UpdateContent($post->id, $post->version)->title('Hello again')->field('rating', 5));
$writer->trash($post->id, $post->version);
```

Methods that change an item take the version the change is based on, and throw `ContentConflictException` when someone saved the item since. Invalid changes throw `InvalidContentException`, whose `violations` property maps each property (`title`, `slug`, …) to a message. `Quire\Content\ContentRepository` loads items by ID and lists them with `query()` (see [Querying content](content.md#querying-content)), and `Quire\Content\Revision\RevisionRepository` loads their revisions.

#### Pending revisions

To change published content without publishing at once, e.g. to autosave in an editor, write a pending revision with `Quire\Content\Revision\PendingRevisionWriter` and publish it with the content writer (see [pending revisions](content.md#pending-revisions)):

```php
use Quire\Content\Command\UpdatePendingRevision;
use Quire\Content\Revision\Verdict;

$pending = $pendingWriter->create($post->id, authorId: $user->id, message: 'Fix the opening hours');
$pending = $pendingWriter->update(new UpdatePendingRevision($pending->id, $pending->version)->body($markdown)->field('rating', 5));

$pendingWriter->submit($pending->id, $pending->version);                                   // ask for a review
$pendingWriter->review($pending->id, $pending->version, Verdict::Approve, $reviewer->id);   // or RequestChanges, Comment

$post = $writer->publishPendingRevision($pending->id, $pending->version, actorId: $reviewer->id);
```

An editor that was opened a while ago passes the item's version it shows, `create(..., baseVersion: $opened)`: the changes then start from that version, so whatever was published since is kept when they're published, not taken back because the editor's text didn't have it. When that version's revision is gone (see `quire.content.revisions_keep`), `create()` throws `ContentConflictException` rather than guess. A second set of changes by the same author is refused (`PendingRevisionConflictException`, expected version 0), as the admin shows one per author; pass `onlyOne: false` for a workflow that wants several, and `restoreRevision($pending->id, $pending->version, $revisionId)` puts an old version into changes that exist.

Saving accepts work in progress, such as an empty title; the item's rules are checked when the changes are published. Like items, pending revisions have a version: saving, reviewing and publishing take the version the user saw, and throw `PendingRevisionConflictException` if it was saved since, e.g. in another tab. So nobody approves or publishes changes they haven't seen.

`Quire\Content\Revision\PendingRevisionRepository` lists an item's pending revisions (`forContent()`, optionally only one author's), their `reviews()`, and shows what publishing would give: `merge()` returns the merged text and fields and any conflicts, and `preview()` the item with the changes, ready to render in its templates. When the changes conflict with what was published meanwhile, publishing throws `MergeConflictException`. Its `conflicts` are keyed by property like `violations`. Set the resolved values and rebase onto the live version, `->rebase($post->version)`, then publish again.

`$pending->diff()` says what a pending revision changes, and `Quire\Content\Revision\Diff::between(Snapshot::of($old), Snapshot::of($new))` compares any two versions, e.g. two revisions. A diff lists the changed properties, and the body line by line (`bodyLines`) or as a unified diff (`unified()`).

Each change dispatches events from `Quire\Content\Event`:

| Before the change (can cancel or modify it) | After the change |
|---------------------------------------------|------------------|
| `ContentCreating` | `ContentCreated` |
| `ContentUpdating` | `ContentUpdated` |
| `ContentPublishing` | `ContentPublished`, `ContentUnpublished`, `ContentStatusChanged` |
| `ContentDeleting` (to the trash) | `ContentDeleted`, `ContentRestored` |
| `ContentPurging` (permanently) | `ContentPurged` |
| | `PendingRevisionSaved`, `PendingRevisionSubmitted`, `PendingRevisionReviewed`, `PendingRevisionCommented`, `PendingRevisionCommentResolved`, `PendingRevisionDiscarded` |
| `ContentUpdating` (publishing a pending revision) | `ContentUpdated` (its `publishedPendingRevision` set), `PendingRevisionPublished` |

An item made as a copy of another (the admin's "Duplicate", or `new CreateContent(…, copyOf: $source->id)`) has `ContentCreated::$copyOf` set to the source's ID, and the audit log records it as `content.duplicated` rather than `content.created`.

`ContentViewing` is dispatched before an item's page is rendered. Its listeners can add template variables with `$event->set('related', $items)`, or call `$event->deny()` to respond with "404 Not Found".

The "before" events are dispatched inside the change's database transaction, so what their listeners write is saved or rolled back together with it. Call `$event->cancel('Reason')` to stop the change. The "after" events are dispatched once the transaction has committed, so their listeners never act on a change that was rolled back. That makes them the place for side effects such as clearing caches or sending notifications.

```php
#[AsEventListener]
final class RejectSpam
{
    public function __invoke(ContentCreating $event): void
    {
        if (str_contains($event->command->body, 'casino')) {
            $event->cancel('That looks like spam.');
        }
    }
}
```

### Texts and languages

Your extension's texts are in its own translation domain, its ID: `translations/acme-shop+intl-icu.en.yaml`, in ICU MessageFormat, and one file per language next to it (`acme-shop+intl-icu.de.yaml`). Keep to your own domain: a file in another package's domain (`quire-admin+intl-icu.en.yaml`, say) would change that package's texts, and Quire's tests of its own packages refuse it. The admin takes what it shows about your extension from your domain too: the title of your group of settings (`settings.group.acme-shop`) and your [activity log entries](audit.md).

Language codes are canonical, as ICU writes them: `mk`, `pt_BR`, `sr_Latn`.

The text `extension.does` says in a few words what your extension does, for the admin's list of extensions, e.g. `extension.does: 'Star ratings below products'`. Without it, and while the extension is off, the list shows your package's description.

The names of your content types and roles are translated in your domain with their context after a `|`, since a short word reads differently by what it names: `'Product|content type': 'Produkt'`, `'Products|content type': 'Produkte'`, `'Reviewer|role': 'Prüfer'`. In English the text is the key without its context, and a test of Quire's own catalogues checks it. A type's phrases are keyed by their English text, and settings' labels and help by theirs. Print these names in templates with `quire_type_label(type, plural)`, `quire_type_phrase(type, 'new', {count: …})`, `quire_role_label(name)`, `quire_ability_label(name)` and `quire_setting_label(definition)`, or `Quire\Translation\Labels` in PHP: never the declared label, which is English. Your abilities' and settings' labels are translated in your domain too. What core declares for each content type, its abilities and its address settings, reads with the type's name after the text, never inside it: "Publish (Products)", "Item URLs (Products)". So your type only needs its name translated, and the label is the same shape in every language. A translation names its domain as a literal, or through `Labels::domainOf(owner)`. An owner's ID is not its domain: core's is "quire".

`extra.quire.translations` says what your texts are, in a format the translation hub reads too:

```json
"translations": {"version": 1, "source": "en", "delivery": "bundled", "domains": ["acme-shop"]}
```

- `version`: `1`, the version of this format. A version Quire doesn't know is refused.
- `source`: the language your texts are written in; `en` if left out.
- `delivery`: `bundled` (the default) when your translations ship in your package; `hub` when they come from the translation hub as language packages, one per language and version line of yours. A bundled package's texts are never replaced by a language package.
- `domains`: your domains; your ID if left out. With `hub`, list them. `quire` and `quire-…` are Quire's own packages', and Symfony's (`messages`, `security`, `validators`) no package's.

A language package (Composer type `quire-translation`) is data: one language of one package, for one version line of it (`0.5` before 1.0, `2` from 1.0 on), with only `translations/<domain>+intl-icu.<language>.yaml` files of plain texts. Quire loads it over the package's own texts and under the themes' and the site's, so a theme or a site can still change any wording. It's left out, never stopping the site, when it doesn't fit, and `quire:about` says why:
- it carries code (`autoload`, `bin`, `scripts`) or a file that isn't one of its texts;
- a text isn't plain (a YAML tag, a number);
- the package it translates isn't installed, is on another version line, or ships its own translations (`bundled`);
- it names a domain of another package;
- another language package translates the same package into the same language.

### Sending email

Send email with `Quire\Mail\Mailer` and a `Quire\Mail\Mail`: one recipient, templates in your namespace (an `.html.twig` and a `.txt.twig`), a translated subject. Every email comes from the site's sender and is rendered when you send it, in its language; `send()` throws `MailNotConfiguredException` when the site sends no email. Emails to addresses visitors type follow [the rules for emails that go to visitors](mail.md#rules-for-emails-that-go-to-visitors). See [mail](mail.md).

### Reading the time

Read the current time from `Psr\Clock\ClockInterface`, injected, rather than `new \DateTimeImmutable()`, `time()` or the database's `now()`; in templates, `quire_now()` rather than `"now"`:

```php
public function __construct(private ClockInterface $clock) {}

$since = $this->clock->now()->modify('-7 days');
$this->connection->executeStatement('UPDATE quire.acme_review SET read_at = ? WHERE id = ?', [$this->clock->now()->format('Y-m-d H:i:s.uP'), $id]);
```

```twig
© {{ quire_now()|date('Y') }}
```

Quire reads the time from this one clock everywhere, so your extension's times agree with core's, and a test can set it: with Symfony's `ClockSensitiveTrait`, `self::mockTime('2026-06-15 12:00')` sets the time for Quire and your extension at once.

### Recording actions in the audit log

Core records its own actions in the [audit log](audit.md). Record your extension's with `Quire\Audit\AuditLog::record()`, with the console command that does the same when there is one, and describe them for the admin with a translation: see [recording an extension's actions](audit.md#recording-an-extensions-actions).

### Testing your extension

`quire/testing` runs your extension in a small Quire application, so you can test it in its own repository, without a site around it:

```bash
composer require --dev quire/testing
```

```php
<?php // tests/ReviewsTest.php

declare(strict_types=1);

namespace Acme\Reviews\Tests;

use Quire\Testing\ExtensionTestCase;

final class ReviewsTest extends ExtensionTestCase
{
    // Your extension, plus any extensions it requires.
    protected static array $extensions = ['acme-comments', 'acme-reviews'];

    public function testListsReviews(): void
    {
        $this->setSetting('acme-reviews.per_page', 5);

        $this->client->request('GET', '/reviews');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Reviews');
    }
}
```

What `ExtensionTestCase` does for you:

- **Enables exactly the listed extensions** in a minimal application that doesn't use the host site's configuration, so tests behave the same everywhere. The package you're developing counts as installed, even though Composer never lists a project inside itself.
- **Prepares the database:** before the first test it creates the test database (your `DATABASE_URL` with `_test` added to the name) and runs Quire's migrations: core's and those of the enabled extensions.
- **Isolates tests:** each test runs in a database transaction that's rolled back afterwards, so tests never see each other's data. The transaction spans all requests a test makes with `$this->client`.

It extends Symfony's `WebTestCase`, so all its assertions work (`assertResponseIsSuccessful()`, `assertSelectorTextContains()`, …). It adds:

| Method | Purpose |
|--------|---------|
| `$this->client` | A browser for the test application |
| `setSetting($key, $value)` / `settings()` | Change or read settings, for this test only |
| `connection()` | The database connection, e.g. to insert test data |
| `service($class)` | Any service from the container |
| `runJobs()` | Runs the [background jobs](jobs.md) waiting in the queue, as a worker would, and returns how many ran |
| `assertExtensionRunning($id)` | Fails with the reason if an extension can't run, e.g. a missing requirement |
| `assertQueryCount($n, $callback)` | Runs the callback and fails if it didn't make exactly `$n` database queries, listing them. Use it to check that a listing doesn't make a query per item. |
| `signIn($roleOrUser)` / `signOut()` | Signs the browser in: `signIn('editor')` as a user named "Editor" with that role (created if there's none), or `signIn($user)` as that user |
| `createUser($name, $roles)` | A user with the password `ExtensionTestCase::PASSWORD`, or none with `password: null` |
| `content($type, $title)` | Content in the state a test needs, through the same writer as the admin: `->body()`, `->fields()`, `->by($user)`, `->parent()`, `->published($at)`, `->scheduled($at)`, `->archived()`, `->trashed()`, then `->create()` |
| `changes($item)` | Changes to a published item that aren't live yet: `->title()`, `->body()`, `->by($user)`, `->submitted()`, `->approvedBy($user)`, `->changesRequestedBy($user, $why)`, `->scheduled($at)`, then `->create()` |
| `audited($action)` / `assertAudited($action, $subjectId)` | What the [audit log](audit.md) recorded during this test, whatever earlier tests left |

```php
public function testEditorsSeeTheirDrafts(): void
{
    $editor = $this->signIn('editor');
    $draft = $this->content('post', 'Mine')->by($editor)->create();
    $this->content('post', 'Live')->published()->create();

    $this->client->request('GET', '/reviews/drafts');

    self::assertSelectorTextContains('li', 'Mine');
    $this->assertAudited('content.created', $draft->id);
}
```

A type with [`urls()`](#extendcontenttype) proves its URLs and routes agree with the `Quire\Testing\ContentUrlsContract` trait: `assertUrlsServeTheirItems($items, $nearMisses)` requests each item's URL and expects that item, marked as the request's content, and expects 404 for each path one segment off it (another version, product or page) that `$nearMisses` returns. It also fails when a permalink pattern claims the URL for another item, and when a page says noindex (a robots meta tag or `X-Robots-Tag`) though its item is listed, or doesn't though it isn't. *Experimental.*

For pages your extension adds to the [admin](admin.md), extend `Quire\Testing\AdminTestCase` instead. It enables `quire-admin` and adds `formToken($page)` (the CSRF token of a form, for requests built by hand), `assertNotice($type, $text)` and `assertCommandShown($page, $command)`.

**A realistic site:** `bin/console quire:demo:seed` fills an empty site with "Tournament News", the site of the admin's designs. It has people in every role and state, posts in two languages, this week's schedule, changes waiting for review and a month of activity, and it's the same every run. Sign in as `ada` (admin), `grace` or `kim` (editors), with the password `correct-horse-42`. `--full` makes it the size of a real site: 2,140 posts and 312 people. In tests, `$this->service(DemoSite::class)->seed()` does the same. To have the command in your own site's development environment, register it there:

```yaml
# config/services_dev.yaml
services:
    Quire\Testing\Demo\DemoSite: { autowire: true }
    Quire\Testing\Demo\SeedDemoCommand: { autowire: true, autoconfigure: true }
```

Set `DATABASE_URL` for your tests, for example in `phpunit.dist.xml`:

```xml
<php>
    <env name="DATABASE_URL" value="postgresql://app:password@127.0.0.1:5432/app?serverVersion=18" />
</php>
```

### Customising a site without an extension

The `extend.php` in the project root works exactly like an extension's, and runs after all of them. Use it for site-specific changes that don't deserve their own package.

### What an extension adds

`Quire\Extension\ExtensionContributions::of($id)` tells what an extension (or theme, or `core`) adds to the site, as it was built: content types and the fields it adds to others' types, field types, settings, preferences, abilities and roles, pages per route group, content checks, actions, scheduled tasks, and whether it keeps data of its own (migrations). The admin's extension cards say it from this.

### After enabling or disabling extensions

Extensions are compiled into the application, so it must be rebuilt after the enabled extensions change. Quire does this for you:

- **On the machine where you run `quire:extension:enable` or `disable`,** the command rebuilds the application, runs migrations and gracefully restarts the PHP workers. The change is live when the command finishes.
- **On other machines** (when several servers share the database), each PHP worker checks every few seconds whether the enabled extensions changed. When they did, the machine rebuilds in the background and restarts its workers, usually within 5–10 seconds. Requests keep being served meanwhile.

You can run the same refresh by hand with `bin/console quire:app:refresh`. Its output from automatic runs is logged to `var/log/quire-refresh.log`.

`/_quire/health` reports a failing `extensions` check while the running application doesn't match the enabled extensions. `quire:about` warns about a content type made in the admin that the build left out, e.g. because an extension it needs was disabled.

When extensions are pinned in configuration, nothing changes at runtime, so none of this applies.
