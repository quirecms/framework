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

## What's kept, and for how long

One row per address: its status (waiting, subscribed, unsubscribed), where it signed up, what it agreed to (the signup's text in the visitor's language, or the version of the form whose box it ticked), and the dates. Confirm links are kept only as hashes.

- An address that never confirms is deleted 30 days after its last confirm link.
- An unsubscribed address is deleted 30 days after it unsubscribed.
- A subscribed address is kept while it's subscribed.

A person's subscription is part of their [personal data](personal-data.md) requests: it's exported, and erased with its links.

## Themes

The pages and mails are templates a theme can replace: `@quire_newsletter/signup.html.twig` (the form; keep its hidden fields), `page.html.twig`, `sent.html.twig`, `limit.html.twig`, `confirm.html.twig`, and `email/confirm.{html,txt}.twig` and `email/block.{html,txt}.twig` (the button a form's mail carries).
