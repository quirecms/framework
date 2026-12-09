# Forms

`quire/forms` puts forms on the site, e.g. a contact form. Visitors' submissions are mailed to the site, kept for as long as the form tells visitors, and never need a cookie. It's experimental until the form builder in the admin has shipped once. Forms are declared in code, or made in the admin with no code.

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
- **The subject.** A form with personal fields marks exactly one `quire-forms.email` field `subject: true`. It's the address the person's submissions are found by, to export or erase them ([personal data](personal-data.md)), and the address the site replies to.
- `notify()` names who gets the submissions. Without it, the "Send submissions to" setting decides (admin, Settings, Forms), and without that the site's admins.
- `confirmation()` is what the visitor sees after sending, in place of the form.
- `acknowledge()` also mails the subject's address that the form was received. It's off unless a form asks for it. That mail holds only the confirmation and the site's name, never what the visitor wrote: nobody has checked the address is theirs, so otherwise anyone could make the site mail their text to anyone. An address gets at most one acknowledgement a day, from all forms together, so nobody can aim the site's mail at someone by sending a form many times. The address is remembered for that only as a keyed hash that expires.

### A field asked only sometimes

A field can be asked only when another field of the form has certain values, e.g. what the sender does only when they chose the topic "Pilot":

```php
->field('topic', 'enum', 'Topic', required: true, choices: ['Sales', 'Pilot'], privacy: FieldPrivacy::none(days: 730))
->field('role', 'enum', 'You are', required: true, choices: ['A plant', 'An integrator', 'Something else'],
    onlyWhen: ['topic' => ['Pilot']], privacy: FieldPrivacy::none(days: 730))
```

- **When the other field has one of the values,** the field is asked as any other: `required` applies, and its value is checked and kept.
- **Otherwise it isn't asked:** whatever was sent for it is neither checked nor kept, so a value left over in the browser, or sent by a script, never reaches the submission. The same holds while the other field is itself wrong: only that field gets an error. When the form is shown again to correct something, the field shows what was sent for it, so it isn't lost.
- **The condition is checked on the server,** so it holds without JavaScript. The form shows the field always, with "(required for Pilot)" or "(only for Pilot)" after its label. A theme may hide it with a script while the condition doesn't hold.
- `onlyWhen` names one other field of the form, of type `enum`, `bool` or `string`, that isn't itself asked only sometimes, and values it can have (an `enum`'s choices, `true` or `false`). The field may come before or after it.

It's declared in code only, and experimental: forms made in the admin can't ask a field only sometimes.

A field's ID comes from the form's and the field's names, so it's the same in every installation. Submissions keep values by field ID, with the form as it was when they were sent: its labels and what each field's values are kept for.

## Making a form in the admin

Site admins make and change forms under Site, Forms, **Add a form**, on the same field cards as content types. It takes the right to change content types ("Make and change content types in the admin"), since a form is part of the same schema:

- the form's name (fixed once made), label, the addresses submissions are mailed to, the text shown after sending, and whether the sender gets an acknowledgement;
- per field: name, label, type (the types above, and email address), order, help, options, required and retired, plus what its values are, what they're for and how many days they're kept;
- one email field marked as the subject, when any field is personal.

Saving checks the form as untrusted input, then rebuilds the site, which takes a few seconds; it asks you to confirm it's you first. Renaming a field keeps its values (they're kept by field ID). Retiring one takes it off the form and keeps its values until their time is over, or until you remove them with **Remove its values**, which asks you to type the field's name. While the site is pinned, forms made in the admin are shown read-only. Forms declared in code are changed in code.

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

## Delivering a file

A form can mail a visitor a link to a file instead of mailing the site, e.g. a publication's PDF for an email address. The file's field must be [withheld](media.md#where-files-go), so visitors can't download it directly:

```php
new Form('pdf')
    ->label('Get the PDF')
    ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To send you the link', days: 730), subject: true)
    ->delivers('publication', 'pdf'),
```

The publication's template shows the form for its item:

```twig
{% if item.fields.gated %}{{ quire_form('pdf', {deliver: item}) }}{% endif %}
```

The form is signed for that item: it can't be sent for another one. It shows nothing for an item whose file isn't withheld, isn't published, can't be seen by every visitor (e.g. a members-only item: the address isn't proven, so the file would reach whoever typed it), or is on a public disk (a public URL can be shared, so asking for an address would protect nothing). Those who may edit the item see a note saying why instead, and themes can replace it (`unavailable.html.twig`).

When the form is sent:

- The submission is kept like any other, and a link is mailed to its address, from the site's address, with Reply-To the form's first notified address (or the "Send submissions to" setting). The email tells its recipient to reply to have their address removed, so a form with neither isn't shown or sent: those who may edit the item see a note, and the site report a warning. The email names the item and says why it was sent; it has no images and nothing that tracks.
- Every answer says "check your inbox", whether the address asked before or not, and offers to send it again.
- One address gets at most 3 links a day, across forms, and one link per item a minute.

The link (`/forms/download/…`) works for 7 days and 5 downloads. Opening it changes nothing, since mail scanners open every link. Its button counts a download and sends the browser to a URL of the file that works for 10 minutes. An expired or used-up link offers to send a new one to the same address, which ends the one before. A link stops working when its item is unpublished or its file is no longer withheld.

A submission's page in the admin lists its links: when each was sent, until when it works, and how many times it was used. The links are exported with the submission, and erased with it. Links that ended over a month ago and were followed by a newer one are removed daily.

Themes can replace the email (`@quire_forms/email/download.html.twig` and `.txt.twig`), the page a link opens (`download.html.twig`), and what's shown after sending (`delivered.html.twig`, with `again.html.twig`). `Form::delivers()` and `quire_form()`'s `deliver` option are experimental, and may change before 1.0.

## Opt-in boxes

A form can offer an unticked box that hands the visitor's address to another extension when it's ticked, e.g. quire/newsletter's subscription:

```php
new Form('pdf')
    // …
    ->optIn('newsletter', 'quire-newsletter.subscribe', 'Also send me the newsletter', 'Optional. We ask you to confirm in the email.'),
```

The box is never ticked to start with and never required, and the form needs a subject (the address). The choice is kept with the submission, under the version of the form the visitor saw: that's the record of what they agreed to. The action runs in the background after the submission is kept; if it fails, the failure is logged, and the submission and the form's own mail are unaffected. A form that mails the visitor itself (one that [delivers a file](#delivering-a-file)) carries what the action adds, e.g. a confirm button, in that mail rather than sending a second one. While no enabled extension provides the action, the box isn't shown, and the site report says so.

### For extensions: opt-in actions and the submission guard

An extension provides an action by implementing `Quire\Forms\OptInActionInterface` (tagged automatically): `id()`, e.g. `acme-crm.lead`; `optIn(OptIn $optIn)`, with the address, the form, the submission, the version and whether the form mails the visitor itself; and `mailBlock(OptIn $optIn)`, what to add to that mail (`MailBlock`: HTML and text), or null. Both run in jobs, never in the visitor's request.

An extension with a form of its own (e.g. a signup) protects it as quire/forms protects its forms, with `Quire\Forms\SubmissionGuard`: show `token($name)` in a hidden `token` field and the hidden `website` field, then `check($request, $name)` before anything else. It returns `GuardResult::Passed`, or why not: `NotFromTheSite` (refuse, 403), `TooOften` (429, 5 in 15 minutes per form and address), `Script` (answer as if it worked, keep nothing) or `Expired` (show the form again). Its name starts with the extension's ID, e.g. `acme-crm.signup`. Both are experimental.

## What's taken

A form is sent to `POST /forms/<name>`. Without a session, Quire takes it only when:

- **it comes from the site's own page**: the browser's `Sec-Fetch-Site` says `same-origin`, or, from browsers without it, `Origin` is the site's own. A request with neither is refused;
- **it carries the token the form was rendered with**: signed with the application's secret, for that form, at least 3 seconds and at most 24 hours old, and taken once;
- **it's within the rate limit**: 5 submissions of a form per 15 minutes from one address. The address is the visitor's real one behind the site's proxy (`framework.trusted_proxies`), never a header a visitor sets;
- **the hidden field people don't see is empty.** A script that fills it in is told the form was sent, and nothing is kept.

The values are then checked as content fields are, and what's wrong is said under each field, with what the visitor typed kept. Nothing is kept until everything is right.

A kept submission is mailed in the background, so a mail server that's down never loses one. On a site that sends no emails, submissions are kept all the same, and `quire:about` warns that mail isn't set up.

## In the admin

**Site, Forms** lists the site's forms with how many submissions each keeps, and a form's submissions newest first. A submission shows under the labels it was sent with, with the date each value is removed, and a link to reply by email. A form no longer on the site (its extension disabled, its declaration removed) is listed while it keeps submissions.

- **Export as CSV** downloads every submission of a form: a column for each field any version of the form had, under its latest label. A cell a spreadsheet would run as a formula (starting with `=`, `+`, `-`, `@`, a tab or a carriage return) is written with a `'` in front, so nothing a visitor typed runs on your computer.
- **Delete** removes one submission with all its values.
- Exporting and deleting ask you to confirm it's you first, and are in the audit log (`quire-forms.submissions_exported`, `quire-forms.submission_deleted`), which points to the form or submission without copying what was sent.
- Submissions are personal data: only admins may see them, unless you give another role "See, export and delete form submissions" ([permissions](permissions.md)).

## How long submissions are kept

Every day (the job `quire-forms.prune`), each value is removed once its field's days are over, counted from when it was sent. A field's days are the shorter of what the form said when it was sent, which is what the visitor was told, and what it says now. Shortening a field's time so applies to what was sent before. Lengthening it never keeps a value longer than the visitor was told. A field the form no longer has keeps the time it was sent with. The subject's address goes with the subject's field, and a submission goes once it holds no value.

A field made in the admin and purged there has its values removed from every submission of its form at once. Renaming a field moves nothing: values are kept by field ID.

## A person's data

A request for a person's data ([personal data](personal-data.md)) covers their submissions, found by the subject's address, whatever its case. The export lists each one under the form's label, with when it was received and each value under the label it was sent with. Erasing deletes those submissions whole. A submission without a subject (a form with no personal fields) belongs to no one, and goes with its retention.

## What it doesn't protect against

- **A person sending junk by hand.** The token, the rate limit and the hidden field stop scripts, not people. Check submissions before you act on them.
- **An address the visitor doesn't own.** The subject's address isn't confirmed. That's why the acknowledgement carries nothing the visitor wrote, and why it's the address you reply to, not one you trust.
- **Many addresses.** The rate limit is per address: a botnet gets a budget for each of its addresses.
- **An address in another field.** Only the subject's address finds a submission. An address a visitor typed into a message, or a second email field, isn't searched.
- **Someone else's address as the subject.** A submission is found by the address it was sent with, so its owner's request gets what a stranger typed under it. The owner confirms the request by email, so the stranger can't.
- **A forwarded download link.** Whoever has the link gets its downloads until it ends: it's tied to an address, not to a person. The address is shown only masked on the link's page.
- **A file shared once it's downloaded.** The gate asks for an address. What's done with the file afterwards is out of its reach.
- **Reading the database.** Submissions are stored as they were sent, not encrypted: whoever can read the site's database or its backups can read them. Encrypting the disk is the host's job.
