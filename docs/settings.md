# Settings

Site settings are values you can change while the site runs, without editing code or redeploying: the site title, how many reviews to show per page, whether comments need approval, and so on. Quire core and each extension declare their own settings, and the values live in PostgreSQL.

## Viewing settings

```bash
bin/console quire:settings:list
```

```
 ------------------ ---------------- ---------- -------- -------------
  Key                Value            Source     Type     Declared by
 ------------------ ---------------- ---------- -------- -------------
  site.description                    default    string   core
  site.title         My site          database   string   core
 ------------------ ---------------- ---------- -------- -------------
```

Pass a prefix to see only some settings, e.g. `bin/console quire:settings:list acme-reviews.`. Sensitive settings, such as API keys, are shown as `(hidden)`.

The **Source** column shows where each value comes from:

| Source | Meaning |
|--------|---------|
| `environment` | An environment variable sets it (see below), and it can't be changed with commands |
| `database` | Someone changed it from its default |
| `default` | The value the setting was declared with |

To print a single value, e.g. in a script:

```bash
bin/console quire:settings:get site.title
```

## Changing settings

Admins change settings in the admin interface, under "Site": the site's own in General, a feature's on its page (see [admin](admin.md#managing-the-site)), or on the command line:

```bash
bin/console quire:settings:set site.title "My site"
bin/console quire:settings:set acme-reviews.require_approval false
bin/console quire:settings:set acme-reviews.per_page 50
bin/console quire:settings:set acme-reviews.tags '["php", "cms"]'
```

A disabled extension's settings are kept, and apply again when it's enabled. `quire:settings:clear` removes a stored value, declared or not: a declared setting goes back to its default, and a disabled extension's is gone. Use it, for example, on a copy of a site that mustn't keep the original's analytics ID:

```bash
bin/console quire:settings:clear quire-analytics.ga4_id
```

Values are checked against the setting's type:

| Type | Accepted values |
|------|-----------------|
| `string` | Any text |
| `bool` | `true`, `false`, `1`, `0`, `yes`, `no`, `on`, `off` |
| `int` | Whole numbers, e.g. `20` |
| `float` | Numbers, e.g. `1.5` |
| `enum` | One of the setting's choices |
| `list` | A JSON list of strings, e.g. `'["a", "b"]'` |
| `json` | Any JSON value |

Changes apply to the next request, with no restart.

To go back to the declared default:

```bash
bin/console quire:settings:set site.title --default
```

To copy settings from one site to another, or keep them in version control, export what the site changed as JSON or YAML and import it elsewhere:

```bash
bin/console quire:settings:export > settings.json      # what's stored, not defaults (--all) nor sensitive settings (--include-sensitive)
bin/console quire:settings:export --format yaml > settings.yaml
bin/console quire:settings:import settings.yaml --dry-run   # every difference, nothing changed
bin/console quire:settings:import settings.yaml
```

In code, `Quire\Settings\SettingsTransfer` does the same: `export()`, `toYaml()` or `toJson()`, `parse()` a file, `plan()` the import to look at what would change, and `apply()` it.

An import checks every value that differs from the site's before it changes any: when one doesn't fit, or a key isn't declared by an enabled extension (unless `--skip-unknown`), nothing changes. Settings the file doesn't list keep their value.

## Setting values with environment variables

Every setting can be fixed with an environment variable, which takes precedence over the value in the database. This is useful for values that differ per environment, or that must not be changed at runtime.

The variable name is `QUIRE_SETTING__` followed by the key in capitals, with `.` replaced by `__` and `-` by `_`:

| Setting | Environment variable |
|---------|----------------------|
| `site.title` | `QUIRE_SETTING__SITE__TITLE` |
| `acme-reviews.per_page` | `QUIRE_SETTING__ACME_REVIEWS__PER_PAGE` |

Values use the same format as `quire:settings:set`. A setting fixed by an environment variable can't be changed with commands; you'll get an error naming the variable.

> Don't use settings for secrets such as database passwords or OAuth client secrets. Use [Symfony secrets](https://symfony.com/doc/current/configuration/secrets.html) or plain environment variables for those.

## Core settings

| Key | Type | Default | Description |
|-----|------|---------|-------------|
| `site.title` | string | `Quire` | Shown in the browser tab and the site header |
| `site.description` | string | (empty) | A short description of the site, used by search engines and when the site is shared |
| `site.share_image` | string | (none) | The image shared with pages that have none of their own: a URL, or a path on the site |
| `site.locale` | string | `en` | The language of the site and of new content, as a language tag such as `en`, `de` or `pt-BR` |
| `site.security_contacts` | list | `[]` | Whom to tell about a security problem: `mailto:` addresses, `https://` addresses or `tel:` numbers. While there's one, the site serves [security.txt](#securitytxt). |
| `site.security_policy` | string | (none) | How to report a security problem: a page of the site, e.g. `/security`, or an `https://` address |
| `site.security_reviewed_at` | string | (none) | When the security contacts were last checked, as `YYYY-MM-DD`; set when they or the policy change |
| `quire.auth.password_login` | bool | `true` | Whether users can sign in with a password (see [users](users.md#signing-in)) |
| `quire.auth.registration` | bool | `false` | Whether visitors can create an account, as members (see [users](users.md#registration-and-password-reset)) |
| `quire.auth.email_verification` | bool | `false` | Whether people who register confirm their email before they can sign in |
| `quire.auth.password_reset` | bool | `false` | Whether users who forgot their password can choose a new one through an emailed link |
| `quire.mail.from` | string | (empty) | Who every email comes from, extensions' too (see [mail](mail.md)), e.g. `News <news@example.com>`; empty for the site title and `noreply@` the site's domain |
| `quire.permissions.grants` | json | `[]` | Abilities granted to or revoked from roles, on top of the defaults. Change them with `quire:permissions:grant` and `revoke` (see [permissions](permissions.md)). |
| `quire.permissions.roles` | json | `[]` | Roles the site added, by name, with their labels. Change them with `quire:permissions:create-role` and `delete-role` (see [permissions](permissions.md#roles)). |
| `quire.permissions.security_contact` | string | (empty) | The email address told whenever a [protected permission](permissions.md#protected-permissions) is given in the admin. It can only be set on the command line. |
| `theme.active` | string | `quire-theme-default` | The site's theme. Change it with `quire:theme:use` (see [themes](themes.md)). |
| `quire.content.revisions_keep` | int | `50` | How many revisions to keep per content item. Older ones are deleted when a new one is saved. `0` keeps all. |
| `quire.storage.gc_grace_days` | int | `1` | For at least how many days the daily clean-up keeps stored files nothing uses any more, counted from when it finds them unused (see [storage](storage.md#cleaning-up)) |
| `quire.audit.retention_days` | int | `365` | For how many days the [audit log](audit.md) keeps entries; `0` keeps them forever |
| `quire.jobs.failed_retention_days` | int | `7` | For how many days [jobs](jobs.md) that failed after their retries, e.g. emails that couldn't be sent, are kept; at least `1` |
| `quire.feeds.full_text` | bool | `false` | Whether lists' [Atom feeds](content.md#feeds) carry each item's whole text, without its shortcodes, rather than its summary alone |
| `quire.content.changes_need_approval` | bool | `false` | Whether [pending revisions](content.md#pending-revisions) must be approved by a reviewer before they're published |

### security.txt

While `site.security_contacts` has a contact, the site serves `/.well-known/security.txt` ([RFC 9116](https://www.rfc-editor.org/rfc/rfc9116)), which tells security researchers whom to write to:

```
Contact: mailto:security@example.com
Expires: 2027-12-07T00:00:00Z
Policy: https://example.com/security
Preferred-Languages: en
Canonical: https://example.com/.well-known/security.txt
```

- **Expires** is 364 days after `site.security_reviewed_at`, the day the contacts were last checked. It's set when the contacts or the policy change; when you've checked that they still hold, set it to today, in the admin (Site → General, Security contacts) or with `bin/console quire:settings:set site.security_reviewed_at 2026-12-08`. The date never moves by itself: a file that renewed itself would vouch for contacts nobody looked at.
- From 30 days before it expires, `quire:about` warns, and keeps warning after it has. The file is still served then, with its date, so researchers can judge it.
- While the contacts were never checked (e.g. they're set by an environment variable), the file isn't served, and `quire:about` says so.
- `Policy` given as a path, and `Canonical`, use the site's configured address (`DEFAULT_URI`), never the address a visitor reached it by. Without a configured address, both are left out.
- `Preferred-Languages` is the site's language, `site.locale`.
- A `public/.well-known/security.txt` of your own is served by the web server instead. The file isn't signed.

Extensions and themes document their own settings. Templates can read the settings marked as exposed, among them `site.title`, `site.description` and `site.locale` (through the `site` variable) and every theme setting.
