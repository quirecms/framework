# Forms

`quire/forms` puts forms on the site, e.g. a contact form. Visitors' submissions are mailed to the site, kept for as long as the form tells visitors, and never need a cookie. It's experimental until the form builder in the admin has shipped once.

```bash
composer require quire/forms
bin/console quire:extension:enable quire-forms
```

## Declaring a form

A site or an extension declares a form in its `extend.php`:

```php
use Quire\Forms\Extend\Form;
use Quire\Forms\FieldPrivacy;

return [
    new Form('contact')
        ->label('Contact')
        ->field('name', 'string', 'Your name', required: true, privacy: FieldPrivacy::identity('To address you', days: 365))
        ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To answer you', days: 365), subject: true)
        ->field('topic', 'enum', 'Topic', choices: ['Sales', 'Support'], privacy: FieldPrivacy::none(days: 730))
        ->field('message', 'text', 'Message', required: true, maxLength: 2000, privacy: FieldPrivacy::identity('To answer you', days: 90))
        ->notify(['office@example.com'])
        ->confirmation('Thanks! We answer within two working days.')
        ->acknowledge(),
];
```

- **Fields** take the types `string`, `text`, `int`, `float`, `bool`, `enum`, `list`, `date`, `datetime` and `quire-forms.email`, with the options content fields have (`required`, `choices`, `min`, `max`, `maxLength`, `help`). A form has 1 to 50 fields. Forms take no files, links to items or JSON. A `string` field takes up to 500 characters and a `text` field up to 10,000, unless it says otherwise.
- **Every field says what its values are**, with `FieldPrivacy`: `none` (not about a person, e.g. a topic), `contact` (an address, a phone number), `identity` (a name, what they wrote) or `sensitive` (health, beliefs). The last three say what the values are for, in up to 200 characters. Each field says how many days its values are kept, from 1 to 3650.
- **The subject.** A form with personal fields marks exactly one `quire-forms.email` field `subject: true`. It's the address the person's submissions are found by, to export or erase them ([personal data](privacy.md)), and the address the site replies to.
- `notify()` names who gets the submissions. Without it, the "Send submissions to" setting decides (admin, Settings, Forms), and without that the site's admins.
- `confirmation()` is what the visitor sees after sending, in place of the form.
- `acknowledge()` also mails the subject's address that the form was received. That mail holds only the confirmation and the site's name, never what the visitor wrote: nobody has checked the address is theirs, so otherwise anyone could make the site mail their text to anyone.

A field's ID comes from the form's and the field's names, so it's the same in every installation. Submissions keep values by field ID, with the form as it was when they were sent: its labels and what each field's values are kept for.

## On a page

Put the form in a page's text with a shortcode, or in a theme's template with `quire_form()`:

```
[[form name=contact]]
```

```twig
{{ quire_form('contact') }}
```

A name no form has shows nothing. After sending, the page shows the form's confirmation in its place (the address gets `?sent=contact`).

Themes can replace `@quire_forms/form.html.twig`, a field type's template (`@quire_forms/field/<type>.html.twig`, with `email` for `quire-forms.email`), the confirmation (`sent.html.twig`) and the page a form with something to correct is shown on (`page.html.twig`, which extends the theme's `layout.html.twig`). The stylesheet `quire-forms/forms.css` gives a plain layout that takes the theme's text color.

## What's taken

A form is sent to `POST /forms/<name>`. Without a session, Quire takes it only when:

- **it comes from the site's own page**: the browser's `Sec-Fetch-Site` says `same-origin`, or, from browsers without it, `Origin` is the site's own. A request with neither is refused;
- **it carries the token the form was rendered with**: signed with the application's secret, for that form, at least 3 seconds and at most 24 hours old, and taken once;
- **it's within the rate limit**: 5 submissions of a form per 15 minutes from one address. The address is the visitor's real one behind the site's proxy (`framework.trusted_proxies`), never a header a visitor sets;
- **the hidden field people don't see is empty.** A script that fills it in is told the form was sent, and nothing is kept.

The values are then checked as content fields are, and what's wrong is said under each field, with what the visitor typed kept. Nothing is kept until everything is right.

A kept submission is mailed in the background, so a mail server that's down never loses one. On a site that sends no emails, submissions are kept all the same, and `quire:about` warns that mail isn't set up.

## What it doesn't protect against

- **A person sending junk by hand.** The token, the rate limit and the hidden field stop scripts, not people. Check submissions before you act on them.
- **An address the visitor doesn't own.** The subject's address isn't confirmed. That's why the acknowledgement carries nothing the visitor wrote, and why it's the address you reply to, not one you trust.
- **Many addresses.** The rate limit is per address: a botnet gets a budget for each of its addresses.
