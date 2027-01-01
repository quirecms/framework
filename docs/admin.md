# Admin

The admin interface, the extension `quire-admin` (package `quire/admin`), manages the site in the browser at `/admin`. `quire:install` enables it on new sites; on others, enable it like any extension:

```bash
bin/console quire:extension:enable quire-admin
```

## Who can use it

Users with the ability `quire.admin.access` can open the admin: editors and admins by default. Guests are asked to sign in first, and other users get "403 Forbidden". Signing in leads those users to the admin, unless a page asked them to sign in: they go back to that one. Everyone else lands on the site's home page. Give the ability to other roles like any ability:

```bash
bin/console quire:permissions:grant moderator quire.admin.access
```

What each user can do in the admin follows their other abilities: someone who may only edit posts sees only posts.

## Find or do anything

The box at the top of every page (or Ctrl+K, ⌘K on a Mac) finds what you type among what you may open: content by its text, people by name, username or email, settings by their name or the other words they declare ("noindex" or "how do I hide my site from google" finds the rules for search engines), and the admin's pages, likewise ("themes" finds Look). The Overview's "Find a setting" opens it too. Choose with the arrow keys and Enter; Esc or a click beside it closes it.

It also understands what to do, in your words, and shows the plan before anything happens:

| You type | It does |
|---|---|
| `publish spring draw` | publishes the item |
| `schedule venue guide friday 18:00` | schedules it, in the site's time zone (also `tomorrow at 9`, `in 2 hours`, `30 oct 18:00`, `2026-12-24 09:00`) |
| `unpublish results`, `trash old news`, `restore old news` | takes it off the site, moves it to the trash, brings it back |
| `suspend kim`, `let kim in again` | suspends or lets in the person |
| `invite ana@example.org, ben@example.org as editors` | invites them, with the role |
| `use the theme Default` | switches the site's look |
| `set site title to Tournament News` | changes the setting |
| `set time zone to berlin`, `set language to german`, `set revisions to keep to all` | a value by its name, in whole words: a choice by its label or a part of it, a language by its name, a number in digits ("all" where 0 keeps everything) |

German works too, e.g. `veröffentliche spring draw` or `plane venue guide freitag 18:00`.

Setting a value is checked as the setting's page checks it, before anything happens, and nothing is guessed: words that fit several settings or several values ask "Which one?" with each to choose ("set keep to 10"); a "don't" must agree with the value's ("don't need approval" never picks "need approval"); "none" empties a setting only where it may be empty. `set time zone to` lists its values, each done with Enter, and `set` alone lists the settings. Longer text, lists and sensitive settings are changed on their page, and keeping less of something (versions, activity) asks first, as on the page. After a change, "Undo" beside what was done, or Ctrl+Z (⌘Z) outside a field, takes it back, as long as nobody changed the setting since; undoing the undo puts it back again. "Do it" runs the action the plan names, with your abilities, into the [audit log](audit.md), as the [actions](extensions.md#extendactions) any extension can call do; what you may not do, or what doesn't fit (a time that's past, a person suspended already), says why instead. With "Developer details" on, the plan shows the command that does the same from a terminal. Without JavaScript, the box opens the same as a page.

## Home

Home greets you with how many things need you, what happened since yesterday, and, for those who manage settings, what's wrong with the site: background tasks that don't run, or backups that are missing or failed, each with a link to [Server setup](#managing-the-site), which says more. When nothing is wrong, it says that the site is online. Then:

- **Needs you:** what waits for you, most pressing first, each with the one thing to do: others' changes to review, your changes a reviewer asked you to change, your scheduled changes that couldn't go live, and items scheduled within a week that the checks found something in (first those with errors, which stop them going live). Extensions add theirs. The count is beside Home in the menu on every page.
- **This week,** Monday to Sunday, a column for each day: what went live, what's scheduled to go live, and changes scheduled. Each opens its item. A day names the first three; the others are in the calendar. On phones, it lists the days with something.
- **Latest:** what people did last, from the [audit log](audit.md), for those who may read it. The same thing done by the same person within ten minutes is one line, e.g. "Added 9 files to the media library".
- Cards that extensions add.

A new site, with nothing live yet, starts with its **first steps** instead: naming it, writing the first post, inviting someone, and choosing a look, each a link to the real page. Afterwards, Home names the next step that's left.

## Content

Every content type has a list, under "Content" in the menu, for those who may edit its items: those with `content.<type>.edit_any` see all of them, those with only `edit_own` their own.

One panel holds it: the search and the filters in its top row, then the items.

- **Views**, in the first menu: *Needs me* (changes waiting for your review, your own changes sent back or that couldn't be published at their time, and your items that can't be published as they are), *My drafts*, *Everything*, and the trash, each with how many items it has.
- **Filters with counts:** where items are in their lifecycle (draft, in review, scheduled, published, archived, and statuses extensions add), what the [content checks](content.md#checks-before-publishing) found, the language when there are several, and the type's filterable fields with few values (choices, yes or no, lists, links to other items). Choose several values of a filter for any of them. Each filter counts what you'd find with the others, so you see what else there is. Each filter is a menu that shows what's chosen in it; with several chosen, they're also listed under the row, where × takes one off and *Clear the filters* all of them.
- **Search** as you type: titles count most, then excerpts and bodies, in each item's language. With "Developer details" on, the row under it shows the filters as words you can type, e.g. `tag:draw status:draft check:any lang:de`.
- **Each row** says where the item is (with the date when it's scheduled), what the checks found ("Broken link", "2 to check"), changes waiting, and the **next step**: review the changes, see what to change, fix what the checks found, an extension's step, or publish. Other actions are in the row's ⋯ menu. After publishing, unpublishing, moving to the trash or restoring, *Undo* takes it back, for one item or several, as long as nothing changed since; *View it* opens what was published. On narrow screens a row is two lines: the title, then where it is and the next step.
- **Sorting** by title, by the dates (grouped by month, with how many items each month has), and by fields declared `sortable`; choosing a column's heading again reverses it. The latest change comes first otherwise.
- **Acting on several items:** select them (with ⇧ for a range), and the selection bar says what each action would apply to. *Select all … that match* takes the action on everything the filters find; more than 100 items are done in the background, as you, and the [audit log](audit.md) shows each one.
- **More as you scroll:** 50 items at a time.

*In motion* shows the same content as a board: drafts, changes in review, what's scheduled, and what went live this week, the latest of each with how many there are. The *Calendar* shows a month of what was published and what's scheduled, and changes scheduled to be published, in the site's time zone; on phones, the days with something.

The list's address keeps its view, filters, search, sort and page (e.g. `/admin/content/post?view=mine&f[status][]=draft&q=markdown`), so it can be bookmarked and shared. Everything works without JavaScript, with pages and a menu of actions; with it, the selection bar, scrolling for more, and keys: <kbd>j</kbd>/<kbd>k</kbd> move, <kbd>x</kbd> selects, <kbd>e</kbd> edits.

## Editing

Choosing an item in a list opens it in the editor; "New" in a list starts one. The editor is a manuscript: the title and the text, as they read, with the item's details beside them. The details come from the content type: the summary (excerpt), the item's address and author, its parent for pages, and the type's fields, grouped and ordered as the type declares them (`group`, `order`), with their labels and help. The item's address is under the title, with "Change address", which goes to its slug. A new item's address follows its title until you write one, and says so ("· from the title"); before there's a title, it ends in "…".

- **The bar at the top** says where the item is (a draft, scheduled, published, published with your changes waiting) and when it was saved; for a published item, that your edits are saved as a draft as you write. For two minutes after a publish it says "Published just now · visitors see this version". "What this means" under it explains the state in a sentence, e.g. that visitors see the published version until you choose "Publish changes"; on a phone the bar shows a short form instead ("Changes not published", "All changes live"), which wraps and is never cut. It has what to do next: preview, save and publish. A published item's changes are saved as you write, so "Save changes" is in "More…", and so is "Ask for review", unless a review is what you need before publishing. Publishing opens what the checks found first (nothing, when they found nothing), and the choice of publishing now or at a time. When your changes are what visitors see already (typed, then taken back), there's nothing to publish: "Publish changes" says "Nothing new to publish", and publishing then saves, publishes and logs nothing.
- **More…** in the bar, also on a phone while writing, holds **Focus** (it hides everything but the manuscript; not on a phone, where writing is a screen of its own) and what's asked for less often: **Unpublish** (for an item on the site, with the ability to publish: it goes back to a draft, and your changes stay yours) and **Duplicate** (a new draft of what you see in the editor: your changes included while the item is on the site, the draft itself once it's taken off; "… (copy)", written by you, with its own address; it takes the abilities to create items of the type and to see this one, and isn't offered for an item in the trash). Each says what it did with an **Undo**, when you may take it back, which takes back only your own action, while nothing came after it: an unpublished item goes back on the site with the publication date it had, and a copy goes to the trash, from where it can be restored.
- **The text is Markdown, written as it reads:** emphasis, code and links show as they will (their marks appear only where the cursor is in them), headings and quotes keep their marks, and images show as a box with their description. Type `/` at the start of a line for a heading, an image, a link, a list, a quote or a separator; the toolbar, above the text while you write, and shortcuts (Ctrl+B, Ctrl+I, Ctrl+K) do the same. Bold, italic and code show as pressed where the cursor is in them; pressing them again takes the formatting off. "Preview" opens what you see, saved or not, in a new tab: the title, and the text as the site formats it, shortcodes included, marked "Preview of your draft · not published". It saves nothing, is never cached, and only those who may edit the item (or, for a new one, create one) see it.
- **Notes in the margin,** beside their lines: what the checks found, and comments on your changes, which you can reply to and resolve.
- **Where it will appear,** beside the text, folded behind the item's address and updated as you write: the item in lists (the site theme's card, see [themes](themes.md)), in search results, and when shared.
- **Its versions,** along a line above the text, the live one marked: each opens in History, to compare and restore. Restoring takes what saving takes: the right to edit the item, and for a published or scheduled one, the right to publish (a published item gets the old version as your changes, to publish).
- **On a phone, writing is a screen of its own,** without the top bar and the menu: the title and the text, with the formatting (heading, bold, italic, link, image, list, quote, code) on top of the keyboard. "Next" leads to the rest: what the checks found, where it will appear, the details, saving and publishing; "Back to the text" returns.
- **Items of a kind show the kind's fields.** When a type's groups apply to some kinds of item (see [extensions](extensions.md#extendcontenttype), "Groups for a kind of item"), the details start with the kind, as "Paper details", then that kind's groups. The kind's empty optional fields wait behind "Add details", one button each; adding one shows it and moves to it, and a field with a value is always in view. Changing the kind shows the new kind's fields and says so. The fields of other kinds are kept with their values, in "Fields of other kinds with values", and are never required of this kind; without JavaScript, all of them are in that fold.
- **Other groups fold** behind their name and how much of them is filled; one with a mistake opens.
- **Each field has the control its type asks for:** a number, a checkbox, a choice, a date, tags, JSON, or items to link to. Extensions that add field types add their controls too.
- **Long lists are typed into:** links to other items, and choices longer than about 12 (a time zone, a language). Type part of a title, then pick with the arrows and Enter, or click. What's chosen shows as a chip with a button to remove it; Backspace in the empty field removes the last one, and says which. Escape closes the list, and Tab leaves the field. A list of links with a `limit` takes no more once it's full. Only items you may see are found. Without JavaScript, the field is a plain list to choose from.
- **Dates and times are in the site's time zone,** the setting `site.timezone` (UTC unless set), e.g. `bin/console quire:settings:set site.timezone Europe/Berlin`.
- **Checks** of the content, e.g. images without a description or links to pages visitors can't see, show as notes in the margin as you write, and on the publish button with how many there are. Errors block publishing; warnings don't (see [checks](content.md#checks-before-publishing)).
- **Save, or save and publish, schedule, or take another step of the workflow.** What you may do is offered, nothing else. Mistakes are listed above the form and shown at their fields; nothing is saved until they're fixed.
- **No changes are lost:** when someone else saved the item after you opened it, saving shows you the form again with what you entered, unsaved, and tells you. Saving once more replaces their changes, knowingly.

Everything works without JavaScript: the text is then a plain text box, and the notes a list under it.

## Changing published content

Visitors never see half-written changes. Editing a published item writes **your changes**, saved as you type, and the site keeps showing the published version until they're published:

- **Publish changes** when they're ready, or **schedule** them for a date and time; at that time the background worker publishes them. Both take the ability to publish (`content.<type>.publish`).
- **The text shows your changes** against the published version: what you added, and what you took out, struck through, with a bar beside the lines that changed.
- **Ask for a review:** reviewers (`content.<type>.review`, editors by default) find the changes under "Needs you" on Home and review them:
  - **What's live and the changes, side by side,** each changed word marked in its sentence, with unchanged lines folded away, and what else changed (the title, the summary, fields) below. On a phone, each change is a card: what's replaced, struck through, above what replaces it.
  - **The conversation:** the author's message, the reviews, and comments, those on text with what they quote; reply, resolve, or write a comment of your own.
  - **The checks,** what passed and what was found, marked when it isn't the changes' doing (the live version has it too).
  - **Approve or ask for changes,** with what you wrote as the review's message; on a phone, the review is a screen of its own, both at the bottom of it. **Comments** can point at text: select it in the manuscript and comment; the comment then sits beside it in the margin, moves with it as the text is edited, and shows the text it quoted once it's gone. Replies and "Resolve" settle them. When the site asks for approval (the setting `quire.content.changes_need_approval`), changes are published only once someone other than their author approved them.
- **Several people can change an item at once,** each with their own changes. When changes are published, they're merged with what was published since, line by line: they only **conflict** where both changed the same lines or fields. The editor then lists those parts, and "Keep my version" uses yours there and keeps the others' changes everywhere else. An editor left open while someone else published says so as it saves, and what they published is kept. A second tab of your own that didn't see your latest changes doesn't replace them without asking, and restoring an old version from History replaces your changes only once you confirm it.
- **Discard** your changes to start again from the published version.
- When scheduled changes can't be published at their time, e.g. because of a conflict or a missing approval, they stay unpublished, and their author sees why in the editor and on Home.

An item's **address and place** (slug, author, parent) aren't part of the changes: saving them changes the published item right away, which takes the ability to publish.

**History** lists an item's saved versions, newest first, with what each changed. Restoring one brings it back: right away for a draft, and as your changes, to look at and publish, for a published item.

## Managing the site

Under "Site" in the menu, for admins: each page takes its own ability, `quire.settings.manage`, `quire.themes.manage`, `quire.navigation.manage`, `quire.extensions.manage` and `quire.schema.manage`, which no other role has by default (see [who may give what](#users-and-roles) below). Grant one to a role to share that part, e.g. `bin/console quire:permissions:grant manager quire.settings.manage`.

- **Overview** starts with **Your site right now**: what needs attention first, then what's as it should be, each with at most one thing to do about it. It's worked out when the page is opened, from what the site does rather than what a setting says: whether the homepage shows what it's set to, whether emails are sent and who they come from, what robots.txt tells search engines, forms whose messages reach nobody, a newsletter nobody can manage, and whether visitors see a cookie banner. Each person sees what their permissions cover. When part of it can't be worked out, it says so, and the reason is in the log.
- **A feature's own page** (Search engines and sharing, Analytics, Privacy and cookies, Media) starts with **Right now**: what it does for visitors at this moment, anything wrong first. Then a preview if there is one, e.g. the homepage as a search result, and its settings.
- **General**, further down the Overview, has the site's settings in small groups, each a paragraph with a sentence for each setting ("This site is called Tournament News. It's written in English…"), using the phrase it's declared with (see [`Extend\Settings`](extensions.md#extendsettings)), or its label. What's set once is folded: security contacts, the theme's settings, what content and accounts do. A page of the site reads as its title. Choose a value to change it in a small form with the control its type asks for, and its help. What differs from the default stands out, and "Changed from the defaults", at the end, lists it all, with "Back to the defaults" and a way to move settings between sites. Each group is also a form of its own ("all as forms"). Settings that an environment variable sets show a lock and can't be changed here. Sensitive settings, e.g. API keys, are never shown: entering a value replaces them. The levels of the [content checks](content.md#checks-before-publishing) are chosen per check.
- **The homepage's page is chosen by its title,** from the published pages, typed into like a long list; the admin saves the page's ID. When the homepage is a page, one sentence says both: "Its homepage shows the page “Venues”." A page set by its path on the command line (`quire:settings:set site.homepage_page home`) shows by its title too, and stays as it was set until another is chosen.
- **Keeping less deletes for good,** e.g. fewer versions of each item, or who did what for fewer days. Before such a setting goes down, on its page, from the box at the top, back to its default or by undoing a change, the admin says what will be deleted and when, and asks. An import says it beside the change. Going up again brings nothing back. The command line doesn't ask.
- **Moving settings between sites:** "Download" gives what the site changed as a YAML file (sensitive settings left out), and "Bring in a file…" takes one, from another site or your code, YAML or JSON, and shows every difference before "Change them" changes anything, as `quire:settings:export` and `quire:settings:import` do (see [settings](settings.md)).
- **Look** shows the installed themes with their screenshots, the one in use first. "Preview" shows you the site in a theme, only you, until you stop (see [previewing a theme](themes.md#previewing-a-theme)); themes that can't be previewed say why. "Use this theme" makes another the site's theme, as `quire:theme:use` does (see [themes](themes.md)): it's checked, and the site is rebuilt, which takes a few seconds.
- **Look** also says which of the site's menus a theme doesn't draw: they're kept, and show again with a theme that draws a menu of the same name.
- **Navigation menu** edits the menus the theme draws (see [menus](themes.md#menus)), one at a time, with the theme's menus beside it. An entry goes to a page or another item, which it follows when it's renamed or moved, to a content type's list, or to a link: `https://`, `http://`, `mailto:`, `tel:`, or a path of the site such as `/visit`. Its name follows the page's title unless you write one; the name field shows that title while it's empty. Each row has Edit, Move (up, down, under the row above, out a level) and Remove, all without a script, and the theme decides how deep entries go. With a script, Alt and an arrow key on a row make the same moves (a move it can't make is said, with why), its Move menu closes on Esc, a row's grip drags it among the rows beside it, as one change, and Ctrl+Z is "Undo my last change". Changes are a shared draft: the site keeps the published menu until "Publish the menu", and "Preview on the site" shows you the draft, only you, until you stop. "draft: 3 changes" counts what you'd publish, so moving an entry up and back counts nothing. "Undo my last change" takes back your own latest change while nobody changed the draft after you; a change made on a page opened before someone else's saves nothing and says so. An entry whose page visitors can't see (not published, in the trash, deleted, or without a page of its own) is flagged, and the entries under it show in its place until it's back. Publishing an empty menu asks first. Publishing is recorded in the audit log and offers an undo, which publishes what was there before. Until a menu is first published, the editor starts from the top-level pages the site shows.
- **Extensions** lists each installed one (install them with Composer): what it does, where to find it in the admin, and "Switch off…" or "Switch on…", which do what `quire:extension:disable` and `enable` do (see [extensions](extensions.md#managing-extensions)). Before anything changes, a page says what stops working and what's kept, or which extensions are switched on with it because it requires them. What another extension or the site needs can't be switched off: the list says what needs it. "Delete its data as well…" on that page also deletes the extension's tables and settings, for good: type its name to confirm. The admin itself is disabled with `bin/console quire:extension:disable quire-admin`.
- **Content types** makes and changes content types without code, built into the site like an extension's, and adds fields to types of the site's code or an extension. Each field has a name, a label, a type (text, numbers, yes or no, a choice, a list, dates), help, whether it's required, and its type's options; the order sets where it shows. Renaming a field keeps its values: they move to the new name in the background, and other changes wait until they have (see [renamed fields](extensions.md#fields)). Changing a field's type doesn't convert values already saved. "Retired" hides a field and keeps its values; "Remove its values" then deletes them for good, in items, kept revisions and pending changes alike, once you type the field's name. The page asks you to confirm it's you, and saving rebuilds the site, which takes a few seconds. Types the site leaves out of its build, e.g. one adding fields to a type of an extension that's now disabled, are named in a banner on every page, for those who may change them.

When the theme and extensions are pinned in configuration, as for immutable production images, the pages say so and change nothing: change the configuration and redeploy instead. Content types made in the admin aren't built on a pinned site: move them into the site's code.

## Audit log and commands

**Activity**, in the menu, shows who did what and when, in the admin, on the command line and in background jobs, for users with the ability `quire.audit.view` (admins). See [audit log](audit.md).

- **Search** for a title, a person, or what was done in the admin's words, e.g. "published" or "settings".
- **People, Automatic or Everything:** what people did and what was done on the command line comes first; what background jobs did on their own is under "Automatic". A page that links to one thing's or one person's activity shows everything about it.
- **More filters** narrow it to a person, an area (content, people, sign-ins, roles, settings, the look, extensions), the web, the command line or background jobs, and dates.
- **Similar things fold together:** what was done at once, e.g. publishing several items from a list, and sign-ins one after another. All a job or a command did in one go is one line, e.g. "Automatic: Published 29 posts", which opens to its parts.
- **Undo** where it can be taken back, while nothing changed it since (see [undoing](audit.md#undoing)); for what was done at once, all of it.
- **With "Developer details" on**, each entry shows its command, and **Export** downloads what's shown, one JSON object per line, as `quire:audit:list --format jsonl` does.

Everything the admin does, it does through the same services as the console commands. So after an action, those who may see the audit log get the command that does the same, e.g. `bin/console quire:user:suspend ada`, with a button to copy it: what you clicked once can go in a script.

## Users and roles

Under "People" in the menu, for admins: the list of people takes the ability `quire.users.manage`, "Roles" and "Check access" take `quire.permissions.manage`. No other role has them by default.

Sharing these is safe, because **nobody hands out, or acts beyond, what they hold**:
- **Roles:** someone who changes roles grants and revokes only abilities they have. The others show greyed out, with why, and so do [protected permissions](permissions.md#protected-permissions), which are given [with the password](permissions.md#in-the-admin) by those who may.
- **Users:** someone who manages users gives only roles whose abilities they have, and manages only people who can't do more than they can. An admin still manages admins.
- **Settings:** settings another page owns, such as the theme and the permissions, take that page's ability too. A settings import that touches one the person may not change is refused as a whole.
- **Passwords:** nobody sets another person's password, so nobody else knows it. "Email a link to choose a new one" sends one that works for a day, and their password keeps working until they use it. When someone changes another person's email, the old address is told.

**Confirm it's you:** before changing someone else's account or a role, switching the theme, enabling an extension or importing settings, the admin asks for your password once every 10 minutes, so an unattended or stolen session isn't enough. Signing in counts; coming back through "remember me" doesn't. Without a password (single sign-on), you sign in again.

- **People** lists everyone, with a search by name, username or email and two filters, role and status. Each person shows their role, how many [protected permissions](permissions.md#protected-permissions) they have, their status (active, "new" in their first week, invited when, the invitation expired, or suspended), when they were last seen, and the one thing to do, if any: sending the invitation again, or letting them in again.
- **Invite people** opens a dialog for one email or many, and the role they get, with what that role may do in a sentence. Each one is added and invited by email to choose their password; those invited before are invited again, and those with a password already are left alone (see [users](users.md#managing-users)). When an address is wrong, it says which, and nobody is invited until it's right. "Add someone without an email", in the dialog, adds one person with every detail, and can leave them without a password when they sign in another way, e.g. with single sign-on.
- **A person's page** changes their name, email, username and roles, each role with what it lets them do. Below are their protected permissions, and at the side the facts of their account: suspending and deleting them, sending the invitation again, a link to choose a new password. Deleting a user asks who gets their content. You can't suspend or delete yourself, and the site's last active admin keeps the role.
- **See the admin as them** (with `quire.users.view_as`, admins by default) shows the admin, or the site for those who can't open the admin, as they see it, without being able to change anything; a bar on every page says so and stops it (see [permissions](permissions.md#seeing-the-site-as-someone-else)).
- **Roles** lists the roles with their users and how far each differs from its defaults. The protected permissions are listed below them, with who has each. A role's page shows what it may do with content as a grid of content types and actions, then the other abilities by the extension that declares them, with a filter. A mark shows each choice that differs from the default, and "Back to the defaults" undoes them. Saving shows first what the role gains and loses, how many users that affects, and what deserves a second look: abilities given to everyone, including visitors; abilities that run the site; abilities used in the admin by a role that can't open it, and, for each content type the role may now view, how many published items become visible to it. Saving a change asks you to confirm it's you. Admins have every ability except strict ones, so their page offers only those.
- **Your own roles** can be added, starting from another role's abilities, renamed and deleted (see [permissions](permissions.md#roles)).
- **Check access** tells whether a user may do something, and why (see [permissions](permissions.md#why-someone-may-or-may-not)), and which roles may.

## Its address

The admin is at `/admin` by default. When Quire runs in an application that uses `/admin` itself, move it in `config/packages/quire.yaml`:

```yaml
quire:
    routing:
        admin_prefix: /cms-admin
```

Pages that extensions add to the admin move with it.

## What it's built with

Every page is plain HTML rendered on the server, and works without JavaScript. [Turbo](https://turbo.hotwired.dev) makes moving between pages fast, and [Stimulus](https://stimulus.hotwired.dev) adds behaviour where a page needs it. The site downloads both when the admin is installed, like the packages of its own importmap, so it needs no Node.js. Light and dark follow the system's setting, and the pages are checked against WCAG 2.2 AA in CI.

**Finding your way:** the rail on the left (at the bottom on phones) has Home, Content, People, Activity and Site, Media when [quire/media](media.md) is enabled, and "More" for pages extensions add; a section's pages are tabs above them, e.g. Posts and Pages under Content. Site has one list instead, the same beside each of its pages: the site's own (Overview, General, Look), **Features**, with the pages extensions add, and **For whoever runs the site** (Content types, Extensions, Server setup). It has what you may open. Those who manage permissions also see what takes a [protected permission](permissions.md), marked "locked": its page says who can give it. **＋ New** starts an item of any type you may create.

**Developer details**, a switch in the account menu, shows what's behind the admin: the console command that does what you just did, IDs, setting keys, environment variables and package names. It's off until each person switches it. One command shows without it: how to back up, under Server setup, while no backup has worked.

**Your preferences**, in the account menu, are each person's own and follow them to every device: light or dark (or like the system), contrast, text size, density, movement, the language they read the admin in (the site's by default; the admin speaks English, German and Macedonian), "Developer details", and whether single keys do something. Each change shows at once; the language after "Use this language". They're [people's preferences](extensions.md#extendpreferences), e.g. `bin/console quire:user:preferences ada quire.language de`.

**The keyboard** works across the admin, as in mail and code hosts: `g` then `h`, `c` or `p` goes home, to content or to people; `n` starts a new post; `j` and `k` move through a list and `x` selects the item; Ctrl+S (⌘S on a Mac) saves and Ctrl+Shift+P publishes in the editor; `?` shows them all. While you type in a field, only saving and publishing work. Single keys can be switched off in your preferences, e.g. when speech input presses them.

The admin's look is **Quire UI**, its own design system: [Open Props](https://open-props.style) scales and Quire's tokens, with light, dark and the system's high-contrast setting, the Inter and Bricolage Grotesque fonts it ships, and no build step. It looks the same whatever the site's theme. To adjust it, add a stylesheet to the group `admin` (see [extensions](extensions.md#extendassets)) and override its tokens, e.g. `:root { --q-accent: #8250df; }`; Quire UI's styles are in cascade layers, so yours win. Its components, with their markup, are at `/admin/ui` (linked from the account menu with "Developer details" on).

The admin is translated with the site's language (`site.locale`), in the domain `quire-admin`. A site overrides its texts in its own `translations/` directory.

## Adding to it

Extensions add pages, menu entries, what needs the user and cards on Home, and columns, filters and actions of content lists: see [admin pages](extensions.md#admin-pages).

Most extensions need none of that. The admin builds its screens from what extensions declare: a content type gets a menu entry, a list that sorts and filters by its fields, and a form with a control for each field; a field type picks the control that edits it (or adds one); settings get their page; abilities appear in the roles' pages; and the extension's actions, recorded in the [audit log](audit.md), are listed with everyone else's.
