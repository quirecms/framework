# Personal data requests

People may ask a site what it keeps on them, and ask for it to be deleted. Quire answers both from one place: every package that keeps personal data takes part, so one request covers the account, emails waiting to be sent, and what extensions keep (form submissions, newsletter subscriptions, orders).

Data is found by **email address**. Addresses match whatever their case: `Ada@Example.org` and `ada@example.org` are the same person.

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
| Extensions | what each declares | what each erases |

**No one else's data.** An export holds the person's own data only. An admin's activity says what they did and to which kind of thing (e.g. "user.roles_changed, user, 0192…"), never the other person's name or address.

**Not covered:**
- content items (the site's publications, edited in the admin);
- consent answers from the cookie banner: they're kept under a random ID in the visitor's browser, not under an address, so the site can't link them to a person;
- emails already sent: they're with the mail provider;
- copies in backups, until the backups rotate.

## What's kept after a request

A request is recorded with its kind, times, how the person's identity was checked, and how many rows each part exported, erased or kept. Once it ends, its email address is deleted and only a one-way fingerprint stays (HMAC-SHA256 with a key the site made when it was installed), so a repeated request is recognized without keeping the address. The audit log names the request, never the address.

## For extensions

An extension that keeps personal data takes part by implementing `Quire\PersonalData\PersonalDataExporterInterface` and `Quire\PersonalData\PersonalDataEraserInterface` in a service: see [extensions](extensions.md#personal-data). The interfaces are experimental until two packages besides core take part, so they may still change.
