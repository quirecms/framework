# Permissions

What users may do is decided by **abilities**: named things a role may do, such as `content.post.publish`. Each ability comes with default roles. Admins can change which roles have it, and extensions can add roles, abilities and rules of their own.

## Roles

| Role | Who |
|------|-----|
| `guest` | Everyone, signed in or not. Abilities granted to guests are granted to all. |
| `member` | Registered users, e.g. who comment |
| `editor` | Writing and publishing content |
| `admin` | Running the site: has every ability, except [protected ones](#protected-permissions) |

Users have one or more roles (see [users](users.md#roles)). Extensions can add roles, e.g. `moderator`, and so can the site:

```bash
bin/console quire:permissions:create-role translator "Translator" --from=editor   # starts with an editor's abilities
bin/console quire:permissions:create-role translator "Übersetzer"                 # renames it
bin/console quire:permissions:delete-role translator                              # takes it from its users too
```

The site's own roles are kept in the setting `quire.permissions.roles`. Roles that Quire and extensions declare can't be deleted.

## Using the admin

`quire.admin.access` lets users open the [admin interface](admin.md): every page in the route group `admin`, whichever extension adds it. Editors have it by default, and admins have every ability.

## Abilities of content

Every content type has eight abilities, e.g. for posts:

| Ability | Default roles |
|---------|---------------|
| `content.post.view` | guest |
| `content.post.view_drafts` | editor |
| `content.post.create` | editor |
| `content.post.edit_own` | editor |
| `content.post.edit_any` | editor |
| `content.post.publish` | editor |
| `content.post.review` | editor |
| `content.post.delete` | editor |

On the site, they mean:

- **Viewing**: visitors who may not view a type are asked to sign in by the firewall (on the sign-in page, then back), and signed-in users who may not are refused (403). Lists and `quire_content()` queries leave out the types the viewer may not view. To make posts members-only:

  ```bash
  bin/console quire:permissions:revoke guest content.post.view
  bin/console quire:permissions:grant member content.post.view
  ```

- **Previewing**: those who may view a type's drafts see its unpublished items at their URL, with a notice that the page is a preview. Previews are never cached or indexed. Lists show published items only, even to editors.

- `edit_own` is granted only for items the user wrote.

- `review` is for approving [pending revisions](content.md#pending-revisions), or asking for changes to them. Quire checks that authors don't approve their own changes; admin interfaces check the ability.

## Changing them

```bash
bin/console quire:permissions:list                       # every ability, and the roles that have it
bin/console quire:permissions:list --role=member         # what members may do
bin/console quire:permissions:list --prefix=content.page.
bin/console quire:permissions:grant editor acme-reviews.moderate
bin/console quire:permissions:revoke editor content.page.delete
bin/console quire:permissions:reset content.page.delete  # back to its default roles
bin/console quire:permissions:reset                      # undo every change
```

In the [admin interface](admin.md#users-and-roles), "Roles" has a page per role, and shows what saving changes before it does.

Changes are kept as differences from the defaults, in the setting `quire.permissions.grants`. So an extension enabled later brings its own defaults, and changes made earlier stay. They're part of [backups](backups.md) like every setting.

Only one change to who may do what happens at a time: each waits for the one before it, then starts from what's stored, so two people changing permissions at once don't undo each other's work.

## Protected permissions

Some abilities can do lasting harm, such as exporting or erasing a person's data. They're **protected** (declared `strict`): nobody has them until they're given, admins included. They're given on the command line, or [in the admin](#in-the-admin):

```bash
bin/console quire:permissions:give ada quire.personal_data.manage              # to one person
bin/console quire:permissions:give ada quire.personal_data.manage --take-back
bin/console quire:permissions:grant editor quire.personal_data.manage          # to everyone with a role
```

Abilities belong to roles, so giving one to a person makes a role that gives only it, e.g. `quire-personal_data-manage`, and gives them that role. It's deleted when the last person loses it. Change that role yourself, and the command no longer uses it.

`quire.permissions.grant_strict`, "Giving permissions" in the admin, is the right to give out every other one. `quire:install` gives it to the first admin. A site installed before gives it to someone once:

```bash
bin/console quire:permissions:give ada quire.permissions.grant_strict
```

- The last active person who has it can't lose it, be suspended or be deleted, on the command line either: give it to someone else first.
- Give them to people rather than to the Admin role: otherwise making someone an admin takes the steps below, and nobody can be added or invited as one.
- A role that was given something by an extension that's disabled now stays as it is in the admin: whether that's protected isn't known until the extension is enabled.
- Giving and taking them back is recorded in the [audit log](audit.md), whoever or whatever did it. Those entries can't be undone, and they stay when older ones are deleted.
- Not covered: what extensions' code does, environment variables, a restored backup, a settings import or `quire:settings:set` on the command line that brings back a role with its protected permissions (whoever still has a role of that name gets them), and roles mapped from a [host application](users.md), whose users aren't in the entry's count of people who have it.

### In the admin

A page that needs a protected permission says why it's protected, who has it and who can give it. Someone who holds `quire.permissions.grant_strict` gets "Give it…" there, on a role's page and on a person's page, and "Take it back…" beside whoever has it.

Set whom to tell first; until then the admin gives none, and says so:

```bash
bin/console quire:settings:set quire.permissions.security_contact security@example.com
```

- **Giving one** takes the password at that moment, however recently they signed in. The security contact and the others who can give them out get an email. If the email can't be queued or the audit log can't be written, nothing is given.
- **To one other person:** the name and username of whoever the typed username or email belongs to show first, and only that person gets it. So a typo doesn't give it to someone else.
- **Taking one back** takes the password too, but works without a contact or emails.
- A role with protected permissions is given to a person, and taken from them, the same way. It's neither copied nor deleted, and nobody is added or invited with it.
- Someone without a password, e.g. who signs in with single sign-on, uses the command line.

## Why someone may or may not

```bash
bin/console quire:permissions:explain grace content.post.publish
```

It says whether the user has the ability and why: which of their roles have it, by default or because the site granted it, whether they have it as an admin, what the [rules](#rules) of extensions decide, and whether they're suspended. It decides as `is_granted()` does, without a particular item; for `edit_own`, and when rules decide case by case, the answer can differ per item. "Check access" in the admin does the same, and lists the roles that have an ability. In code, use `Quire\Permission\AccessExplainer`. Its answer has `reasons`, English sentences with IDs, and `causes`, the same as facts (`AccessCause`: a kind, the roles, the rule and its owner), to say in the reader's language and with names. Later versions may add kinds, so say something general for one you don't know.

## Checking abilities

Use Symfony's security as usual. Quire's abilities work with `is_granted()` wherever it does:

```twig
{% if is_granted('content.post.edit_any', content) %}
    <a href="…">Edit</a>
{% endif %}
```

```php
#[IsGranted('acme-reviews.moderate')]
public function moderate(): Response

if ($this->security->isGranted('content.product.publish', $product)) {
```

Pass the item as the subject when there is one, so `edit_own` and the rules of extensions can look at it.

For **another user** than the signed-in one, e.g. to list who may publish, use `Quire\Permission\Access`; it decides exactly as `is_granted()` does for them (Symfony's `isGrantedForUser()`), with the host application's roles mapped:

```php
$access->for($kim)->allows('content.post.publish');
$access->for($kim)->allows('content.post.edit_own', $post);
```

## Seeing the site as someone else

Admins can see the site and the admin as another user does, to check what they can do: each page then shows what that user would see, and nothing can be changed, not even what they may change; forms answer "403 Forbidden". It takes the ability `quire.users.view_as` (admins by default), and only works for users who may do nothing the viewer may not, what rules give them included, so it never shows more than the viewer could see anyway. That's checked on every request, not only at the start: if the user is given more meanwhile, or the viewer loses the ability, it ends, and the next page says why. It's recorded in the audit log.

The admin offers it on a user's page. Forms start and stop it by posting to the routes `quire_view_as` (with `user`, the user's ID) and `quire_view_as_stop`, with a CSRF token for `quire_view_as` and, optionally, `back`, the page to go back to. In code, `Quire\Permission\ViewAs` tells whom the site is seen as (`target()`) and by whom (`viewer()`); a route with the default `_quire_view_as_allowed: true` is let through while it's on. Each request runs as the user, but the session keeps the viewer's own sign-in: stopping, or a problem, always leaves them as themselves.

## Declaring them

Extensions declare roles, abilities and rules with `Extend\Permissions`:

```php
new Extend\Permissions()
    ->role('moderator', 'Moderator')
    ->ability('acme-reviews.moderate', 'Moderate reviews', roles: ['moderator', 'editor'])
    ->ability('acme-reviews.purge', 'Delete all reviews for good', strict: true, why: 'It lets someone delete every review, with no way back.', short: 'Deleting reviews')
    ->rule(Reviews\BannedReviewersRule::class),
```

- Ability names start with the extension's ID and a dot, like settings; the site's own start with `custom.`.
- The roles given are the defaults. Admins have every ability that isn't **strict**; a strict one is [protected](#protected-permissions), e.g. for things that can't be undone: `why` says what it lets someone do, for whoever gives it out, and `short` names it in a few words for titles, tags and lists, which show the whole label without it. In the admin, people grant only abilities they hold themselves (`Quire\Permission\Delegation`), and no strict ones.
- Roles are declared before the abilities that use them. An extension can give its abilities to roles of core or of extensions it requires.

### Rules

A rule decides abilities case by case, beyond roles: "organisers may edit the news of their own tournaments", or "nobody may edit a locked item". It's a service implementing `Quire\Permission\AbilityRuleInterface`:

```php
final class BannedReviewersRule implements AbilityRuleInterface
{
    public function decide(string $ability, ?UserInterface $user, mixed $subject): ?bool
    {
        if ('acme-reviews.write' === $ability && $user instanceof User && ($user->attributes['banned'] ?? false)) {
            return false;
        }

        return null;
    }
}
```

It returns `true` to grant, `false` to refuse, or `null` to leave it to roles and other rules. A refusal wins over everything, admins included.

For content, `$subject` is the item whenever there is one: editing, publishing, reviewing, deleting, restoring and every list and bulk action ask about the item, in core's actions and in the admin alike, so a rule such as "nobody edits a locked item" holds everywhere. Questions about a type, such as "may they open its list?" or "may they create one?", have no subject. Extensions ask the same way with `Quire\Content\Action\ContentAccess` (`mayEdit($item)`, `mayPublish($item)`, `mayReview($item)`, `mayDelete($item)`, `may($type, $verb, $item)`). Rules are asked about every ability, so return `null` quickly for those they aren't about. `$user` is the user the firewall signed in: a Quire user, or the application's own when Quire uses its users (see [users](users.md#users-of-the-application-quire-is-installed-in)).

A rule that refuses an ability to everyone, whoever they are and whatever the subject, also implements `Quire\Permission\RefusesEveryoneInterface`: `refusesEveryone($ability)` says `true` for those abilities only. Such an ability is then no part of any role, so whoever gives a role doesn't need to hold it. Core's rule for [managed types](content.md#managed-types) does this: nobody writes their items, and an admin still gives Editor and Admin while one exists. Say `false` for an ability the rule refuses only to some users or for some items: it stays part of the roles that have it, and giving them takes holding it. Saying `true` for an ability that `decide()` can allow would let anyone who gives roles hand it out without holding it, so derive `decide()` from `refusesEveryone()`, as core's rule does.

Plain Symfony voters work too, e.g. one registered by a host application. With Symfony's default strategy, any voter that grants an ability grants it; Quire's own refusals are decided in one vote, so a rule's refusal stays a refusal only among Quire's rules. Use the `unanimous` strategy if any voter's refusal should win.


### Refusals that say what it takes

When code refuses because the user lacks an ability, it says which: the admin's refusal page then names it and the roles whose holders can give it, instead of a bare 403.

```php
$this->access->require('quire.settings.manage', 'Changing the site\'s settings takes the right to do so.');
// Or, with any one of several, as the exception itself:
throw new MissingAbilityException(['content.doc.edit_any', 'content.doc.edit_own'], 'You may not edit any docs.');
```

- `Access::require()` refuses the signed-in user unless they may do any of the abilities. It decides as `is_granted()` does, with a subject if you pass one.
- `MissingAbilityException` is a 403 (`AccessDeniedHttpException`) carrying `abilities()`. Outside the admin it's a 403 like any other.
- In the admin, a refusal shows the page "You don't have permission for this": your message, the ability's name, and who can give it (`Delegation::giversOf()`: roles that may manage users and hold it themselves). For a strict ability, it names the roles that may give those out, or the command line when no role may. A refusal without abilities shows its message, and a signed-in user who may not use the admin is told so, with a link to the site. A request for JSON gets `{"status": 403, "abilities": […]}` instead.
- No refusal says "try again": the theme's error page says so only for server errors (5xx).
## In code

`Quire\Permission\Permissions` tells what roles alone allow, and changes grants:

```php
$permissions->rolesWith('content.post.publish');   // ['editor']
$permissions->allows(['member'], 'content.post.view');
$permissions->grant('member', ['content.post.view_drafts']);
$permissions->abilities();                         // every ability, with label, group, default roles, strict
```
