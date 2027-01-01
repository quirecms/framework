# Newsletter

`quire/newsletter` keeps a list of people who asked for the site's newsletter and confirmed it by email. It needs `quire/forms`. It's experimental, and may change before 1.0.

## Signing up

- **On any page:** `{{ quire_newsletter_signup('footer') }}` in a theme template shows the signup form: an email address, what the visitor agrees to, and a button. The argument says where the form is (lowercase letters, digits and hyphens), and is kept with the address.
- **On its own page:** `/newsletter`.
- **From a form:** any `quire/forms` form can offer an unticked box (see [opt-in boxes](forms.md#opt-in-boxes)):

  ```php
  new Form('pdf')
      // …
      ->optIn('newsletter', 'quire-newsletter.subscribe', 'Also send me the newsletter', 'Optional. We ask you to confirm in the email.'),
  ```

  A form that mails the visitor itself (one that [delivers a file](forms.md#delivering-a-file)) carries the confirm button in that mail, so they get one mail, not two. Any other form gets a confirm mail of its own.

Nobody is on the list until they press the button behind the link in the confirm mail. Opening the link only shows a page with that button, so mail scanners, which open every link, confirm nothing. A link works for 7 days, and an expired one can ask for a new one.

Every signup gets the same answer, whether the address is new, waiting for confirmation or already subscribed, and only an address that isn't subscribed yet gets a mail. The form never tells whether an address is on the list, and can't be used to mail people who are. It's protected as `quire/forms`' forms are: a signed token, the site's own page, a limit per network address, and a field only scripts fill in. One address is signed up at most 3 times a day, and not twice within a minute.

## Issues

An issue is a subject and a text in Markdown, sanitized like content, without images (mail clients would load them from the site, which tells it who read what) or shortcodes. Links in it are made absolute at the site's address. Nothing in an issue tracks its readers.

An issue is sent once, to the addresses subscribed when it's sent, through the **bulk email transport** (`MAILER_BULK_DSN`, see [email](mail.md#bulk-email)); without one, no issue is sent, and the site report says so. It goes out in the background, a batch a minute (the "Issues sent a minute" setting, 50 by default). That paces how fast mails are handed to the transport, not how fast the provider delivers them: a provider with its own limits queues them. Each mail is marked sent as soon as the transport takes it; a worker that stops is taken over after 10 minutes, so a mail may go twice, but none is lost. An address that unsubscribes meanwhile is skipped.

### In the admin

**Site → Newsletter** shows the issues and the subscribers, by status (subscribed, unconfirmed, unsubscribed), with where each signed up. It takes the protected permission "Newsletter", which no role has until it's given, admins included: addresses are personal data, and an issue goes to all of them.

- **Write an issue** starts a draft; `?item=<id>` starts it from a published item (its title, summary and a link to it). A draft shows a preview as subscribers get it.
- **Send a test to me** mails the draft to your own account's address, as subscribers get it, with an unsubscribe link that works for nobody.
- **Send it to N subscribers** asks you to confirm it's you (if you didn't in the last few minutes), says how many it goes to, and sends it once. The audit log records who sent it, and to how many.
- **Download all as CSV** asks the same, and is recorded in the audit log. A value that a spreadsheet would read as a formula starts with `'`.

## Unsubscribing

Every issue carries its own unsubscribe link, in its footer and in the headers mail programs use for their own "Unsubscribe" button (RFC 8058 one-click). The link works as long as the address is on the site's records.

- Opening it shows a page with one button, and changes nothing.
- A mail program's one-click unsubscribes at once, with no page.
- The page then offers to subscribe again, without another confirmation: the link proves the address.

A link that isn't one gets the same answers and changes nothing.

## Bounces and spam complaints

With Postmark, the newsletter hears of addresses that bounce for good or complain of spam, through a webhook:

1. Run `bin/console quire:newsletter:webhook`. It shows a URL (`/newsletter/events/postmark`) and HTTP Basic credentials, once; the password is kept only as a hash. Running it again makes new ones and ends the old ones.
2. In Postmark, add a webhook to the stream that sends issues, for Bounce, Spam Complaint and Subscription Change, with that URL and those credentials.

A hard bounce or a spam complaint deletes the subscriber, and keeps a fingerprint of the address (not the address; keyed with the site's own key, so rotating the app secret doesn't forget it) so it's never mailed again: typed in again, it gets the same answer as any address, and nothing is sent. Erasing a person's data doesn't remove that hash. An unsubscribe at Postmark unsubscribes the address. Soft bounces change nothing. Requests without the credentials get 401; every other gets the same answer, whatever address it names.

The site report says when issues are sent without the webhook set up, or when it has been quiet for 30 days while issues went out.

## What's kept, and for how long

One row per address: its status (waiting, subscribed, unsubscribed), where it signed up, what it agreed to (the signup's text in the visitor's language, or the version of the form whose box it ticked), and the dates. Confirm links are kept only as hashes.

- An address that never confirms is deleted 30 days after its last confirm link.
- An unsubscribed address is deleted 30 days after it unsubscribed. Signing it up again doesn't erase that it unsubscribed, until it's confirmed.
- A subscribed address is kept while it's subscribed.

A person's subscription is part of their [personal data](personal-data.md) requests: it's exported with the issues sent to it, and erased with them and its links. The record of which issues went to an address is kept while it's subscribed.

## Themes

The pages and mails are templates a theme can replace: `@quire_newsletter/signup.html.twig` (the form; keep its hidden fields), `page.html.twig`, `sent.html.twig`, `limit.html.twig`, `confirm.html.twig`, `unsubscribe.html.twig`, and `email/confirm.{html,txt}.twig`, `email/block.{html,txt}.twig` (the button a form's mail carries) and `email/issue.{html,txt}.twig` (the issue frame; keep it free of remote images).
