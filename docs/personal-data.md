# Personal data requests

People may ask a site what it keeps on them, and ask for it to be deleted. Quire answers both from one place: every package that keeps personal data takes part, so one request covers the account, emails waiting to be sent, and what extensions keep (form submissions, newsletter subscriptions, orders).

Data is found by **email address**. Addresses match whatever their case: `Ada@Example.org` and `ada@example.org` are the same person.

## In the admin

**People → Personal data requests** answers requests. Admins have this right only when it's granted to them: on their page under **People**, or for a role under **People → Roles**: the protected permission "Personal data".

1. **New request**: whether they ask for a copy or for erasure, their email address, and how it's checked that it's them:
   - **Email them a link to confirm** (recommended): the request runs once they open the link and confirm, within 7 days. The same email goes out whether or not the site knows the address, so a request reveals nothing to whoever made it.
   - **I checked it another way**, e.g. in person: say how in the note, which stays with the request. It runs at once.
2. **A copy** is zipped and mailed to them as a link that works 3 times within 72 hours. You can download it from the request too.
3. **Erasing** mails them what each part erased and kept, and why. An account waits for you: delete it under People, choosing who gets its content, then close the request with a note of what you did.

Starting an erasure and downloading a copy ask you to confirm it's you again. A request that failed can be run again, from where it stopped.

Every night, requests nobody confirmed expire, copies past their 72 hours are deleted, and failed requests expire after 30 days. A request that still holds the address 7 days after it was confirmed, e.g. because its email kept failing, expires too, unless it's waiting for you. Ended requests are deleted after two years.

## On the command line

The operator vouches for the person's identity, so nothing is mailed to them.

```bash
# Everything the site keeps on the address, as JSON (their own data only)
bin/console quire:personal-data:export ada@example.org --output=ada.json

# Erase it: asks for confirmation, then lists what each part erased and kept, and why
bin/console quire:personal-data:erase ada@example.org
```

The export file is readable only by you. It's the person's data: hand it to them, then delete it.

## What's covered

| Part | Exported | Erased |
|---|---|---|
| Account | profile, sign-ins with other services, preferences, emailed links, activity in the admin, changes others made to the account, content they're the author of, review comments | emailed links sent to the address without an account. **The account itself is kept** until an admin deletes it under Users, where its content is given to someone else or left without an author; the request stays open until then. |
| Emails not sent yet | subject and state of emails waiting to be sent, or failed | deleted |
| Form submissions (quire/forms) | each submission whose subject's address it is, under the labels it was sent with | deleted |
| Extensions | what each declares | what each erases |

**No one else's data.** An export holds the person's own data only. An admin's activity says what they did and to which kind of thing (e.g. "user.roles_changed, user, 0192…"), never the other person's name or address.

**Not covered:**
- content items (the site's publications, edited in the admin);
- consent answers from the cookie banner: they're kept under a random ID in the visitor's browser, not under an address, so the site can't link them to a person;
- emails already sent: they're with the mail provider;
- copies in backups, until the backups rotate.

## What's kept after a request

A request is recorded with its kind, times, how the person's identity was checked, and how many rows each part exported, erased or kept. An export's rows stay only in its zip file. Once it ends, its email address is deleted and only a one-way fingerprint stays (HMAC-SHA256 with a key the site made when it was installed), so a repeated request is recognized without keeping the address. The audit log names the request, never the address.

## For extensions

An extension that keeps personal data takes part by implementing `Quire\PersonalData\PersonalDataExporterInterface` and `Quire\PersonalData\PersonalDataEraserInterface` in a service: see [extensions](extensions.md#personal-data). The interfaces are experimental until two packages besides core take part, so they may still change.

### Recognizing an address without keeping it

`Quire\PersonalData\AddressFingerprints::of(EmailAddress $email, string $purpose)` gives 32 bytes that recognize the address later, e.g. on a list of addresses never to mail again. It's keyed with the site's own key, made at install and kept in the database (so in backups), not with the app secret, so rotating `APP_SECRET` after an incident doesn't forget them. The purpose starts with the extension's ID (e.g. `acme-crm.blocked`), and each purpose gets fingerprints of its own. A fingerprint can't be read back, but whoever has the database can check a guessed address against it. Experimental.
