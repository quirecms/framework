# Mail

Quire sends email in the background, with retries: the account emails (password links, invitations, confirmations) and the emails of extensions. Every email comes from the site's sender, links to the site's address, is written in one language, has an HTML part and a text part, and can be restyled by the site's theme.

## Setting it up

- **The mail server** is set by whoever runs the site: `MAILER_DSN` (Symfony's `framework.mailer.dsn`), e.g. `smtp://user:pass@smtp.example.com:587` or a provider's DSN. On Quire Server it's `site:mail`. It holds a password, so it's never shown: the admin's Setup page says only whether it sends. In development, Mailpit catches every email.
- **The sender** is the setting `quire.mail.from`, e.g. `Tournament news <news@example.com>`. Empty, it's the site's title and `noreply@` the site's domain. Use an address of a domain whose SPF and DKIM records allow the mail server to send for it.
- **The site's address**, `DEFAULT_URI` (`framework.router.default_uri`), is what links in emails name (see [search and sharing](seo.md#the-sites-address)). Without it, emails link to the host a request named only when `framework.trusted_hosts` checks it, and otherwise aren't sent.

Emails are sent by the jobs worker (see [jobs](jobs.md)). An email the mail server refuses is retried for about 20 minutes, then kept with the failed jobs for `quire.jobs.failed_retention_days` days (default 7), so it can be looked at (`bin/console messenger:failed:show --transport=quire_failed`) and retried. The admin's Setup page counts those emails but never shows them. [Backups](backups.md) leave the job queue out, so restoring one never sends an email again.

## Sending email from an extension

`Quire\Mail\Mailer` sends a `Quire\Mail\Mail`:

```php
use Quire\Mail\Mail;
use Quire\Mail\Mailer;
use Quire\Mail\MailNotConfiguredException;

final readonly class NotifyOwner
{
    public function __construct(private Mailer $mailer) {}

    public function __invoke(Submission $submission, string $owner): void
    {
        try {
            $this->mailer->send(Mail::to($owner)
                ->template('@acme_forms/email/notify')   // notify.html.twig and notify.txt.twig
                ->subject('New message from {name}', ['name' => $submission->name], 'acme-forms')
                ->context(['submission' => $submission, 'url' => $this->mailer->link('acme_forms_inbox')])
                ->replyTo($submission->email, $submission->name));
        } catch (MailNotConfiguredException) {
            // The site sends no email: say so, or offer a mailto: link.
        }
    }
}
```

| Method | What it sets |
|--------|--------------|
| `Mail::to($address, $name)` | The one recipient: an address alone, e.g. `ada@example.com`, and a name. Anything that isn't an address throws `InvalidArgumentException`, including `Ada <ada@example.com>` and lists. |
| `template($name)` | The templates, without `.html.twig` and `.txt.twig`, usually in the extension's [template namespace](extensions.md). Both are needed. |
| `subject($text, $parameters, $domain)` | The subject, translated in the email's language from the extension's translation domain. |
| `context($variables)` | The templates' variables. `email`, `site` and `recipient` are every email's (`Mail::RESERVED_CONTEXT`), so the context can't use them. |
| `locale($locale)` | The language of the subject and the templates, e.g. `de`. Without one, the site's (`site.locale`). |
| `replyTo($address, $name)` | Where replies go. |

`Mailer::link($route, $parameters)` gives an absolute URL at the site's address for the email.

**What happens when it's sent:**
- `send()` renders the email right away, in its language, then queues the finished email. Its templates and variables aren't stored: what you put in the context is read once, now, and an object in it is never kept in the queue.
- A missing template, a template error, a missing subject or a reserved variable throws `LogicException` from `send()`, where the caller can still show that something went wrong, not later in the worker.
- When the site sends no email (no mail server, or `null://`, which drops every email), `send()` throws `MailNotConfiguredException`, so the extension can offer another way. The account emails don't: they're dropped as before, so a sign-up or an invitation doesn't fail on a site without mail, and the admin's Setup page warns about it.

**What an email can't do, on purpose:**
- **Choose the sender.** Every email comes from `quire.mail.from`, so no extension can send in someone else's name, and the mail server's SPF and DKIM records cover every email. A visitor who wrote goes in the reply-to.
- **Add copies or headers.** There's one recipient per email, and no Cc, Bcc or custom headers. A name or subject with a line break can't add a header.
- **Attach files.** Link to them instead, with a link that expires (below).

### Bulk email

A newsletter's issue is bulk email: `Mail::bulk($unsubscribeUrl)` marks it so. It then:

- goes through the site's **bulk transport**, `MAILER_BULK_DSN`, e.g. a provider's broadcast stream, which keeps marketing mail apart from the site's own (password resets, download links), as providers ask. Without it, `send()` throws `MailNotConfiguredException`: bulk email never goes through `MAILER_DSN`. A site that wants one stream for everything sets both alike. `Mailer::sendsBulk()` says whether it's set. Symfony's mailer chooses the transport by name (`bulk`), which a site can also set itself in `framework.mailer.transports`;
- gets the two headers that let a mail client unsubscribe in one press (RFC 8058): `List-Unsubscribe: <url>` and `List-Unsubscribe-Post: List-Unsubscribe=One-Click`. These are the only headers an extension can cause. The URL must be an https URL at the site's configured address (`DEFAULT_URI`, through `Mailer::link()`; without that address, bulk email isn't sent), and it must unsubscribe on a POST with the body `List-Unsubscribe=One-Click`, from anywhere, without a page.

A bulk email that waits in the queue while `MAILER_BULK_DSN` is removed is dropped when it's sent, never sent through `MAILER_DSN`. Experimental.

### Rules for emails that go to visitors

Extensions that email addresses visitors type (forms, downloads, newsletters) follow these rules, so the site can't be used to send mail for someone else:

- **An address nobody has confirmed gets only the site's own words.** A confirmation or a download link sent to an address a visitor typed doesn't repeat what else the visitor typed (their name, their message): otherwise anyone could send their text to anyone, signed with the site's DKIM key. The visitor's own text goes only to the site's owner.
- **A visitor's address goes in the reply-to only on emails to the site's owner.**
- **Every link that grants something expires on its own.** A download, confirm or unsubscribe link has its own expiry in the extension's data (with only a hash of its token stored). The days an email can wait in the queue or among the failed jobs aren't its only limit.
- **Limit how often a visitor can make the site send**, per address and per visitor, as the extension's form does.

## Templates

An extension's email is two templates in its namespace, e.g. `templates/email/notify.html.twig` and `templates/email/notify.txt.twig`, each extending the layout of its kind:

```twig
{# templates/email/notify.html.twig #}
{% extends 'email/layout.html.twig' %}

{% block body %}
    <p>{{ 'New message from {name}'|trans({ name: submission.name }, 'acme-forms') }}</p>
    <p><a href="{{ url }}">{{ 'Read it'|trans({}, 'acme-forms') }}</a></p>
{% endblock %}
```

```twig
{# templates/email/notify.txt.twig #}
{% extends 'email/layout.txt.twig' %}

{% block body %}{{ 'New message from {name}'|trans({ name: submission.name }, 'acme-forms') }}

{{ url }}{% endblock %}
```

Values are escaped in the HTML part and printed as they are in the text part. Mail clients ignore most CSS, so style the HTML part inline. The layouts, their blocks and variables, and how a theme changes them are in [themes](themes.md#emails).

## Account emails

Core's own emails are `email/<name>.html.twig` and `.txt.twig`: `password_reset`, `verify_email`, `account_exists`, `invitation`, `password_change`, `email_changed`, `strict_grant` and `mail_test`. A site or theme replaces one by placing a file at the same path in its `templates/`. They're in the site's language, since users have no language of their own yet.
