# Changelog

Every release of Quire, newest first: what it brings, the security fixes, and what to do when updating. The format is [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and Quire follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html): before 1.0, a minor release may break things and a patch only fixes them.

<!-- Made from docs/releases/<version>.md by "php .github/feed.php --changelog > CHANGELOG.md": change those files, not this one. A test checks it's up to date. -->

## [0.7.0] - 2026-12-29

A site's owner now does far more in the admin: content types, forms, menus and media, all without code. And updating Quire is all a site needs to stay current.

### In the admin

- **A media library:** browse, search and filter files; upload by choosing, dropping or pasting; alt text in each language; see where a file is used; replace it everywhere, or delete it with a way back for 30 days. Everything also works without JavaScript. In the editor, choose a file from the library or keep an upload in it. See docs/media.md.
- **Content types and forms made in the admin:** add one, change its fields, rename them and keep their values, or retire them. Every change is checked before it's applied. See docs/extensions.md and docs/forms.md.
- **The site's menus:** edit each menu the theme draws as a shared draft, with a mouse, the keyboard or no JavaScript, preview it on the site, publish it and undo that.
- **An editor that follows the item's kind:** it shows the fields of the chosen kind, and keeps the values of the others. The bar always says where the item stands, on phones too. "Preview" opens what's on screen in a new tab. New: Unpublish and Duplicate, each with an undo. Long lists are typed into.
- **Site, in plain words:** it starts with an overview of what needs attention. Each feature's settings are on the feature's own page. Lowering a setting that deletes data says what will be deleted, and asks.
- **Ctrl K** finds a setting or page in your own words and sets it ("set posts per page to 20"), with an undo.
- **Protected permissions** (e.g. exporting personal data) are given and taken back in the admin, with the password, an email to the security contact and an entry that stays. See docs/permissions.md.
- **Refusals say why:** which permission is missing, and who can give it.
- **After signing in,** whoever may use the admin lands there.

### New packages

- **`quire/site`** brings PHP's requirements, Symfony and everything else a site runs on, in the versions Quire is tested with. A site's `composer.json` names only Quire's packages, so updating Quire updates them all.
- **`quire/media`:** file fields for images and PDFs, and the library. Images are stored without their metadata; PDFs and private files go only to those who may see the item.
- **`quire/seo`:** a live `/sitemap.xml` and `/robots.txt`.
- **`quire/search`:** a search page with filters by kind, only over what the visitor may see.
- **`quire/forms`** (experimental): forms in code or made in the admin. Each field says how long its values are kept, and a daily job deletes them. A form can mail a link to a file.
- **`quire/newsletter`** (experimental): a list people join by confirming an email, issues written in the admin, and one-press unsubscribing. It needs a separate mail transport, `MAILER_BULK_DSN`.

### For the site

- **Requests for a person's data:** answer them in the admin, with a copy by email or an erasure, after the person confirms. See docs/personal-data.md.
- **An Atom feed** for each content list, at its address plus `/feed.atom`.
- **`/.well-known/security.txt`** from the site's settings, with a warning before it expires.
- **`[[privacy_when service="…"]]`** shows a part of the privacy notice only while that service runs.
- **Items without a page of their own:** a whole type, or one item. They can still be listed and linked to.
- **An unused stored file is kept for the whole grace period** from when nothing uses it.

### For themes and extensions

- **Themes:** menus declared in the manifest (`theme.menus`), `quire_navigation(menu)` with levels, `parent_stylesheets: false`, the blocks and variables `favicon`, `color_scheme` and `body_class`, and `quire_consent_settings({state: false})`. The classes Quire prints are listed in docs/themes.md as public API.
- **Sites** list the extensions they need in `extra.quire.requires`: those are enabled from the first build and can't be disabled.
- **Mail:** `Quire\Mail\Mailer` sends templated emails, rendered when they're sent. See docs/mail.md.
- **Shortcodes** can have a body: `[[name]]…[[/name]]`.
- **Content types:** `group()` with `onlyWhen:`, `pages(false)`, and, experimental, `managed()`, `urls()` and `versionedBy()`.
- **Settings:** `define()` takes `min`, `max`, `format`, `onlyWhen`, `lowering`, `unlimited` and `synonyms`; `Admin::settingsOn()` and `settingsPage()` say where they're shown.
- **Permissions:** `RefusesEveryoneInterface`, `MissingAbilityException`, `Access::require()` and `why:` on `ability()`.
- **Personal data** (experimental): an extension takes part in exports and erasures with two interfaces.
- Quire runs on Symfony 8.2. The admin's JavaScript comes with Quire: a build downloads none from a CDN.

### Changed in a way that can break a site

- **Quire keeps server contract 3:** Quire Server before 0.10.0 refuses this version.
- **The classes Quire and the default theme print have new names.**
- **Links to items:** `quire_url()` can be null, and `Permalinks::url()` and `path()` can throw.
- **Symfony's security packages 8.2 are required,** and releases of Symfony, Twig, commonmark, flysystem, email-validator and nette/utils with known vulnerabilities are refused.
- **Field groups with a condition** depend on one field: a type with more is refused when the site is built.
- **A menu deeper than the theme draws it** is refused.

### Fixed

- **Rate limits** count requests that arrive at the same time. On several servers, give the limits a store they all share (docs/docker.md).
- **Backups of sites whose `composer.json` requires extensions** can be restored, also those made before this release.
- **Restoring a backup** no longer sends emails again or repeats jobs.
- **Search snippets** mark only the words that were found, even in a text that holds the marks itself.
- **After a cookie choice made with the mouse,** the page stays where it was.
- **The default theme's lists of a page's children and neighbors** stop at 100 instead of 10.
- **An application's stateless firewalls** get no session from Quire.

### Security fixes

- **GHSA-52xh-4xf2-fh4w** (low, quire/core): Requests sent at the same time could exceed the rate limits, such as sign-in throttling
- **GHSA-8fc8-4g95-gg3h** (high, egulias/email-validator): Quadratic CPU use in RFCValidation on long Unicode domain labels
- **GHSA-gqww-hx7q-rvqm** (high, egulias/email-validator): SMTP command injection through an unfolded CRLF in a quoted local part, a comment and a domain literal
- **GHSA-3jp3-hwvj-8g9p** (moderate, league/commonmark): About 32 KB of Markdown exhausts the memory: the limits on table cells and placeholders can be sidestepped
- **GHSA-5gh6-chcf-gvwv** (moderate, league/commonmark): Denial of service through unlimited fetching in the Embed extension
- **CVE-2026-102601** (low, league/flysystem): Flysystem: WhitespacePathNormalizer's control-character (CorruptedPathDetected) check is bypassed by malformed UTF-8 in the path, affecting every adapter
- **GHSA-hccp-p4jh-xqp3** (low, nette/utils): Quadratic-time (O(n^2)) denial of service in Strings::toAscii() / webalize()
- **CVE-2026-149635** (high, symfony/cache): RedisAdapter Connects Without TLS to the Master Returned by Redis Sentinel, Sending the Password in Clear
- **CVE-2026-149637** (high, symfony/cache): RedisAdapter Connects Without TLS to Redis Cluster Nodes, Sending the Password in Clear
- **CVE-2026-123824** (low, symfony/config): XXE (Local File Read) in Config `XmlUtils::parse()` via `validateOnParse = true`
- **CVE-2026-149630** (moderate, symfony/error-handler): "`{exception}`" in Exception Messages Makes ErrorListener and ErrorHandler Log the Whole Exception Once per Occurrence
- **CVE-2026-135803** (high, symfony/filesystem): Filesystem Path Treats Any Prefix Before "`://`" as a Root, Letting Paths Escape Their Base Directory
- **CVE-2026-149621** (low, symfony/framework-bundle): RedirectController Lets the Kept Query String Choose the Host of the Redirection: Incomplete Fix for CVE-2026-133754
- **CVE-2026-149645** (low, symfony/html-sanitizer): A Comma Before an Empty Port Hides Unchecked URLs in the srcset Attributes Kept by HtmlSanitizer: Incomplete Fix for CVE-2026-121949
- **CVE-2026-151727** (low, symfony/html-sanitizer): HtmlSanitizer Keeps the SVG Animations That Set a javascript: Link
- **CVE-2026-151731** (low, symfony/html-sanitizer): HtmlSanitizer Ignores dropElement() and blockElement() for Elements of Another Context When the Default Action Is Allow
- **CVE-2026-151732** (low, symfony/html-sanitizer): HtmlSanitizer Applies No URL Policy to xlink:href on PHP 8.4 and Higher: Incomplete Fix for CVE-2026-48761
- **CVE-2026-151736** (high, symfony/html-sanitizer): Unclosed Formatting Elements Make HtmlSanitizer Exhaust the Memory on PHP 8.4 and Higher
- **CVE-2026-149624** (moderate, symfony/http-client): AmpHttpClient Checks the Pinned Public Key on the First Connection Only, Accepting Any Key on Retries and Redirects
- **CVE-2026-149625** (moderate, symfony/http-client): CachingHttpClient Makes the Client It Decorates Ignore Its Own Default Options, Like Certificate Pinning or a Proxy
- **CVE-2026-149626** (low, symfony/http-client): Percent-Encoded Hosts Let NoPrivateNetworkHttpClient Connect to Internal Hosts, Allowing Port Enumeration: Incomplete Fix for CVE-2024-50342
- **CVE-2026-149634** (moderate, symfony/http-client): NativeHttpClient Can Send the Credentials of Its Proxy to HTTPS Servers
- **CVE-2026-149651** (moderate, symfony/http-client): Redirects Followed by NoPrivateNetworkHttpClient Can Read the Template Vars of the Client It Decorates
- **CVE-2026-149652** (moderate, symfony/http-client): HttpClient Can Smuggle a Request When a Multipart Body Forwards a Downloaded Response
- **CVE-2026-151737** (moderate, symfony/http-client): Psr18Client, HttplugClient and GuzzleHttpHandler Can Smuggle a Request When a Request Body Forwards a Downloaded Response
- **CVE-2026-151740** (high, symfony/http-client): GuzzleHttpHandler Sends the Default Credentials of Its Client to Other Origins on Long Redirect Chains
- **CVE-2026-151741** (moderate, symfony/http-client): GuzzleHttpHandler Drops `CURLOPT_PINNEDPUBLICKEY`, Sending Requests Without Checking the Pinned Public Key
- **CVE-2026-149601** (moderate, symfony/http-foundation): Session Handlers That Don't Lock Let a Concurrent Request Recreate a Session Destroyed by a Logout
- **CVE-2026-149602** (moderate, symfony/http-foundation): Malformed or Long Values in a Trusted Forwarded Header Let Clients Choose Their IP
- **CVE-2026-149603** (high, symfony/http-foundation): Crafted Multipart Requests Make FileBag Create Uploaded Files That Point to Any Server File
- **CVE-2026-149622** (moderate, symfony/http-foundation): Trusted Forwarded Headers Sent on Several Lines Let Clients Choose Their IP
- **CVE-2026-149628** (high, symfony/http-foundation): Parameter Names That PHP Reads Differently Let Clients Change URIs Signed by UriSigner
- **CVE-2026-150267** (low, symfony/http-foundation): Sessions Encrypted with SodiumMarshaller Are Stored in Plaintext When PHP Only Updates Their Timestamp
- **CVE-2026-151222** (moderate, symfony/http-foundation): Query Strings That PHP and Request::getUri() Read Differently Let Clients Poison the HttpCache Entry of Another URL
- **CVE-2026-151726** (high, symfony/http-foundation): PdoSessionHandler Drops the TLS Options of PostgreSQL URLs, Sending the Password in Clear to an Attacker on the Network Path
- **CVE-2026-149617** (high, symfony/http-kernel): HttpCache Processes ESI Tags Found in CDATA Sections, Letting Clients Exhaust the Server or Inject Markup
- **CVE-2026-149618** (moderate, symfony/http-kernel): HttpCache's `default_ttl` Option Makes Responses Marked Private Public and Serves Them to Other Clients
- **CVE-2026-149623** (moderate, symfony/http-kernel): Conditional Requests of a Client Make HttpCache Serve an Outdated Response to Everyone
- **CVE-2026-149630** (moderate, symfony/http-kernel): "`{exception}`" in Exception Messages Makes ErrorListener and ErrorHandler Log the Whole Exception Once per Occurrence
- **CVE-2026-149636** (moderate, symfony/http-kernel): Malformed Payloads Exhaust the Memory While the Serializer Collects Denormalization Errors
- **CVE-2026-149646** (moderate, symfony/http-kernel): Colliding xxh128 Digests Let One Response Body Replace the Body of Another URL in the HttpCache Store
- **CVE-2026-150097** (moderate, symfony/http-kernel): A `#[Cache]` Attribute Declared Before `#[IsGranted]` Lets Conditional Requests Skip the Access Check
- **CVE-2026-149610** (moderate, symfony/mailer): Bare Line Feeds in Messages Let SmtpTransport Send Content as SMTP Commands
- **CVE-2026-151733** (low, symfony/mailer): S/MIME Encrypted Messages Reveal Their Blind Copies to the Other Recipients
- **CVE-2026-149604** (high, symfony/mime): Invalid UTF-8 in an Email Header Makes Mime Exhaust the Memory of the Process
- **CVE-2026-149605** (high, symfony/mime): Crafted Display Names Make Mime Backtrack for Seconds When Rendering an Email
- **CVE-2026-149606** (high, symfony/mime): Long Runs of White Space in Email Headers Make Mime Take Quadratic Time
- **CVE-2026-149607** (moderate, symfony/mime): Mime Sends Emails to Another Domain When a Valid Address Has Angle Brackets in Its Local Part
- **CVE-2026-149608** (low, symfony/mime): DkimSigner Doesn't Sign the Headers of the Body Part, Letting Recipients Change What a Signed Email Shows
- **CVE-2026-46644** (low, symfony/polyfill-intl-idn): symfony/polyfill-intl-idn accepts xn-- labels whose Punycode payload decodes to ASCII-only: insecure equivalence
- **CVE-2026-149619** (moderate, symfony/routing): Routes Made Only of Optional Variables Match URLs With an Empty First Segment, Bypassing `access_control` Rules
- **CVE-2026-149620** (moderate, symfony/routing): Localized Routes Spelled With `{!_locale}` Match Any Locale, Bypassing `access_control` Rules
- **CVE-2026-149621** (low, symfony/routing): RedirectController Lets the Kept Query String Choose the Host of the Redirection: Incomplete Fix for CVE-2026-133754
- **CVE-2026-149612** (moderate, symfony/security-bundle): Login Links and Signature-Based Remember-Me Cookies Accept Each Other's Signatures
- **CVE-2026-149632** (high, symfony/security-bundle): Remember-Me Cookies Log In the User of Another User Provider That Has the Same Identifier
- **CVE-2026-149650** (moderate, symfony/security-bundle): Security::login() Doesn't Migrate the Session When a Stateless Firewall Already Authenticated the User, Allowing Session Fixation
- **CVE-2026-149612** (moderate, symfony/security-core): Login Links and Signature-Based Remember-Me Cookies Accept Each Other's Signatures
- **CVE-2026-149627** (low, symfony/security-core): Impersonating a User From a Remember-Me Login Grants `IS_AUTHENTICATED_FULLY`
- **CVE-2026-151742** (moderate, symfony/security-core): Compiled Security Expressions Miss Parentheses, Granting Access to Guests With Some Rules
- **CVE-2026-149629** (moderate, symfony/security-http): Logins After the Session Was Saved Keep the Session ID Sent by the Client, Allowing Session Fixation
- **CVE-2026-149632** (high, symfony/security-http): Remember-Me Cookies Log In the User of Another User Provider That Has the Same Identifier
- **CVE-2026-151728** (moderate, symfony/security-http): Security::logout() Doesn't Destroy a Session That the Application Saved Before
- **CVE-2026-151739** (low, symfony/security-http): `#[IsCsrfTokenValid]` Isn't Checked by Kernels That Don't Dispatch Events Named After Controller Attributes
- **CVE-2026-123792** (high, symfony/yaml): Exponential and Quadratic Parse Times in the YAML Parser Let a Single Document Hold a Process
- **CVE-2026-156285** (low, twig/twig): Blocks of embed tags ignore the strategy of an enclosing autoescape tag
- **CVE-2026-156286** (low, twig/twig): Macros, and blocks defined in macros, ignore the strategy of an enclosing autoescape tag
- **CVE-2026-156287** (high, twig/twig): Sandbox bypass when renders that use the `sandbox` tag or a sandboxed `include()` run interleaved
- **CVE-2026-156288** (moderate, twig/twig): Sandbox `__toString()` policy bypass via the array union and arithmetic operators

### Upgrading

A new minor version: sites require `^0.6`, so they move to it only when told. The classes themes style, links to items and some of the PHP API changed: check a theme or extension of your own against the lists below first.
- Sites run by Quire Server: update the server to 0.10.0 or later first (0.7 keeps server contract 3, which earlier servers refuse), then `quire-server site:update <site> --to=0.7.0`. The server changes the site's `composer.json` and the skeleton's files, and runs the migrations.
- Other sites: in the site's `composer.json`, remove the `php`, `ext-*`, `doctrine/*` and `symfony/*` lines Quire came with from `require`, and `extra.symfony.require`: `quire/site` requires them now. Lines you added stay. Then `composer require -W "quire/site:^0.7" "quire/core:^0.7" "quire/admin:^0.7" "quire/theme-default:^0.7"` (and `"quire/privacy:^0.7" "quire/analytics:^0.7"` where they're installed, `composer require --dev "quire/testing:^0.7"` where it's used), take over the skeleton's changes to `compose.yaml` (the label `com.quirecms.contract: "3"`) and `compose.prod.yaml` (`MAILER_BULK_DSN`), rebuild, and run `bin/console quire:migrations:migrate`.
- A site on 0.7.0-rc.1: `composer update "quire/*"`, or `quire-server site:update <site> --to=0.7.0`. Nothing changed since rc.1.
- An application that Quire is one part of keeps requiring `quire/core`, without `quire/site`. It needs Symfony's security packages 8.2.
- Extensions and themes: require `"quire/core": "^0.7"`.
- New sites also get `quire/seo` (sitemap, robots.txt) and `quire/search`. Existing sites don't: `composer require` them and enable them in the admin.
- Give one person the right to give out protected permissions, once: `bin/console quire:permissions:give <user> quire.permissions.grant_strict`. Until then only the command line can. If your site gave a protected permission to the whole Admin role, nobody can be made an admin in the admin until you move it to people: `quire:permissions:give <user> <permission>`, then `quire:permissions:revoke admin <permission>`.

What changes for themes:
- **The classes Quire prints start with `quire-`,** and the default theme's own with `qd-`. docs/themes.md, "Renamed in 0.7", lists each old name with its new one. There are no aliases.
- **`quire_url(item)` is null for an item without a page of its own.** Link an item only when it has a URL; `quire:theme:lint` finds the places.
- **Translations you override:** "Runs on {quire}" is now "This site runs on {quire}"; "Code" and "Code: {language}" are "Code {number}" and "Code {number}: {language}"; "e-mail" is "email" in English keys; the editor's status texts changed.

What changes for extensions:
- **`Permalinks::url()` and `path()` throw `NoPageException`** for an item without a page. Ask `hasPage()` first.
- **An extension that adds a field of another extension's type must require that extension.**
- **The sender setting's constant** is `Quire\Mail\MailSettings::FROM`, before `AccountSettings::MAIL_FROM`.
- **`NavigationProviderInterface`** takes the menu and the language: `items(string $menu, string $locale)`.
- **Constructors of `Permissions`, `SiteRoles`, `UserWriter`, `SettingsTransfer`, `Delegation`, `MailSetup` and `FormThrottle` take more arguments.** Only code that constructs them by hand is affected.
- **The editor's inline preview is gone,** with its route `POST /admin/content/{type}/preview`.

What changes in texts written in Markdown:
- **`[^1]:text` without a space is a footnote.** When nothing refers to it, it's left out of the page without an error. Write `\[^1]:text` to show it as it is.
- **Bold and italics beside `~`** work as on GitHub: `3*~5* hotels` now has emphasis.

## [0.7.0-rc.1] - 2026-12-29

A site's owner now does far more in the admin: content types, forms, menus and media, all without code. And updating Quire is all a site needs to stay current. This is a release candidate: try it, don't run production sites on it.

### In the admin

- **A media library:** browse, search and filter files; upload by choosing, dropping or pasting; alt text in each language; see where a file is used; replace it everywhere, or delete it with a way back for 30 days. Everything also works without JavaScript. In the editor, choose a file from the library or keep an upload in it. See docs/media.md.
- **Content types and forms made in the admin:** add one, change its fields, rename them and keep their values, or retire them. Every change is checked before it's applied. See docs/extensions.md and docs/forms.md.
- **The site's menus:** edit each menu the theme draws as a shared draft, with a mouse, the keyboard or no JavaScript, preview it on the site, publish it and undo that.
- **An editor that follows the item's kind:** it shows the fields of the chosen kind, and keeps the values of the others. The bar always says where the item stands, on phones too. "Preview" opens what's on screen in a new tab. New: Unpublish and Duplicate, each with an undo. Long lists are typed into.
- **Site, in plain words:** it starts with an overview of what needs attention. Each feature's settings are on the feature's own page. Lowering a setting that deletes data says what will be deleted, and asks.
- **Ctrl K** finds a setting or page in your own words and sets it ("set posts per page to 20"), with an undo.
- **Protected permissions** (e.g. exporting personal data) are given and taken back in the admin, with the password, an email to the security contact and an entry that stays. See docs/permissions.md.
- **Refusals say why:** which permission is missing, and who can give it.
- **After signing in,** whoever may use the admin lands there.

### New packages

- **`quire/site`** brings PHP's requirements, Symfony and everything else a site runs on, in the versions Quire is tested with. A site's `composer.json` names only Quire's packages, so updating Quire updates them all.
- **`quire/media`:** file fields for images and PDFs, and the library. Images are stored without their metadata; PDFs and private files go only to those who may see the item.
- **`quire/seo`:** a live `/sitemap.xml` and `/robots.txt`.
- **`quire/search`:** a search page with filters by kind, only over what the visitor may see.
- **`quire/forms`** (experimental): forms in code or made in the admin. Each field says how long its values are kept, and a daily job deletes them. A form can mail a link to a file.
- **`quire/newsletter`** (experimental): a list people join by confirming an email, issues written in the admin, and one-press unsubscribing. It needs a separate mail transport, `MAILER_BULK_DSN`.

### For the site

- **Requests for a person's data:** answer them in the admin, with a copy by email or an erasure, after the person confirms. See docs/personal-data.md.
- **An Atom feed** for each content list, at its address plus `/feed.atom`.
- **`/.well-known/security.txt`** from the site's settings, with a warning before it expires.
- **`[[privacy_when service="…"]]`** shows a part of the privacy notice only while that service runs.
- **Items without a page of their own:** a whole type, or one item. They can still be listed and linked to.
- **An unused stored file is kept for the whole grace period** from when nothing uses it.

### For themes and extensions

- **Themes:** menus declared in the manifest (`theme.menus`), `quire_navigation(menu)` with levels, `parent_stylesheets: false`, the blocks and variables `favicon`, `color_scheme` and `body_class`, and `quire_consent_settings({state: false})`. The classes Quire prints are listed in docs/themes.md as public API.
- **Sites** list the extensions they need in `extra.quire.requires`: those are enabled from the first build and can't be disabled.
- **Mail:** `Quire\Mail\Mailer` sends templated emails, rendered when they're sent. See docs/mail.md.
- **Shortcodes** can have a body: `[[name]]…[[/name]]`.
- **Content types:** `group()` with `onlyWhen:`, `pages(false)`, and, experimental, `managed()`, `urls()` and `versionedBy()`.
- **Settings:** `define()` takes `min`, `max`, `format`, `onlyWhen`, `lowering`, `unlimited` and `synonyms`; `Admin::settingsOn()` and `settingsPage()` say where they're shown.
- **Permissions:** `RefusesEveryoneInterface`, `MissingAbilityException`, `Access::require()` and `why:` on `ability()`.
- **Personal data** (experimental): an extension takes part in exports and erasures with two interfaces.
- Quire runs on Symfony 8.2. The admin's JavaScript comes with Quire: a build downloads none from a CDN.

### Changed in a way that can break a site

- **Quire keeps server contract 3:** Quire Server before 0.10.0 refuses this version.
- **The classes Quire and the default theme print have new names.**
- **Links to items:** `quire_url()` can be null, and `Permalinks::url()` and `path()` can throw.
- **Symfony's security packages 8.2 are required,** and releases of Symfony, Twig, commonmark, flysystem, email-validator and nette/utils with known vulnerabilities are refused.
- **Field groups with a condition** depend on one field: a type with more is refused when the site is built.
- **A menu deeper than the theme draws it** is refused.

### Fixed

- **Backups of sites whose `composer.json` requires extensions** can be restored, also those made before this release.
- **Restoring a backup** no longer sends emails again or repeats jobs.
- **Search snippets** mark only the words that were found, even in a text that holds the marks itself.
- **After a cookie choice made with the mouse,** the page stays where it was.
- **The default theme's lists of a page's children and neighbors** stop at 100 instead of 10.
- **An application's stateless firewalls** get no session from Quire.

### Security fixes

- **GHSA-52xh-4xf2-fh4w** (low, quire/core): Requests sent at the same time could exceed the rate limits, such as sign-in throttling
- **GHSA-8fc8-4g95-gg3h** (high, egulias/email-validator): Quadratic CPU use in RFCValidation on long Unicode domain labels
- **GHSA-gqww-hx7q-rvqm** (high, egulias/email-validator): SMTP command injection through an unfolded CRLF in a quoted local part, a comment and a domain literal
- **GHSA-3jp3-hwvj-8g9p** (moderate, league/commonmark): About 32 KB of Markdown exhausts the memory: the limits on table cells and placeholders can be sidestepped
- **GHSA-5gh6-chcf-gvwv** (moderate, league/commonmark): Denial of service through unlimited fetching in the Embed extension
- **CVE-2026-102601** (low, league/flysystem): Flysystem: WhitespacePathNormalizer's control-character (CorruptedPathDetected) check is bypassed by malformed UTF-8 in the path, affecting every adapter
- **GHSA-hccp-p4jh-xqp3** (low, nette/utils): Quadratic-time (O(n^2)) denial of service in Strings::toAscii() / webalize()
- **CVE-2026-149635** (high, symfony/cache): RedisAdapter Connects Without TLS to the Master Returned by Redis Sentinel, Sending the Password in Clear
- **CVE-2026-149637** (high, symfony/cache): RedisAdapter Connects Without TLS to Redis Cluster Nodes, Sending the Password in Clear
- **CVE-2026-123824** (low, symfony/config): XXE (Local File Read) in Config `XmlUtils::parse()` via `validateOnParse = true`
- **CVE-2026-149630** (moderate, symfony/error-handler): "`{exception}`" in Exception Messages Makes ErrorListener and ErrorHandler Log the Whole Exception Once per Occurrence
- **CVE-2026-135803** (high, symfony/filesystem): Filesystem Path Treats Any Prefix Before "`://`" as a Root, Letting Paths Escape Their Base Directory
- **CVE-2026-149621** (low, symfony/framework-bundle): RedirectController Lets the Kept Query String Choose the Host of the Redirection: Incomplete Fix for CVE-2026-133754
- **CVE-2026-149645** (low, symfony/html-sanitizer): A Comma Before an Empty Port Hides Unchecked URLs in the srcset Attributes Kept by HtmlSanitizer: Incomplete Fix for CVE-2026-121949
- **CVE-2026-151727** (low, symfony/html-sanitizer): HtmlSanitizer Keeps the SVG Animations That Set a javascript: Link
- **CVE-2026-151731** (low, symfony/html-sanitizer): HtmlSanitizer Ignores dropElement() and blockElement() for Elements of Another Context When the Default Action Is Allow
- **CVE-2026-151732** (low, symfony/html-sanitizer): HtmlSanitizer Applies No URL Policy to xlink:href on PHP 8.4 and Higher: Incomplete Fix for CVE-2026-48761
- **CVE-2026-151736** (high, symfony/html-sanitizer): Unclosed Formatting Elements Make HtmlSanitizer Exhaust the Memory on PHP 8.4 and Higher
- **CVE-2026-149624** (moderate, symfony/http-client): AmpHttpClient Checks the Pinned Public Key on the First Connection Only, Accepting Any Key on Retries and Redirects
- **CVE-2026-149625** (moderate, symfony/http-client): CachingHttpClient Makes the Client It Decorates Ignore Its Own Default Options, Like Certificate Pinning or a Proxy
- **CVE-2026-149626** (low, symfony/http-client): Percent-Encoded Hosts Let NoPrivateNetworkHttpClient Connect to Internal Hosts, Allowing Port Enumeration: Incomplete Fix for CVE-2024-50342
- **CVE-2026-149634** (moderate, symfony/http-client): NativeHttpClient Can Send the Credentials of Its Proxy to HTTPS Servers
- **CVE-2026-149651** (moderate, symfony/http-client): Redirects Followed by NoPrivateNetworkHttpClient Can Read the Template Vars of the Client It Decorates
- **CVE-2026-149652** (moderate, symfony/http-client): HttpClient Can Smuggle a Request When a Multipart Body Forwards a Downloaded Response
- **CVE-2026-151737** (moderate, symfony/http-client): Psr18Client, HttplugClient and GuzzleHttpHandler Can Smuggle a Request When a Request Body Forwards a Downloaded Response
- **CVE-2026-151740** (high, symfony/http-client): GuzzleHttpHandler Sends the Default Credentials of Its Client to Other Origins on Long Redirect Chains
- **CVE-2026-151741** (moderate, symfony/http-client): GuzzleHttpHandler Drops `CURLOPT_PINNEDPUBLICKEY`, Sending Requests Without Checking the Pinned Public Key
- **CVE-2026-149601** (moderate, symfony/http-foundation): Session Handlers That Don't Lock Let a Concurrent Request Recreate a Session Destroyed by a Logout
- **CVE-2026-149602** (moderate, symfony/http-foundation): Malformed or Long Values in a Trusted Forwarded Header Let Clients Choose Their IP
- **CVE-2026-149603** (high, symfony/http-foundation): Crafted Multipart Requests Make FileBag Create Uploaded Files That Point to Any Server File
- **CVE-2026-149622** (moderate, symfony/http-foundation): Trusted Forwarded Headers Sent on Several Lines Let Clients Choose Their IP
- **CVE-2026-149628** (high, symfony/http-foundation): Parameter Names That PHP Reads Differently Let Clients Change URIs Signed by UriSigner
- **CVE-2026-150267** (low, symfony/http-foundation): Sessions Encrypted with SodiumMarshaller Are Stored in Plaintext When PHP Only Updates Their Timestamp
- **CVE-2026-151222** (moderate, symfony/http-foundation): Query Strings That PHP and Request::getUri() Read Differently Let Clients Poison the HttpCache Entry of Another URL
- **CVE-2026-151726** (high, symfony/http-foundation): PdoSessionHandler Drops the TLS Options of PostgreSQL URLs, Sending the Password in Clear to an Attacker on the Network Path
- **CVE-2026-149617** (high, symfony/http-kernel): HttpCache Processes ESI Tags Found in CDATA Sections, Letting Clients Exhaust the Server or Inject Markup
- **CVE-2026-149618** (moderate, symfony/http-kernel): HttpCache's `default_ttl` Option Makes Responses Marked Private Public and Serves Them to Other Clients
- **CVE-2026-149623** (moderate, symfony/http-kernel): Conditional Requests of a Client Make HttpCache Serve an Outdated Response to Everyone
- **CVE-2026-149630** (moderate, symfony/http-kernel): "`{exception}`" in Exception Messages Makes ErrorListener and ErrorHandler Log the Whole Exception Once per Occurrence
- **CVE-2026-149636** (moderate, symfony/http-kernel): Malformed Payloads Exhaust the Memory While the Serializer Collects Denormalization Errors
- **CVE-2026-149646** (moderate, symfony/http-kernel): Colliding xxh128 Digests Let One Response Body Replace the Body of Another URL in the HttpCache Store
- **CVE-2026-150097** (moderate, symfony/http-kernel): A `#[Cache]` Attribute Declared Before `#[IsGranted]` Lets Conditional Requests Skip the Access Check
- **CVE-2026-149610** (moderate, symfony/mailer): Bare Line Feeds in Messages Let SmtpTransport Send Content as SMTP Commands
- **CVE-2026-151733** (low, symfony/mailer): S/MIME Encrypted Messages Reveal Their Blind Copies to the Other Recipients
- **CVE-2026-149604** (high, symfony/mime): Invalid UTF-8 in an Email Header Makes Mime Exhaust the Memory of the Process
- **CVE-2026-149605** (high, symfony/mime): Crafted Display Names Make Mime Backtrack for Seconds When Rendering an Email
- **CVE-2026-149606** (high, symfony/mime): Long Runs of White Space in Email Headers Make Mime Take Quadratic Time
- **CVE-2026-149607** (moderate, symfony/mime): Mime Sends Emails to Another Domain When a Valid Address Has Angle Brackets in Its Local Part
- **CVE-2026-149608** (low, symfony/mime): DkimSigner Doesn't Sign the Headers of the Body Part, Letting Recipients Change What a Signed Email Shows
- **CVE-2026-46644** (low, symfony/polyfill-intl-idn): symfony/polyfill-intl-idn accepts xn-- labels whose Punycode payload decodes to ASCII-only: insecure equivalence
- **CVE-2026-149619** (moderate, symfony/routing): Routes Made Only of Optional Variables Match URLs With an Empty First Segment, Bypassing `access_control` Rules
- **CVE-2026-149620** (moderate, symfony/routing): Localized Routes Spelled With `{!_locale}` Match Any Locale, Bypassing `access_control` Rules
- **CVE-2026-149621** (low, symfony/routing): RedirectController Lets the Kept Query String Choose the Host of the Redirection: Incomplete Fix for CVE-2026-133754
- **CVE-2026-149612** (moderate, symfony/security-bundle): Login Links and Signature-Based Remember-Me Cookies Accept Each Other's Signatures
- **CVE-2026-149632** (high, symfony/security-bundle): Remember-Me Cookies Log In the User of Another User Provider That Has the Same Identifier
- **CVE-2026-149650** (moderate, symfony/security-bundle): Security::login() Doesn't Migrate the Session When a Stateless Firewall Already Authenticated the User, Allowing Session Fixation
- **CVE-2026-149612** (moderate, symfony/security-core): Login Links and Signature-Based Remember-Me Cookies Accept Each Other's Signatures
- **CVE-2026-149627** (low, symfony/security-core): Impersonating a User From a Remember-Me Login Grants `IS_AUTHENTICATED_FULLY`
- **CVE-2026-151742** (moderate, symfony/security-core): Compiled Security Expressions Miss Parentheses, Granting Access to Guests With Some Rules
- **CVE-2026-149629** (moderate, symfony/security-http): Logins After the Session Was Saved Keep the Session ID Sent by the Client, Allowing Session Fixation
- **CVE-2026-149632** (high, symfony/security-http): Remember-Me Cookies Log In the User of Another User Provider That Has the Same Identifier
- **CVE-2026-151728** (moderate, symfony/security-http): Security::logout() Doesn't Destroy a Session That the Application Saved Before
- **CVE-2026-151739** (low, symfony/security-http): `#[IsCsrfTokenValid]` Isn't Checked by Kernels That Don't Dispatch Events Named After Controller Attributes
- **CVE-2026-123792** (high, symfony/yaml): Exponential and Quadratic Parse Times in the YAML Parser Let a Single Document Hold a Process
- **CVE-2026-156285** (low, twig/twig): Blocks of embed tags ignore the strategy of an enclosing autoescape tag
- **CVE-2026-156286** (low, twig/twig): Macros, and blocks defined in macros, ignore the strategy of an enclosing autoescape tag
- **CVE-2026-156287** (high, twig/twig): Sandbox bypass when renders that use the `sandbox` tag or a sandboxed `include()` run interleaved
- **CVE-2026-156288** (moderate, twig/twig): Sandbox `__toString()` policy bypass via the array union and arithmetic operators

### Upgrading

A release candidate of 0.7.0, for trying it out before the release: not for sites in production. Sites on 0.6 stay there, since they require `^0.6`.
- Sites run by Quire Server: update the server to 0.10.0 or later first (0.7 keeps server contract 3, which earlier servers refuse).
- To try it on another site that isn't in production: in the site's `composer.json`, remove the `php`, `ext-*`, `doctrine/*` and `symfony/*` lines Quire came with from `require`, and `extra.symfony.require`: `quire/site` requires them now. Lines you added stay. Then `composer require -W "quire/site:^0.7.0-rc.1" "quire/core:^0.7.0-rc.1" "quire/admin:^0.7.0-rc.1" "quire/theme-default:^0.7.0-rc.1"` (and `"quire/privacy:^0.7.0-rc.1" "quire/analytics:^0.7.0-rc.1"` where they're installed, `composer require --dev "quire/testing:^0.7.0-rc.1"` where it's used), take over the skeleton's changes to `compose.yaml` (the label `com.quirecms.contract: "3"`) and `compose.prod.yaml` (`MAILER_BULK_DSN`), rebuild, and run `bin/console quire:migrations:migrate`.
- A new site: `composer create-project quire/skeleton:0.7.0-rc.1`.
- An application that Quire is one part of keeps requiring `quire/core`, without `quire/site`. It needs Symfony's security packages 8.2.
- Extensions and themes: require `"quire/core": "^0.7"` once 0.7.0 is out (`"^0.7.0-rc.1"` to try the candidate).
- New sites also get `quire/seo` (sitemap, robots.txt) and `quire/search`. Existing sites don't: `composer require` them and enable them in the admin.
- Give one person the right to give out protected permissions, once: `bin/console quire:permissions:give <user> quire.permissions.grant_strict`. Until then only the command line can. If your site gave a protected permission to the whole Admin role, nobody can be made an admin in the admin until you move it to people: `quire:permissions:give <user> <permission>`, then `quire:permissions:revoke admin <permission>`.

What changes for themes:
- **The classes Quire prints start with `quire-`,** and the default theme's own with `qd-`. docs/themes.md, "Renamed in 0.7", lists each old name with its new one. There are no aliases.
- **`quire_url(item)` is null for an item without a page of its own.** Link an item only when it has a URL; `quire:theme:lint` finds the places.
- **Translations you override:** "Runs on {quire}" is now "This site runs on {quire}"; "Code" and "Code: {language}" are "Code {number}" and "Code {number}: {language}"; "e-mail" is "email" in English keys; the editor's status texts changed.

What changes for extensions:
- **`Permalinks::url()` and `path()` throw `NoPageException`** for an item without a page. Ask `hasPage()` first.
- **An extension that adds a field of another extension's type must require that extension.**
- **The sender setting's constant** is `Quire\Mail\MailSettings::FROM`, before `AccountSettings::MAIL_FROM`.
- **`NavigationProviderInterface`** takes the menu and the language: `items(string $menu, string $locale)`.
- **Constructors of `Permissions`, `SiteRoles`, `UserWriter`, `SettingsTransfer`, `Delegation` and `MailSetup` take more arguments.** Only code that constructs them by hand is affected.
- **The editor's inline preview is gone,** with its route `POST /admin/content/{type}/preview`.

What changes in texts written in Markdown:
- **`[^1]:text` without a space is a footnote.** When nothing refers to it, it's left out of the page without an error. Write `\[^1]:text` to show it as it is.
- **Bold and italics beside `~`** work as on GitHub: `3*~5* hotels` now has emphasis.

## [0.6.1] - 2026-12-04

0.6.0 with the migrations of a site's enabled extensions run when a production image starts.

### Fixed

- **An update that brings a new migration of an enabled extension runs it.** A production image is built without a database, so its build knows only core's migrations. When a site started on a new image, `quire:migrations:migrate` ran core's migrations and the extensions' new ones were left pending, without an error, until they were run by hand. Now the command notices a build made for other extensions or another theme than the site's: it rebuilds the application, then runs the enabled extensions' migrations in the rebuilt application. If the rebuilt application still doesn't match the site's extensions, the command fails, so a container doesn't start with a migration left out. A dry run says what it didn't look at. See [database](https://github.com/quirecms/framework/blob/v0.6.1/docs/database.md#migrations).
- **The container that migrates rebuilds the application once.** The skeleton's `frankenphp/docker-entrypoint.sh` no longer runs `quire:app:refresh` after the migrations, since `quire:migrations:migrate` rebuilds when it must. Containers that don't migrate (the worker) still refresh on start.

### Upgrading

A patch release: sites requiring `^0.6` get it with `composer update "quire/*"`. No settings, texts or content changed.
- Sites run by Quire Server: `quire-server site:update <site> --to=0.6.1`. The server takes the skeleton's new `frankenphp/docker-entrypoint.sh` when the site hasn't changed its own.
- Other sites: `composer update "quire/*"`, then rebuild the site's image. Copy the skeleton's `frankenphp/docker-entrypoint.sh` over the site's if the site hasn't changed it: it saves one rebuild of the application at each start. A site that keeps its own still gets the fix, which is in `quire:migrations:migrate`.
- A site updated to 0.6.0 on a production image may have a migration of an enabled extension pending (`bin/console quire:about`, `migrations.pending`), e.g. quire/privacy's. Its first start on 0.6.1 runs it.
- A site on 0.6.1-rc.1: `composer update "quire/*"`. Nothing changed since rc.1.

## [0.6.1-rc.1] - 2026-12-04

0.6.0 with the migrations of a site's enabled extensions run when a production image starts. This is a release candidate: try it, don't run production sites on it.

### Fixed

- **An update that brings a new migration of an enabled extension runs it.** A production image is built without a database, so its build knows only core's migrations. When a site started on a new image, `quire:migrations:migrate` ran core's migrations and the extensions' new ones were left pending, without an error, until they were run by hand. Now the command notices a build made for other extensions or another theme than the site's: it rebuilds the application, then runs the enabled extensions' migrations in the rebuilt application. If the rebuilt application still doesn't match the site's extensions, the command fails, so a container doesn't start with a migration left out. A dry run says what it didn't look at. See [database](https://github.com/quirecms/framework/blob/v0.6.1-rc.1/docs/database.md#migrations).
- **The container that migrates rebuilds the application once.** The skeleton's `frankenphp/docker-entrypoint.sh` no longer runs `quire:app:refresh` after the migrations, since `quire:migrations:migrate` rebuilds when it must. Containers that don't migrate (the worker) still refresh on start.

### Upgrading

A release candidate of 0.6.1, for trying it out before the release: not for sites in production. Sites on 0.6 move to it only when told, since a release candidate isn't stable.
- Sites run by Quire Server: `quire-server site:update <site> --to=0.6.1-rc.1`. The server takes the skeleton's new `frankenphp/docker-entrypoint.sh` when the site hasn't changed its own.
- Other sites: `composer require "quire/core:^0.6.1-rc.1" "quire/admin:^0.6.1-rc.1" "quire/theme-default:^0.6.1-rc.1"` (and `"quire/privacy:^0.6.1-rc.1" "quire/analytics:^0.6.1-rc.1"` where they're installed), then rebuild the site's image. Copy the skeleton's `frankenphp/docker-entrypoint.sh` over the site's if the site hasn't changed it: it saves one rebuild of the application at each start. A site that keeps its own still gets the fix, which is in `quire:migrations:migrate`.
- A site updated to 0.6.0 on a production image may have a migration of an enabled extension pending (`bin/console quire:about`, `migrations.pending`), e.g. quire/privacy's. Its first start on 0.6.1-rc.1 runs it.
- To try it on a new site: `composer create-project quire/skeleton:0.6.1-rc.1`.

## [0.6.0] - 2026-12-04

Everything Quire stores, shows and compares takes its time from one clock, so time-dependent behavior can be tested at any date, and a worker that's stopped finishes its job first.

- **One clock:** Quire reads the time from Symfony's clock service only, in PHP and in SQL, where the time is passed as a parameter instead of the database's `now()`. A change to an item, its revision and its activity log entry have the same time. Tests set the time with Symfony's `ClockSensitiveTrait` (`self::mockTime()`), and what is stored, shown and compared follows it, scheduled publishing and token expiry included. See docs/extensions.md, "Reading the time".
- **`quire_now()` in Twig** gives the clock's time, for templates that show or compare it.
- **A development site can run at another date:** in the `dev` environment, `QUIRE_CLOCK_OFFSET` (seconds, may be negative) moves the clock, and time goes on from there. Other environments ignore it.
- **A worker that's stopped finishes its job first.** On `docker compose stop` or `restart`, an update or a deploy, the worker finishes the job it's running, then stops, and takes no other. A job still running after the worker's `stop_grace_period` (30 seconds in the skeleton's `compose.yaml`) is stopped and runs again later. Before, the worker was killed mid-job after 10 seconds. Quire's runtime images now have PHP's `pcntl` extension, which this needs, and each image is checked for the extensions Quire needs before it's signed. See [jobs](https://github.com/quirecms/framework/blob/v0.6.0/docs/jobs.md).
- **`quire:about` reports the site's own migrations** (`migrations.site`, with `executed` and `pending`), apart from Quire's and its extensions'. It's `null` when the app has no DoctrineMigrationsBundle. A server can now tell whether an update ran any migration. The server contract stays at version 2: servers may ignore the new field.
- **A child theme's error pages win over its parent's,** and those it doesn't have come from its parent. See docs/themes.md.
- Development: Quire's own screenshots are compared more strictly (at most 5 pixels of a screen may differ from its approved image); PHPUnit 13.4.8, PHPStan's PHPUnit rules 2.1.7 and Rector 2.9.2.

### Changed in a way that can break a site

- **`Content::isPublic()` and `Invitation::isExpired()` take the time** to check against.
- **Constructors of services that read the time take a `ClockInterface`.** Constructors of `@api` services aren't covered by the compatibility promise: the container builds them.
- **Quire's time columns have no database default,** so SQL written by hand must give the time.
- **A relative date in a query condition is refused,** instead of read against the server's time.
- **The skeleton's `worker` service has `stop_grace_period: 30s`,** and the worker needs `pcntl`, which Quire's runtime images have. On a site's own image without it, a stopped worker is still killed mid-job, at the end of its grace period.

### Fixed

- **What gets keyboard focus while the cookie banner is open** is scrolled into view above the banner instead of under it.
- **A child theme couldn't replace its parent's error pages:** the parent's won.

### Upgrading

A new minor version: sites require `^0.5`, so they move to it only when told. Its migrations remove the database's default time from Quire's time columns. Code that reads the time, or SQL written by hand into Quire's tables, may need changing (below).
- Sites run by Quire Server: update the server to 0.7.2 or later first, then `quire-server site:update <site> --to=0.6.0` (server contract 2, unchanged). The server runs the migrations, and gives the site's worker its stop grace period and Quire's runtime image with `pcntl`.
- Other sites: `composer require "quire/core:^0.6" "quire/admin:^0.6" "quire/theme-default:^0.6"` (and `"quire/privacy:^0.6" "quire/analytics:^0.6"` where they're installed, `composer require --dev "quire/testing:^0.6"` where it's used), then `bin/console quire:migrations:migrate`. In the site's `compose.yaml`, give the `worker` service `stop_grace_period: 30s`, as the skeleton's has, and pull or rebuild the site's image on Quire's runtime image, so the worker has `pcntl`.
- A site on a release candidate of 0.6.0: `composer update "quire/*"`. Nothing changed since rc.3. From rc.1 or rc.2, also give the worker its stop grace period and `pcntl`, as above.
- Extensions and themes: require `"quire/core": "^0.6"`.

What changes for sites, themes and extensions:
- **`Content::isPublic()` and `Invitation::isExpired()` take the time to check against.** In a template: `item.isPublic(quire_now())`; in PHP, the time from the clock (below).
- **Services that read the time take a `Psr\Clock\ClockInterface`.** The container passes it; code that constructs one of Quire's services by hand passes one too (`new Symfony\Component\Clock\NativeClock()`). See docs/extensions.md, "Reading the time".
- **The database no longer fills in times itself.** SQL written by hand that inserts into Quire's tables must give their times (`created_at`, `updated_at`, …).
- **A query condition with a relative date** (`where('published_at', '<', '-1 year')`) is refused. Give a date: `$clock->now()->modify('-1 year')`.

## [0.6.0-rc.3] - 2026-12-04

0.6.0-rc.2 with a worker that finishes its job when it's stopped, and `quire:about` reporting the site's own migrations. This is a release candidate: try it, don't run production sites on it.

- **A worker that's stopped finishes its job first.** On `docker compose stop` or `restart`, an update or a deploy, the worker finishes the job it's running, then stops, and takes no other. A job still running after the worker's `stop_grace_period` (30 seconds in the skeleton's `compose.yaml`) is stopped and runs again later. Before, the worker was killed mid-job after 10 seconds. Quire's runtime images now have PHP's `pcntl` extension, which this needs, and each image is checked for the extensions Quire needs before it's signed. See [jobs](https://github.com/quirecms/framework/blob/v0.6.0-rc.3/docs/jobs.md).
- **`quire:about` reports the site's own migrations** (`migrations.site`, with `executed` and `pending`), apart from Quire's and its extensions'. It's `null` when the app has no DoctrineMigrationsBundle. A server can now tell whether an update ran any migration. The server contract stays at version 2: servers may ignore the new field.
- Development: PHPUnit 13.4.8, PHPStan's PHPUnit rules 2.1.7 and Rector 2.9.2.

### Upgrading

A third release candidate of 0.6.0, for trying it out before the release: not for sites in production. Sites on 0.5 stay there, since they require `^0.5`.
- A site on 0.6.0-rc.1 or rc.2: `composer update "quire/*"`. No migrations, settings or texts changed. In the site's `compose.yaml`, give the `worker` service `stop_grace_period: 30s`, as the skeleton's has, and pull or rebuild the site's image on Quire's runtime image, so the worker has `pcntl`. A site run by Quire Server 0.7.2 or later gets both from the server at its next update.
- To try it on another site that isn't in production, follow 0.6.0-rc.1's steps with `^0.6.0-rc.3`. A new site: `composer create-project quire/skeleton:0.6.0-rc.3`.

## [0.6.0-rc.2] - 2026-12-01

The same packages as 0.6.0-rc.1, with a stricter check of their screens. This is a release candidate: try it, don't run production sites on it.

- **Quire's own screenshots are compared more strictly:** at most 5 pixels of a screen may differ from its approved image, so one changed digit or word fails the check. Nothing changes for sites, themes or extensions.

### Upgrading

A second release candidate of 0.6.0, for trying it out before the release: not for sites in production. Sites on 0.5 stay there, since they require `^0.5`.
- A site on 0.6.0-rc.1: `composer update "quire/*"`. Quire's packages didn't change since rc.1: no migrations, settings or texts.
- To try it on another site that isn't in production, follow 0.6.0-rc.1's steps with `^0.6.0-rc.2`. A new site: `composer create-project quire/skeleton:0.6.0-rc.2`.

## [0.6.0-rc.1] - 2026-12-01

Everything Quire stores, shows and compares takes its time from one clock, so time-dependent behavior can be tested at any date. This is a release candidate: try it, don't run production sites on it.

- **One clock:** Quire reads the time from Symfony's clock service only, in PHP and in SQL, where the time is passed as a parameter instead of the database's `now()`. A change to an item, its revision and its activity log entry have the same time. Tests set the time with Symfony's `ClockSensitiveTrait` (`self::mockTime()`), and what is stored, shown and compared follows it, scheduled publishing and token expiry included. See docs/extensions.md, "Reading the time".
- **`quire_now()` in Twig** gives the clock's time, for templates that show or compare it.
- **A development site can run at another date:** in the `dev` environment, `QUIRE_CLOCK_OFFSET` (seconds, may be negative) moves the clock, and time goes on from there. Other environments ignore it.
- **A child theme's error pages win over its parent's,** and those it doesn't have come from its parent. See docs/themes.md.

### Changed in a way that can break a site

- **`Content::isPublic()` and `Invitation::isExpired()` take the time** to check against.
- **Constructors of services that read the time take a `ClockInterface`.** Constructors of `@api` services aren't covered by the compatibility promise: the container builds them.
- **Quire's time columns have no database default,** so SQL written by hand must give the time.
- **A relative date in a query condition is refused,** instead of read against the server's time.

### Fixed

- **What gets keyboard focus while the cookie banner is open** is scrolled into view above the banner instead of under it.
- **A child theme couldn't replace its parent's error pages:** the parent's won.

### Upgrading

A release candidate of 0.6.0, for trying it out before the release: not for sites in production. Sites on 0.5 stay there, since they require `^0.5`.
- To try it on a site that isn't in production: `composer require "quire/core:^0.6.0-rc.1" "quire/admin:^0.6.0-rc.1" "quire/theme-default:^0.6.0-rc.1"` (and `"quire/privacy:^0.6.0-rc.1" "quire/analytics:^0.6.0-rc.1"` where they're installed, `composer require --dev "quire/testing:^0.6.0-rc.1"` where it's used), then `bin/console quire:migrations:migrate`. A new site: `composer create-project quire/skeleton:0.6.0-rc.1`. The skeleton's files didn't change, but its `composer.json` requires the release candidate.
- Extensions and themes: require `"quire/core": "^0.6"` once 0.6.0 is out (`"^0.6.0-rc.1"` to try the candidate).

What changes for sites, themes and extensions:
- **`Content::isPublic()` and `Invitation::isExpired()` take the time to check against.** In a template: `item.isPublic(quire_now())`; in PHP, the time from the clock (below).
- **Services that read the time take a `Psr\Clock\ClockInterface`.** The container passes it; code that constructs one of Quire's services by hand passes one too (`new Symfony\Component\Clock\NativeClock()`). See docs/extensions.md, "Reading the time".
- **The database no longer fills in times itself:** the migrations remove the default `now()` of Quire's time columns. SQL written by hand that inserts into Quire's tables must give their times (`created_at`, `updated_at`, …).
- **A query condition with a relative date** (`where('published_at', '<', '-1 year')`) is refused. Give a date: `$clock->now()->modify('-1 year')`.

## [0.5.1] - 2026-11-28

Quire requires the Symfony and Twig releases that fix the security flaws published from November 23 to 25, 2026.

- **Quire's packages need Symfony 8.1.12 and Twig 3.31.1 or later:** quire/core conflicts with the earlier versions of the Symfony packages that had the flaws (doctrine-bridge, framework-bundle, html-sanitizer, http-client, http-kernel, mailer, routing, security-core and security-http) and of Twig. The flaws listed below reach Quire's own code. The others fixed in those releases need what Quire doesn't use, but a site's own code or an extension might: scoped or caching HTTP clients, `NoPrivateNetworkHttpClient`, inline fragments with forwarded headers, URLs generated from untrusted parameters or with host placeholders, routes whose first placeholder accepts `/`, a session cookie domain, the `unanimous` access decision strategy, Doctrine's remember-me token provider, `meta` elements allowed by the HTML sanitizer, the Twig sandbox, or HTTP workers under PHP's command line SAPI (FrankenPHP's worker mode, which Quire runs in, isn't one).

### Security fixes

- **CVE-2026-133755** (moderate, quire/core): A site's mail sent over STARTTLS trusted replies that a man in the middle injected right after STARTTLS, so it could skip signing in to the mail server or report a message as sent that the server had refused (Symfony Mailer before 8.1.12). Mail over implicit TLS (`smtps://`, port 465) wasn't affected.
- **CVE-2026-133751** (low, quire/core): A site whose mail setting turns on `require_tls` (or uses `ses+smtp://`) could send a message unencrypted to a man in the middle who answered as an old mail server, its addresses and text readable, though not its password (Symfony Mailer before 8.1.12).
- **CVE-2026-133771** (low, quire/core): A Twig template that imports macros as a name, and prints a variable of the same name elsewhere in the template, printed that variable's attributes without escaping them (Twig before 3.31.0). Quire's own templates don't; a site's or theme's own templates may.

### Upgrading

A patch release: sites on `^0.5` take it with their next update, with no new migrations and no change to the skeleton's files.
- Sites run by Quire Server: `quire-server site:update <site> --to=0.5.1`.
- Other sites: `composer update "quire/*" --with-all-dependencies`. Quire 0.5.1 can't be installed beside an affected Symfony or Twig version, so the update brings the fixed ones; without `--with-all-dependencies`, Composer refuses it and says which package holds it back.

## [0.5.0] - 2026-11-24

Sites look as designed on the default theme, account pages and cookie choices included, and Quire speaks Macedonian.

- **The default theme as designed:** the account pages (sign in, register, forgot password, check your inbox, choose a password, invitation, expired link, confirm email, signed in) in the theme's card, with core's forms, fields and checks unchanged; the cookie banner, its corner box and its settings dialog; an error page with a reference to quote; and a footer that offers "Sign out" to someone signed in. The footer says "This site loads nothing from other companies." only while it's true, as core reads it from the security policy the site's pages are sent; owners can turn it off (`show_loads_nothing`), as they can "Runs on Quire" (`show_credit`). Titles hyphenate instead of breaking inside words, and an item's sidebar comes after its text, before the way to the next item. A child theme can replace the header, the brand, the footer or the footer line and keep the rest. See docs/themes.md.
- **Notes lead back to the text:** following a note's reference moves the keyboard's focus to the note, and each note ends with a link back to its reference ("Back to the text"; its arrow points the other way on right-to-left pages), which works in the margin as beside the text.
- **Macedonian for the admin, theme and core,** with German for the same texts. Text without a translation in the page's language shows in English, marked as English, so it reads in the right direction in a right-to-left language.
- **Names in the page's language:** content types, roles, abilities and settings, and a type's sentences ("New post", "Search 54 posts…"). What core declares for each content type reads with the type's name after it: "Publish (Posts)", "Item URLs (Posts)". Templates print them with `quire_type_label()`, `quire_type_phrase()`, `quire_role_label()`, `quire_ability_label()` and `quire_setting_label()`. See docs/extensions.md, "Texts and languages".
- **Language packages:** a package's texts can come from a language package (Composer type `quire-translation`), which holds one package's texts in one language. It's read as plain texts, can never run code or change another package's texts, and one that doesn't fit is left out with a warning instead of stopping the site. Each package declares its texts in `extra.quire.translations`. `quire:about` lists each language package as loaded or ignored, with why.
- **Cookie choices:** a consent banner and dialog with equal Accept and Reject choices, in the same words and order in both, and nothing preselected. "Cookie settings" is on every page, sign-in and account pages included, where nothing of a service runs. After a choice the status says what was saved ("Saved: analytics off."). A service's details read in the visitor's language, and the sites it reaches are listed once each. A category with one service names it in words under the category's switch. On a short screen the banner sits at the top of the page instead of covering it.
- **Invitations** name the role and the username apart, on the page and in the email: "Ada Lovelace invited you to Tournament News as Editor. Your username is lin."
- **Content brought over from elsewhere keeps its date:** `quire:content:create --published-at` publishes an item with an earlier date, exact or relative (`-3 weeks`). See docs/content.md.
- **Sign-in errors** read "The email, username or password is wrong. Check them and try again.", the same whichever was wrong.

### Changed in a way that can break a site

- **The default theme's classes start with `qd-`, and its CSS is in the cascade layer `quire-theme-default`,** after `quire-core` and `quire-privacy`. A child theme's CSS that targets the old class names needs them changed.
- **Content's HTML:** a task's text after its box is wrapped in `<span class="task-text">`; a footnote can take the focus (`tabindex="-1"`) and ends with `<a class="footnote-back">`. In the default theme, the region around a content table (`.table`) scrolls, not the table, and the privacy notice's tables are in the same region.
- **The password field's Show button** switches its text and its name together ("Show password", "Hide password") and has no `aria-pressed`.
- **Each package's texts are in its own translation domain,** and quire/privacy's and quire/analytics' settings titles moved into theirs. `quire` and `quire-…` domains are for Quire's own packages. A language package for core has new texts to translate ("Hide", "Hide password", "Your password is visible.", "Your password is hidden.", "Back to the text"); until it does, they show in English.
- **An extension can't use a name core uses in the activity log or for settings** (`user`, `site`, …) as its ID.
- **The cookie banner's link for two or more categories is "Cookie settings",** the name it has everywhere, instead of "Choose cookies".

### Fixed

- **A wide table can be scrolled by keyboard:** in the default theme, a table wider than its column scrolls inside its named region, the element the keyboard focuses, so the arrow keys reach its last column. A shadow at an edge shows there's more that way. On phones, the privacy notice's tables show as cards instead of overflowing.
- **A long read with a wide table keeps its text at the reading measure** on screens from 1024 pixels up, with or without "On this page": only the table widens, and the notes stay beside the text they belong to instead of overlapping it.
- **A task's text and its note stay together on narrow screens,** a note's number is shown once, and a task's text starts at the same place in every row of its list, whatever its state's words.
- **The button beside a password says "Show" or "Hide"** and keeps the focus, so pressing it again hides the password instead of typing into it or sending the form; screen readers are told "Your password is visible." or "Your password is hidden." The sign-in form's username is never capitalized or spell-checked by phones.
- **The default theme on phones:** the menu's items sit closer, so four short ones share a row from 360 pixels up; a date in an item's header moves to a line of its own rather than break inside itself, so it no longer overflows a phone with large text; and an item's page preloads the italic font of its stand-first, so it doesn't change font as the page loads.
- **The cookie settings dialog's choices** are two equal columns, and the privacy notice's list of services starts at heading level 2.
- **A broken translation can't break a page:** a language package's translation of a type's sentence that isn't valid ICU reads in English, and a warning names the package, the sentence and the language.
- **An untranslated sentence with a count** ("{count, plural, …}") was printed as its raw pattern when no texts translated it.
- **The admin translated core's ability names, and the People page's role tabs, from the wrong texts,** so they were never translated.
- **The default theme's layout rules could be overridden by a child theme** only where they didn't use `!important`.

### Known limits

- **The German texts haven't had a native speaker's check,** and the consent wording in Macedonian may still change.
- **The admin's command bar understands English words only,** also when the admin is in Macedonian.
- **Validation messages** (e.g. a slug already in use) are still in English.

### Upgrading

A new minor version: sites require `^0.4`, so they move to it only when told. No migrations and no settings to change: sites look as designed as soon as they're updated.
- Sites run by Quire Server: `quire-server site:update <site> --to=0.5.0` (server contract 2, unchanged).
- Other sites: `composer require "quire/core:^0.5" "quire/admin:^0.5" "quire/theme-default:^0.5"` (and `"quire/privacy:^0.5" "quire/analytics:^0.5"` where they're installed, `composer require --dev "quire/testing:^0.5"` where it's used). The skeleton's files didn't change.
- A site on a release candidate of 0.5.0: the same steps. Nothing changed since rc.3 but the margin notes' links (below).
- Extensions and themes: require `"quire/core": "^0.5"`.

What changes for sites, themes and extensions:
- **A child of the default theme must use the new class names.** The default theme's own classes start with `qd-` (`.lead` is `.qd-lead`), and its CSS is in a cascade layer. A child's or a site's CSS stays outside the layers, so it wins over the theme's whatever its selectors. docs/themes.md lists the classes, custom properties and blocks a child may rely on. A child that styles content tables, task lists, footnotes or the password field's Show button should check them too: their markup changed (see "Changed in a way that can break a site").
- **A translation of Quire's texts belongs in its package's domain:** `quire` for core, `quire-admin`, `quire-privacy`, `quire-analytics`, `quire-theme-default`. A site's own translation of one of them in another domain no longer applies.
- **A content type of an extension can word its sentences** with `Extend\ContentType::phrases()` ("New recipe", "Search 4 recipes…"); without them it reads "New: Recipe". Its name, its roles' names and its settings' labels are translated in the extension's own domain.

## [0.5.0-rc.3] - 2026-11-23

Fixes from trying 0.5.0-rc.2: wide tables by keyboard, and details of the sign-in form, dates, the privacy notice and task lists. This is a release candidate: try it, don't run production sites on it.

### Fixed

- **A wide table can be scrolled by keyboard:** in the default theme, a table wider than its column scrolls inside its named region, the element the keyboard focuses, so the arrow keys reach its last column. A shadow at an edge shows there's more that way.
- **The privacy notice's tables of what a service keeps** are in the same region, named by their caption, and show as cards on phones instead of overflowing them.
- **The Show/Hide button beside a password keeps the focus,** so pressing it again hides the password instead of typing into it or sending the form.
- **A date in an item's header** moves to a line of its own rather than break inside itself, and breaks only when a line can't hold it, so it no longer overflows a phone with large text.
- **A task's text starts at the same place in every row of its list,** whatever its state's words.

### Upgrading

A third release candidate of 0.5.0, for trying it out before the release: not for sites in production. Sites on 0.4 stay there, since they require `^0.4`.
- A site on 0.5.0-rc.1 or rc.2: `composer update "quire/*"`. No migrations, settings or texts changed since rc.2.
- To try it on another site that isn't in production, follow 0.5.0-rc.1's steps with `^0.5.0-rc.3`. A new site: `composer create-project quire/skeleton:0.5.0-rc.3`.
- A child of the default theme that styles a content table's scrolling should check it: the region around the table (`.table`) scrolls now, not the table. A theme that styles the privacy notice should check its tables, now in the same region.

## [0.5.0-rc.2] - 2026-11-23

Fixes from trying 0.5.0-rc.1: long reads with wide tables, task lists and notes on phones, the cookie dialog, and the sign-in form. This is a release candidate: try it, don't run production sites on it.

### Fixed

- **A long read with a wide table keeps its text at the reading measure** on screens from 1024 pixels up, with or without "On this page": only the table widens, and the notes stay beside the text they belong to instead of overlapping it.
- **A task's text and its note stay together on narrow screens:** the text after a task's box is wrapped in `.task-text`, so a footnote reference or a second paragraph no longer drops onto a row of its own, and a note's number is shown once.
- **Following a note's reference moves the keyboard's focus to the note,** and each note ends with a link back to its reference ("Back to the text"; its arrow points the other way on right-to-left pages).
- **The button beside a password says "Show" or "Hide",** in its text and its name ("Show password", "Hide password"), and screen readers are told "Your password is visible." or "Your password is hidden." The sign-in form's username is never capitalized or spell-checked by phones.
- **The cookie settings:** a category with one service names it in words under the category's switch, instead of a second checkbox; the dialog's choices are two equal columns; and the privacy notice's list of services starts at heading level 2.
- **The default theme on phones:** the menu's items sit closer, so four short ones share a row from 360 pixels up; a date in an item's header never breaks inside itself; and an item's page preloads the italic font of its stand-first, so it doesn't change font as the page loads.

### Upgrading

A second release candidate of 0.5.0, for trying it out before the release: not for sites in production. Sites on 0.4 stay there, since they require `^0.4`.
- A site on 0.5.0-rc.1: `composer update "quire/*"`. No migrations or settings changed since rc.1.
- To try it on another site that isn't in production, follow 0.5.0-rc.1's steps with `^0.5.0-rc.2`. A new site: `composer create-project quire/skeleton:0.5.0-rc.2`.
- A language package for core has five new texts to translate: "Hide", "Hide password", "Your password is visible.", "Your password is hidden." and "Back to the text". Until it does, they show in English.
- A child of the default theme that styles `.task-list-item`'s text, a footnote, or the password field's Show button should check them: their markup changed (below).

## [0.5.0-rc.1] - 2026-11-23

Sites look as designed on the default theme, account pages included, and Quire speaks Macedonian. This is a release candidate: try it, don't run production sites on it.

- **The default theme as designed:** the account pages (sign in, register, forgot password, check your inbox, choose a password, invitation, expired link, confirm email, signed in) in the theme's card, with core's forms, fields and checks unchanged; the cookie banner, its corner box and its settings dialog; an error page with a reference to quote; and a footer that offers "Sign out" to someone signed in. The footer says "This site loads nothing from other companies." only while it's true, as core reads it from the security policy the site's pages are sent; owners can turn it off (`show_loads_nothing`), as they can "Runs on Quire" (`show_credit`). Titles hyphenate instead of breaking inside words, and an item's sidebar comes after its text, before the way to the next item. A child theme can replace the header, the brand, the footer or the footer line and keep the rest. See docs/themes.md.
- **Macedonian for the admin, theme and core,** with German for the same texts. Text without a translation in the page's language shows in English, marked as English, so it reads in the right direction in a right-to-left language.
- **Names in the page's language:** content types, roles, abilities and settings, and a type's sentences ("New post", "Search 54 posts…"). What core declares for each content type reads with the type's name after it: "Publish (Posts)", "Item URLs (Posts)". Templates print them with `quire_type_label()`, `quire_type_phrase()`, `quire_role_label()`, `quire_ability_label()` and `quire_setting_label()`. See docs/extensions.md, "Texts and languages".
- **Language packages:** a package's texts can come from a language package (Composer type `quire-translation`), which holds one package's texts in one language. It's read as plain texts, can never run code or change another package's texts, and one that doesn't fit is left out with a warning instead of stopping the site. Each package declares its texts in `extra.quire.translations`. `quire:about` lists each language package as loaded or ignored, with why.
- **Cookie choices:** a consent banner and dialog with equal Accept and Reject choices, in the same words and order in both, and nothing preselected. "Cookie settings" is on every page, sign-in and account pages included, where nothing of a service runs. After a choice the status says what was saved ("Saved: analytics off."). A service's details read in the visitor's language, and the sites it reaches are listed once each. On a short screen the banner sits at the top of the page instead of covering it.
- **Invitations** name the role and the username apart, on the page and in the email: "Ada Lovelace invited you to Tournament News as Editor. Your username is lin."
- **Content brought over from elsewhere keeps its date:** `quire:content:create --published-at` publishes an item with an earlier date, exact or relative (`-3 weeks`). See docs/content.md.
- **Sign-in errors** read "The email, username or password is wrong. Check them and try again.", the same whichever was wrong.

### Changed in a way that can break a site

- **The default theme's classes start with `qd-`, and its CSS is in the cascade layer `quire-theme-default`,** after `quire-core` and `quire-privacy`. A child theme's CSS that targets the old class names needs them changed.
- **Each package's texts are in its own translation domain,** and quire/privacy's and quire/analytics' settings titles moved into theirs. `quire` and `quire-…` domains are for Quire's own packages.
- **An extension can't use a name core uses in the activity log or for settings** (`user`, `site`, …) as its ID.
- **The cookie banner's link for two or more categories is "Cookie settings",** the name it has everywhere, instead of "Choose cookies".

### Fixed

- **A broken translation can't break a page:** a language package's translation of a type's sentence that isn't valid ICU reads in English, and a warning names the package, the sentence and the language.
- **An untranslated sentence with a count** ("{count, plural, …}") was printed as its raw pattern when no texts translated it.
- **The admin translated core's ability names, and the People page's role tabs, from the wrong texts,** so they were never translated.
- **The default theme's layout rules could be overridden by a child theme** only where they didn't use `!important`.

### Known limits

- **The German texts haven't had a native speaker's check,** and the consent wording in Macedonian may still change.
- **The admin's command bar understands English words only,** also when the admin is in Macedonian.
- **Validation messages** (e.g. a slug already in use) are still in English.

### Upgrading

A release candidate of 0.5.0, for trying it out before the release: not for sites in production. Sites on 0.4 stay there, since they require `^0.4`.
- To try it on a site that isn't in production: `composer require "quire/core:^0.5.0-rc.1" "quire/admin:^0.5.0-rc.1" "quire/theme-default:^0.5.0-rc.1"` (and `"quire/privacy:^0.5.0-rc.1" "quire/analytics:^0.5.0-rc.1"` where they're installed, `composer require --dev "quire/testing:^0.5.0-rc.1"` where it's used), then `bin/console quire:migrations:migrate`. A new site: `composer create-project quire/skeleton:0.5.0-rc.1`. The skeleton's files didn't change, but its `composer.json` requires the release candidate.
- Extensions and themes: require `"quire/core": "^0.5"` once 0.5.0 is out (`"^0.5.0-rc.1"` to try the candidate).

What changes for sites, themes and extensions:
- **A child of the default theme must use the new class names.** The default theme's own classes start with `qd-` (`.lead` is `.qd-lead`), and its CSS is in a cascade layer. A child's or a site's CSS stays outside the layers, so it wins over the theme's whatever its selectors. docs/themes.md lists the classes, custom properties and blocks a child may rely on.
- **A translation of Quire's texts belongs in its package's domain:** `quire` for core, `quire-admin`, `quire-privacy`, `quire-analytics`, `quire-theme-default`. A site's own translation of one of them in another domain no longer applies.
- **A content type of an extension can word its sentences** with `Extend\ContentType::phrases()` ("New recipe", "Search 4 recipes…"); without them it reads "New: Recipe". Its name, its roles' names and its settings' labels are translated in the extension's own domain.

## [0.4.0] - 2026-11-20

The default theme is rebuilt around an edition, an archive and richer posts, themes get what they need to show a page's place in the site, and readers can be told what changed in a post.

- **The default theme, rebuilt:** the homepage is an edition: the newest post leads, the rest of its week follows by day, then earlier posts by month. "All posts" is the archive, in months, with a pager and "Jump to a month". Posts get a breadcrumb, reading time, "On this page", footnotes in the margin, the changes told to readers, and Newer/Older. Pages get a breadcrumb, "Last updated" and their section. The empty homepage shows visitors "Nothing here yet." and the owner the setup steps; the 404 page offers the latest posts. Fonts (Newsreader, Inter and Source Serif 4, with Cyrillic) are served by the site itself. Every list uses one row, the admin's preview included. A new setting, `show_credit`, hides "Runs on Quire" in the footer. See docs/themes.md, "The default theme".
- **The homepage can be an edition** (`site.homepage`, in Settings): `/` shows the edition and the post list keeps its own address from page 1. New sites start with it; a theme says it supports it with `extra.quire.theme.supports: ["edition"]`, and a site whose theme doesn't is served the list, which the setting then says. The redirects that follow the setting are temporary (302), so changing it back is never cached by browsers.
- **Telling readers what changed:** publishing changes in the admin, from the editor or the changes page, asks what to tell readers: nothing, "Updated" or "Corrected", with a note (a correction says what was wrong). The notes are kept for the item's life, apart from the editors' revisions, and themes show them with `quire_history(item)`. See docs/content.md, "Telling readers what changed".
- **What a theme can read around a page:** an item's ancestors, siblings and its newer and older neighbors (`ContentQuery`), the site's navigation (`quire_navigation()`), the latest published items from a cache (`quire_latest()`), a page's sections (`quire_headings(item)`), the setup steps for the person looking (`quire_setup_steps()`), and whether a page loads only from its own site (`quire_loads_only_from_this_site()`). `quire_date` takes parts (`month-year`, `day-month`, `weekday-day`, …), and `quire.content.per_page` is readable. See docs/themes.md.
- **The renderer gives every theme its structure:** headings get ids (`h-…`) and a link beside them, footnotes are set after their first reference, tables are named, keyboard-scrollable regions whose cells say their column, code blocks are named regions, and task-list boxes are named "Done" or "Still to come". An image from another site that the page's security policy blocks becomes a link with its description, and a new check warns about it while editing. None of it can be forged from an author's markup. Excerpts and meta descriptions leave out what the renderer adds. See docs/themes.md, "What the renderer prints".
- **Setup steps are one list:** the admin's home and a theme's empty homepage show the same steps, and extensions add theirs with `Extend\SetupSteps`. See docs/extensions.md.
- **The account pages:** a "Show" button beside the password on sign-in, register and the new-password page, which only its script reveals, so without JavaScript the field is a plain password field. The field is a password field again before its form is sent, and is never sent to a browser's spell-checking service. After a failed sign-in, both fields are marked invalid and point to the error.
- **Beside "Cookie settings", the visitor's choice** as it stands ("Analytics off · Marketing on"), filled in the browser by the consent script, so pages stay cacheable.
- **A theme's error page that fails** gives a plain page with its own status (a 404 stays a 404), and the error is logged.

### Changed in a way that can break a site

- **The default theme's markup and CSS are new.** A child theme or a site's own CSS that targets its old classes needs checking; the card is now a row (`content/_card.html.twig`).
- **Content's HTML:** heading ids start with `h-`, and an author's own ids get `u-` (their `#` links follow); an author's `role` attributes are dropped. Footnotes are no longer a list at the end. Tables and code blocks are wrapped in a region.
- **`quire_trans_html` escapes the translated message**, and every parameter but the HTML the code made (a Twig `Markup`). A translation that carried its own HTML shows it as text.
- **`quire:theme:lint` requires the `error404.suggestions` slot** in a theme's 404 page.
- **`quire` and `core` are reserved:** no extension or theme may use them as its ID.
- **A page whose policy loads only from its own site** sends no cross-site preconnect, prefetch or preload in its `Link` headers: they're dropped and logged.

### Security

- **Only a tag the maintainer signed makes a release.** The Release and Split workflows refuse a tag that isn't `vX.Y.Z` or `vX.Y.Z-rc.N`, annotated and signed by a key in `.github/release-signers` as `main` has it, before anything that can publish runs. Before, anyone who could push a tag could have them publish it.
- **Translations can't carry HTML into a page:** see `quire_trans_html` above. A test refuses a translation printed raw in any of Quire's templates, and every message is checked with ICU's own parser.
- **A shortcode can't be made to render twice:** an author could write a shortcode's placeholder as character references, so a shortcode of the same text rendered again where they put it. Placeholders now carry a random mark for each text, which no author can write.

### Fixed

- **An extension's checks, actions, head tags, shortcodes, listeners, job handlers and controllers work whatever the order of its extenders.** `Extend\Services::autoload()` (and `Extend\Routes::controllers()`) after the extender that registered one replaced its service, so it silently did nothing. A class that already has a service now keeps it.

### Known limits

- **The admin's own pages limit scripts less than the site's:** their security policy restricts frames, plugins and the base address, not where scripts come from (as in 0.3).
- **The German and Macedonian texts of quire/privacy and quire/analytics are drafts** until a native speaker checks them. The new default theme is in English and German.
- **Changes published on a schedule, or by saving an item directly, have no note for readers:** the note is asked for when changes are published in the admin, from the editor or the changes page.
- **No author's name on posts yet:** accounts have no public display name.

### Upgrading

A new minor version: sites require `^0.3`, so they move to it only when told. Two migrations run with the update: one adds the table for the notes readers see about published changes, the other keeps the homepage of every site that already has users as it is.
- Sites run by Quire Server: `quire-server site:update <site> --to=0.4.0` (server contract 2, unchanged).
- Other sites: `composer require "quire/core:^0.4" "quire/admin:^0.4" "quire/theme-default:^0.4"` (and `"quire/privacy:^0.4" "quire/analytics:^0.4"` where they're installed, `composer require --dev "quire/testing:^0.4"` where it's used), then `bin/console quire:migrations:migrate`. The skeleton's files didn't change.
- Extensions and themes: require `"quire/core": "^0.4"`.

What changes for sites, themes and extensions:
- **The default theme looks different.** A site on it gets the new design at the update: check its pages, and a child theme's templates and CSS, which may target what changed (a list item is now a row, see "Changed in a way that can break a site").
- **The homepage stays as it was.** A site that already has users keeps the post list at `/`. To have the new edition instead: in Settings, set Homepage to "an edition of the newest content" (it needs a theme that supports it, as the default one does).
- **Themes must have the `error404.suggestions` slot** in their 404 page to pass `quire:theme:lint`.
- **Translations are text.** A template that printed a translation with `|trans|raw` to keep HTML in it should use `quire_trans_html` with the HTML as a parameter.
- **Content's HTML changes** (headings, footnotes, tables, code, images from other sites): a theme's CSS that targets the old markup, or a link to an author's own `id` in a page, should be checked. Rendered HTML is made again by itself after the update.

## [0.3.2] - 2026-11-19

A site says where its stored files are, and a setting's value can be removed whatever declares it, for tools that copy a site (Quire Server 0.6's restore as a new site).

- **`quire:about` reports the site's storage disks:** its JSON has `storage`, each disk the site has files on (in use, a disabled extension's, and one the site placed that no extension declares) with its adapter (`local`, `s3` or `service`), whether it's public, where its files are and whether it's in use; `null` when the disks can't be read. A tool that copies a site uses it to tell a copy on the original's bucket, where the copy would change the original's files.
- **`quire:settings:clear <key>`** removes a setting's stored value: a declared one goes back to its default, and a disabled extension's, which nothing declares while it's off, is gone instead of applying again once it's enabled. For example, a copy of a site loses the original's analytics ID with `quire:settings:clear quire-analytics.ga4_id`.
- **A disk's location never shows credentials:** an S3 endpoint given with a user and password in its address (`https://key:secret@host`) is shown without them, in `quire:storage:list` and `quire:about`.
- **Releases check Packagist first:** a version tag publishes nothing unless Packagist has every package Split pushes, under its name and from its repository (`.github/packagist.php`, also run before tagging).

### Known limits

- **The admin's own pages limit scripts less than the site's:** their security policy restricts frames, plugins and the base address, not where scripts come from (as in 0.2).
- **The German and Macedonian texts of quire/privacy and quire/analytics are drafts** until a native speaker checks them.

### Upgrading

A patch release: sites on `^0.3` take it with their next update. Nothing to do, and no migration.

## [0.3.1] - 2026-11-14

A site that stops pinning keeps its admin and its theme, and the admin says why a change couldn't be made.

- **Stopping pinning keeps what the site ran:** while a site's extensions and theme are pinned in its configuration, Quire records them in the database each time its migrations run. When the site stops pinning, the first run enables those extensions and chooses that theme, the way the admin would (checked, and in the audit log), and rebuilds the site. Before, the site came up with no extension enabled, not even the admin, and on the default theme. `quire:about` warns about a site that lost them on an earlier version. See "Stop pinning" in docs/extensions.md.
- **The admin says why the site couldn't be rebuilt:** when enabling an extension or choosing a theme fails while the site is rebuilt, e.g. because a template loads Google Analytics directly while quire/privacy is enabled, the change is undone as before, and the message now gives the reason rather than "Fix the problem shown above", which the admin never showed.
- **`quire:theme:lint` leaves e-mails out of the security policy's checks:** e-mails are styled inline and no mail client applies the site's policy, so their `style` attributes are no longer reported, Quire's own included.
- **`quire:theme:lint` says when a tag would really be printed twice:** for a hand-written `robots`, `og:image` or `article:*` tag, which `quire_head()` prints only on the pages where something sets it, the warning says so, rather than that every page has it twice.

### Known limits

- **The admin's own pages limit scripts less than the site's:** their security policy restricts frames, plugins and the base address, not where scripts come from (as in 0.2).
- **The German and Macedonian texts of quire/privacy and quire/analytics are drafts** until a native speaker checks them.

0.3.0's limit that Google Analytics hadn't run against Google's real script no longer applies: on a live site with a real property and Google's own script, nothing reached Google before a visitor chose or after they refused (also after a reload), hits arrived once they allowed analytics, and the addresses sent carried no tokens.

### Upgrading

A patch release: sites on `^0.3` take it with their next update. It has one new migration in Quire itself, run when the site starts, which adds a table for what a pinned site runs.
- A site whose extensions are pinned (`quire.extensions.pinned: true`) and that means to stop pinning: update to 0.3.1 while still pinned, and let it start once, before removing the pin (see "Stop pinning" in docs/extensions.md).

## [0.3.0] - 2026-11-13

Visitors are asked before another company's service runs, Google Analytics comes in that way, and owners see how their site is set up.

- **Privacy and cookies (`quire/privacy`, new):** extensions and themes declare the services of other companies they use (analytics, videos, fonts), and visitors are asked about them in a banner and a settings dialog: accept and reject alike, nothing on in advance, Global Privacy Control and Do Not Track respected, asked again only about what changed. A service's script runs only once it's allowed. Each choice is kept as proof, with what the visitor was told, for as long as the owner sets. Embeds of trusted shortcodes (a video player) wait in a placeholder until the visitor loads them once or allows the service. `[[privacy_services]]` lists the services in the site's privacy notice. The owner sets it all in the admin, under "Privacy and cookies", which also previews the banner in the site's look and looks a visitor's choice up by its ID. See docs/privacy.md.
- **Analytics (`quire/analytics`, new):** Google Analytics 4, turned on by its measurement ID in the admin's settings, loaded only once visitors allow analytics (Consent Mode v2, advertising off), without tokens or e-mail addresses in the addresses it sends, and never on sign-in pages, previews or error pages. Templates mark events in plain HTML (`data-quire-event`). See docs/analytics.md.
- **One security policy, Quire's:** Quire sends the `Content-Security-Policy` of the site's pages, its sign-in pages (which never get other sites' hosts) and stored files. Other sites' hosts come only from quire/privacy's services, which visitors are asked about, and from the site's configuration (`quire.csp.sources`). A template that loads a service visitors are asked about directly stops the site from being built, and `quire:theme:lint` also warns about what the policy blocks and checks a theme's own cookie banner. See docs/security.md.
- **One head for every page:** `quire_head()` prints each head tag once, and extensions add theirs with `Extend\Head`.
- **The site's setup in the admin:** Site → Setup shows the site's address, whether it sends e-mails (with a test e-mail to yourself), and the security policy with every host it allows and why. Home warns when the policy only reports in production. "Look" shows what the checks find for every theme before it's used.

### Changed in a way that can break a site

- **Quire sends the security policy of the site's pages.** A site that sends its own (e.g. in its Caddyfile) gets both, and browsers apply both, so it should remove its own (see Upgrading).
- **Extensions' compiler passes run** (they never did before, see Fixed). A pass that was written but never ran now takes effect; passes after "before removing" are refused when the container is built.
- **`'strict-dynamic'` in `quire.csp.sources` is refused while quire/privacy is in use:** under it, browsers ignore the policy's hosts, which is what keeps services from loading before consent.
- New in 0.3 and not a change from 0.2: `Quire\Theme\ThemeCheckInterface` (with `rendersTheme()`), quire/privacy and quire/analytics. An extender that set Google Analytics' ID in `extend.php` existed only during 0.3's development and never shipped; the ID is a setting in the admin.

### Fixed

- An extension's compiler passes (`Extend\Services::compilerPass()`) never ran: extensions boot while the container is compiled. They run now, before Quire's own checks.

### Known limits

- **Google Analytics hasn't run against Google's real script yet.** quire/analytics is tested in browsers with a stand-in for gtag.js, which checks what Quire hands it (no tokens in addresses, nothing before consent, nothing after withdrawal); a run on a site with a real Google Analytics property and Google's own script, which shows what Google sends, is still to come. Until then, try it on a test property first.
- **The admin's own pages limit scripts less than the site's:** their security policy restricts frames, plugins and the base address, not where scripts come from (as in 0.2).
- **The German and Macedonian texts of quire/privacy and quire/analytics are drafts** until a native speaker checks them.

### Upgrading

A new minor version: sites require `^0.2`, so they move to it only when told, and there are no new migrations in Quire itself (quire/privacy has its own, run when it's enabled).
- Sites run by Quire Server: `quire-server site:update <site> --to=0.3.0` (server contract 2, unchanged). The server's nightly updates stay on 0.2.
- Other sites: `composer require "quire/core:^0.3" "quire/admin:^0.3" "quire/theme-default:^0.3"` (and `composer require --dev "quire/testing:^0.3"` where it's used). The skeleton's files didn't change but for a comment in `frankenphp/Caddyfile`.
- Extensions and themes: require `"quire/core": "^0.3"`.

What changes for sites, themes and extensions:
- A site that sends its own `Content-Security-Policy` for its pages (e.g. in its Caddyfile) should remove it: Quire sends the policy now, and browsers apply every policy a response has, so a second one silently blocks what Quire's allows. Add hosts to `quire.csp.sources` instead (docs/security.md).
- Themes: `quire_seo()` is now `quire_head()`; the old name works until 1.0, and `quire:theme:lint` says where it's used.
- Extensions whose `extend.php` adds a compiler pass (`Extend\Services::compilerPass()`): passes never ran before, and do now. Check what yours does; passes after "before removing" are refused.
- quire/privacy and quire/analytics are new packages: `composer require "quire/privacy:^0.3" "quire/analytics:^0.3"` when a site needs them, then enable them in the admin. Sites run by Quire Server can't add packages yet; that comes with a Quire Server release.

## [0.2.2] - 2026-11-10

A site with a theme or an extension of its own builds for production, and the ones Quire makes install.

- **Themes and extensions in the site build for production:** the `Dockerfile` copies `themes/` and `extensions/` before Composer installs the packages from them, so a site with its own theme (`quire:make:theme`) or extension (`quire:make:extension`) no longer fails its production build, on Quire Server too. Sites without them build as before.
- **What the makers create installs:** the new theme's or extension's `composer.json` requires the Quire version the site runs (`^0.2`), and a test checks that the makers keep up with each new version.
- **Their tests run:** the makers add Quire's test kit (`quire/testing`, for development only) when the site doesn't have it, so `vendor/bin/phpunit -c themes/<name>` works in a new site.

### Upgrading

A patch release: sites on `^0.2` take it with their next update, with no new migrations. The skeleton's `Dockerfile` changed: sites run by Quire Server get it with the update unless they edited theirs (then the update shows the difference to merge); other sites can take it from https://github.com/quirecms/skeleton/blob/v0.2.2/Dockerfile.
- A theme or extension made with `quire:make:theme` or `quire:make:extension` on 0.2.0 or 0.2.1 requires `quire/core` `^0.1@dev`: change it to `^0.2` (and `quire/testing` the same) in its `composer.json`.

## [0.2.1] - 2026-11-10

Nobody finds out who has an account by trying to sign in or register.

- **Signing in takes the same time whether the account exists or not:** the password typed for an account that doesn't exist, or has no password (single sign-on only), is checked against a dummy hash made with the site's own settings, as Spring Security and Django do. Before, those answered without hashing, so a wrong password for a real account took visibly longer.
- **Registering does the same work for a new and a taken address:** the password is hashed for both, and both answer "Check your inbox".
- **Registration needs email confirmation:** it's open only while both settings are on, so the form never says an address is taken. The admin's settings say so.

### Upgrading

A patch release: sites on `^0.2` take it with their next update, with no new migrations and no change to the skeleton's files.
- Sites with registration on (`quire.auth.registration`) and email confirmation off (`quire.auth.email_verification`): registration closes, and the sign-in page no longer links to it, until confirmation is turned on (`bin/console quire:settings:set quire.auth.email_verification true`). Without confirmation, the form had to say whether an address already had an account.

## [0.2.0] - 2026-11-10

People editing together keep each other's changes, nobody can give out more than they hold, and a backup says when it lacks a file.

- **Two people editing one item:** changes are started from the version their author opened, and publishing merges them with what was published meanwhile, so both people's changes stay. The editor says when the live item changed since you started, and two tabs can't make two sets of changes. See "Changing published content" in docs/admin.md, and "Pending revisions" in docs/content.md.
- **Nobody acts beyond what they hold:** a role, an ability or a user is managed only by someone who holds everything it carries, so a user manager can't make themselves admin and a permission manager can't grant what they don't have. Settings that change who may do what name the ability they take. See docs/permissions.md.
- **"Confirm it's you":** the password again before changing someone else, roles, grants, extensions or the theme, for 10 minutes. Admins email a link to choose a new password instead of setting one, and changing someone's email address tells the old one.
- **Rules see the item:** every check about an item passes the item, so a rule such as "nobody edits a locked item" decides everywhere: the admin's editor, lists, bulk actions and history, and the command line. "View as" follows rules too, and is checked on every request.
- **Backups have every stored file, or say so:** a backup reaches disabled extensions' disks too, and one that lacks a file (missing, damaged, or on a disk nothing declares) is still written, says so in its manifest with why for each file, exits with 3 and is logged as failed. `--allow-incomplete` accepts it; restoring says so before it starts. The garbage collector keeps the files of disabled extensions. See docs/backups.md.
- **Server contract 2:** `quire:backup`'s exit codes and its manifest's `complete` and `absent` are part of the contract tools like Quire Server rely on. See "Tools that manage sites" in docs/docker.md.
- **The release feed vouches for the code:** each release names every package's commit, so a moved tag or other code served for a version is refused before it's built. Every workflow's actions are pinned by commit.

Fixes:
- A site's PostgreSQL comes back after a reboot, like the site that needs it.
- A site's build no longer waits for every disk of the machine to flush (`sync`): one slow mount stalled every build.
- `quire:about` is made even when the storage disks can't be checked; its warnings say so instead.
- The last backup is the last one recorded, even when the machine's clock was set back in between.
- A disk the site placed for a disabled extension no longer fails the build: it's kept for backups, not served.
- Symfony 8.1.11, with the fixes for the advisories published on 2026-11-04; CI audits the lock for advisories.

### Upgrading

A new minor version: sites require `^0.1`, so they move to it only when told, and there are no new migrations.
- Sites run by Quire Server: update the server first (`quire-server update`; it needs a release that keeps server contract 2, and an older one refuses 0.2.0 and says so), then `quire-server site:update <site> --to=0.2.0`. The server's nightly updates stay on 0.1.
- Other sites: `composer require "quire/core:^0.2" "quire/admin:^0.2" "quire/theme-default:^0.2"` (and `composer require --dev "quire/testing:^0.2"` where it's used), then take the skeleton's new `compose.yaml` (PostgreSQL restarts by itself) and `Dockerfile` from https://github.com/quirecms/skeleton/tree/v0.2.0, and build again.
- Extensions and themes: require `"quire/core": "^0.2"`.

What changes for the people and scripts that use a site:
- `quire:backup` exits with 3 for a backup that's written but lacks stored files, where it exited with 0. A script that treats any other exit code as a failure now sees one; `--allow-incomplete` accepts it for a run.
- Admins no longer choose other people's passwords: they email them a link to choose one. Changing someone else, roles, grants, extensions or the theme asks for your password again ("Confirm it's you", for 10 minutes); someone without a password signs in again.
- Settings that change who may do what (grants, roles) or run code (the theme) take their own ability, not only the settings one, and an import of settings is all or nothing.

For extensions: permission rules now get the item in every question about one (editing, publishing, reviewing, deleting), as `Quire\Content\Action\ContentAccess` asks them. A rule that decided without it still works; one that refused when it had no item now sees one. Extensions' list actions are offered only on items the user may edit.

## [0.1.2] - 2026-10-28

Sites build on Quire's runtime images, and each release comes with a signed feed.

- **Quire's runtime images:** a site's `Dockerfile` now builds on `ghcr.io/quirecms/runtime:8.5` (and `8.5-builder`): PHP 8.5 with Quire's extensions, FrankenPHP and the PostgreSQL tools, rebuilt every week with PHP's, FrankenPHP's and Debian's security fixes, and signed. A site gets those fixes at its next build, without waiting for a Quire release, and no longer compiles PHP's extensions itself. Quire Server checks their signature, and builds its sites again on a newer one every night. See "The runtime images" in docs/docker.md.
- **The release feed:** every release publishes its notes, the security fixes it brings, what to do when updating and what it requires, signed, for tools that update sites (Quire Server reads it before an update changes a site's Quire).
- **The skeleton is built from the application** of Quire's repository: new sites get exactly the files Quire is developed and tested with.

### Upgrading

Sites run by Quire Server get the new `Dockerfile` with this update, unless they edited theirs (then the update shows the difference to merge). Other sites can take it from the skeleton (https://github.com/quirecms/skeleton/blob/v0.1.2/Dockerfile) and build again with `docker compose --env-file prod.env build --pull`; their own Caddyfile, PHP settings and entry point don't change.

## [0.1.1] - 2026-10-27

Quire sites can now be managed by Quire Server, and run behind another web server.

- **The server contract (version 1):** `quire:about` says what a site runs (its Quire, its migrations, its contract), and every site's Compose files carry labels a tool can find it by. See "Tools that manage sites" in docs/docker.md.
- **Installing with an invitation:** `quire:install --invite` emails the first admin a link to choose their password, instead of showing one.
- **Behind a proxy:** a site can run behind another web server or load balancer (`compose.proxy.yaml`), trusting its forwarded headers only from it.

### Upgrading

Nothing to do: sites update with `composer update "quire/*"`. To install with an invitation or run behind a proxy, see docs/docker.md.

## [0.1.0] - 2026-10-27

The first release of Quire, the extensible CMS for PHP, built on Symfony.

- **Content:** content types with typed fields, revisions, drafts and scheduled changes, reviews with comments, relations, full-text search, and URLs that never break old links.
- **Extensions and themes:** extensions add content types, fields, settings, pages, checks and assets; themes inherit from each other and can be previewed before they're used.
- **People:** accounts, roles and permissions, invitations, and registration, email confirmation and password reset (off by default).
- **The admin:** an editor written like a manuscript, lists with filters, a board and a calendar, settings as sentences, activity with undo, and keyboard and phone use throughout.
- **Running a site:** background jobs, storage on a volume or S3, backups of the database and files in one file, and a production setup with Docker (`compose.prod.yaml`, secrets in `prod.env`, security headers by default).

Start a site with `composer create-project quire/skeleton my-site` (see docs/docker.md).

[0.7.0]: https://github.com/quirecms/framework/releases/tag/v0.7.0
[0.7.0-rc.1]: https://github.com/quirecms/framework/releases/tag/v0.7.0-rc.1
[0.6.1]: https://github.com/quirecms/framework/releases/tag/v0.6.1
[0.6.1-rc.1]: https://github.com/quirecms/framework/releases/tag/v0.6.1-rc.1
[0.6.0]: https://github.com/quirecms/framework/releases/tag/v0.6.0
[0.6.0-rc.3]: https://github.com/quirecms/framework/releases/tag/v0.6.0-rc.3
[0.6.0-rc.2]: https://github.com/quirecms/framework/releases/tag/v0.6.0-rc.2
[0.6.0-rc.1]: https://github.com/quirecms/framework/releases/tag/v0.6.0-rc.1
[0.5.1]: https://github.com/quirecms/framework/releases/tag/v0.5.1
[0.5.0]: https://github.com/quirecms/framework/releases/tag/v0.5.0
[0.5.0-rc.3]: https://github.com/quirecms/framework/releases/tag/v0.5.0-rc.3
[0.5.0-rc.2]: https://github.com/quirecms/framework/releases/tag/v0.5.0-rc.2
[0.5.0-rc.1]: https://github.com/quirecms/framework/releases/tag/v0.5.0-rc.1
[0.4.0]: https://github.com/quirecms/framework/releases/tag/v0.4.0
[0.3.2]: https://github.com/quirecms/framework/releases/tag/v0.3.2
[0.3.1]: https://github.com/quirecms/framework/releases/tag/v0.3.1
[0.3.0]: https://github.com/quirecms/framework/releases/tag/v0.3.0
[0.2.2]: https://github.com/quirecms/framework/releases/tag/v0.2.2
[0.2.1]: https://github.com/quirecms/framework/releases/tag/v0.2.1
[0.2.0]: https://github.com/quirecms/framework/releases/tag/v0.2.0
[0.1.2]: https://github.com/quirecms/framework/releases/tag/v0.1.2
[0.1.1]: https://github.com/quirecms/framework/releases/tag/v0.1.1
[0.1.0]: https://github.com/quirecms/framework/releases/tag/v0.1.0
