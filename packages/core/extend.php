<?php

declare(strict_types=1);

use Quire\Audit\AuditLog;
use Quire\Audit\Job\PruneAuditLog;
use Quire\Content\Action as ContentAction;
use Quire\Content\Check\ContentChecker;
use Quire\Content\Check\Internal\AltTextCheck;
use Quire\Content\Check\Internal\ExcerptCheck;
use Quire\Content\Check\Internal\ExternalImagesCheck;
use Quire\Content\Check\Internal\LinksCheck;
use Quire\Content\Check\Internal\TitleLengthCheck;
use Quire\Content\Check\Job\RecheckContent;
use Quire\Content\ContentWriter;
use Quire\Content\Internal\AtomFeed;
use Quire\Content\Internal\FeedLink;
use Quire\Content\Job\PublishDueContent;
use Quire\Content\Query\Relation;
use Quire\Content\Status;
use Quire\Content\Type\Capability;
use Quire\Extend;
use Quire\Extension\Action as ExtensionAction;
use Quire\Formatter\Format;
use Quire\Jobs\PruneFailedJobs;
use Quire\Mail\MailSettings;
use Quire\Permission\Action as PermissionAction;
use Quire\Permission\Internal\ManagedContentRule;
use Quire\Permission\Permissions;
use Quire\Permission\StrictGrants;
use Quire\Permission\ViewAs;
use Quire\PersonalData\Internal\PersonalDataDelivery;
use Quire\PersonalData\Internal\PersonalDataRequests;
use Quire\PersonalData\Job\PrunePersonalDataRequests;
use Quire\Routing\AdminAccessListener;
use Quire\Schema\Internal\ContentTypeKind;
use Quire\Schema\Job\ApplySchemaSteps;
use Quire\SecurityTxt\SecurityTxt;
use Quire\Settings\Action\SetSetting;
use Quire\Storage\Job\CollectGarbage;
use Quire\Storage\Job\CollectGarbageHandler;
use Quire\Theme\Action\PublishMenu;
use Quire\Theme\Action\UseTheme;
use Quire\Theme\Internal\AdminAssetsSlot;
use Quire\Theme\Internal\AssetsSlot;
use Quire\Theme\Seo\SeoHeadContributor;
use Quire\Theme\Seo\SeoRenderer;
use Quire\Theme\Themes;
use Quire\User\AccountSettings;
use Quire\User\Action as UserAction;
use Quire\User\Preference\UserPreferences;
use Quire\User\Role;
use Quire\User\Security\SignInListener;

/*
 * Quire core uses the same extenders as extensions. This file runs first, before any extension.
 */
return [
    new Extend\Migrations('Quire\\Migrations', __DIR__.'/migrations'),

    // Exports of a person's data, until they're downloaded (see docs/personal-data.md).
    new Extend\Storage()
        ->disk(PersonalDataDelivery::DISK, public: false, label: 'Exports of personal data'),

    // The stylesheets and scripts of Extend\Assets, before other fragments of the "head" slot.
    new Extend\Views()
        ->slot('head', AssetsSlot::class, priority: 1000)
        ->slot('admin.head', AdminAssetsSlot::class, priority: 1000),

    // The page's SEO tags, in quire_head(); a contributor with the default priority comes after them.
    new Extend\Head()
        ->contributor(SeoHeadContributor::class, priority: SeoHeadContributor::PRIORITY)
        // A listing's page points to its Atom feed.
        ->contributor(FeedLink::class),

    // Checks before publishing (see docs/content.md): warnings until a site makes them errors.
    new Extend\ContentChecks()
        ->check('core.alt-text', AltTextCheck::class, 'Images have a description')
        ->check('core.external-images', ExternalImagesCheck::class, 'Images are on the site, not loaded from others')
        ->check('core.links', LinksCheck::class, 'Links to the site lead to pages visitors can see')
        ->check('core.excerpt', ExcerptCheck::class, 'Items have an excerpt')
        ->check('core.title-length', TitleLengthCheck::class, 'Titles fit in search results'),

    new Extend\Preferences()
        ->define(UserPreferences::LANGUAGE, 'string', null, nullable: true),

    new Extend\Settings()
        ->define('site.title', 'string', 'Quire', label: 'Site title', help: 'Shown in the browser tab and in the site header.', group: 'site', exposed: true, phrase: 'This site is called {value}.', synonyms: ['site name', 'name of the site'])
        ->define('site.description', 'string', '', label: 'Site description', help: 'A short description of the site, used by search engines and when the site is shared.', group: 'site', widget: 'textarea', exposed: true, phrase: 'It\'s described as {value}.', synonyms: ['tagline'])
        ->define(SeoRenderer::SHARE_IMAGE_SETTING, 'string', null, label: 'Share image', help: 'The image shown when a page without one of its own is shared, e.g. on social networks: a URL, or a path on the site such as "/images/share.png". 1200 × 630 pixels works everywhere.', group: 'site', nullable: true, phrase: 'When a page without an image of its own is shared, it shows {value}.')
        ->define('site.locale', 'string', 'en', label: 'Language', help: 'The language of the site and of new content, as a language tag such as "en", "de" or "pt-BR".', group: 'site', exposed: true, phrase: 'It\'s written in {value}.', synonyms: ['site language', 'locale'])
        ->define('site.timezone', 'enum', 'UTC', label: 'Time zone', help: 'Where the site is, e.g. "Europe/Berlin": editors enter and see dates and times in it.', group: 'site', choices: DateTimeZone::listIdentifiers(), exposed: true, phrase: 'It\'s in the {value} time zone.', synonyms: ['timezone'])
        ->define(ContentWriter::APPROVAL_SETTING, 'bool', false, label: 'Approve changes', help: 'Whether changes to published content must be approved by a reviewer before they go live. Applies to changes saved as pending revisions, e.g. in the admin.', group: 'content', phrase: 'Changes to live content {value} before they go live.', valueLabels: ['on' => 'need a reviewer\'s approval', 'off' => 'don\'t need anyone\'s approval'])
        ->define(ContentChecker::LEVELS_SETTING, 'json', [], label: 'Content checks', help: 'The level of each check of content before it\'s published, where it isn\'t the default: "error" (blocks publishing), "warning" or "off", e.g. {"core.alt-text": "error"}.', group: 'content', phrase: 'Checks of content before it\'s published: {value}.')
        ->define('quire.content.revisions_keep', 'int', 50, label: 'Revisions to keep', help: 'How many versions each item keeps. 0 keeps them all.', group: 'content', phrase: '{value, plural, one {Each item keeps [only its latest version].} other {Each item keeps [its last # versions].}}', min: 0, lowering: 'Older versions are deleted the next time each item is saved. They can\'t be brought back.', unlimited: 'Each item keeps [all its versions].', synonyms: ['versions', 'history'])
        ->define(CollectGarbageHandler::GRACE_SETTING, 'int', 1, label: 'Keep unused files', help: 'The daily clean-up starts counting when it first finds a file unused, so a file can stay a day or two longer. This includes files people have removed; only a takedown deletes at once. Make it at least as long as you keep backups that don\'t contain the files. At least 1.', group: 'storage', phrase: '{value, plural, one {Stored files nothing uses any more are kept [for at least # day].} other {Stored files nothing uses any more are kept [for at least # days].}}', min: 1, lowering: '{value, plural, one {Files the daily clean-up has counted as unused for more than # day are deleted the next time it runs. They can\'t be brought back.} other {Files the daily clean-up has counted as unused for more than # days are deleted the next time it runs. They can\'t be brought back.}}')
        ->define(AtomFeed::FULL_TEXT_SETTING, 'bool', false, label: 'Full text in feeds', help: 'Whether the Atom feeds of lists (e.g. /blog/feed.atom) carry each item\'s whole text, without its shortcodes, rather than its summary alone. Feed readers then show it without visiting the site.', group: 'content', phrase: 'Feeds {value}.', valueLabels: ['on' => 'carry each item\'s whole text', 'off' => 'carry each item\'s summary'])
        ->define('quire.content.per_page', 'int', 10, label: 'Items per page', help: 'How many items lists such as the blog show per page (1 to 100).', group: 'content', exposed: true, phrase: 'Lists show {value} items at a time.', min: 1, max: 100)
        // What the homepage shows. The URL patterns of each content type are settings too: quire.permalinks.<type>.
        ->define('site.homepage', 'enum', 'edition', label: 'Homepage', help: 'What the homepage shows: the list of a content type (see "Homepage list"), an edition of its newest items with the whole list at its own address (e.g. /blog), a page (see "Homepage page"), or a page of an extension (see "Homepage route").', group: 'site', choices: ['listing', 'edition', 'page', 'route'], phrase: 'Its homepage shows {value}.', valueLabels: ['listing' => 'a list of content', 'edition' => 'an edition of the newest content', 'page' => 'a page', 'route' => 'a page of an extension'], synonyms: ['front page', 'start page'])
        ->define('site.homepage_listing', 'string', 'post', label: 'Homepage list', help: 'The content type whose list, or edition, the homepage shows, e.g. "post".', group: 'site', phrase: 'The homepage\'s list is of {value}.', onlyWhen: ['site.homepage' => ['listing', 'edition']])
        ->define('site.homepage_page', 'string', null, label: 'Homepage page', help: 'The page the homepage shows. Choose it by its title; on the console, give its ID or its path, e.g. "home".', group: 'site', widget: 'page', nullable: true, phrase: 'The homepage\'s page is {value}.', onlyWhen: ['site.homepage' => ['page']])
        ->define('site.homepage_route', 'string', null, label: 'Homepage route', help: 'The name of the extension route the homepage shows. It must not need parameters.', group: 'site', nullable: true, phrase: 'The homepage\'s extension page is {value}.', onlyWhen: ['site.homepage' => ['route']])
        ->define(Permissions::SETTING, 'json', [], label: 'Permission changes', help: 'Abilities granted to or revoked from roles, on top of the defaults.', group: 'users', ability: 'quire.permissions.manage')
        ->define(Permissions::ROLES_SETTING, 'json', [], label: 'Site roles', help: 'Roles the site added, by name, with their labels.', group: 'users', ability: 'quire.permissions.manage')
        ->define(StrictGrants::CONTACT, 'string', null, label: 'Security contact for protected permissions', help: 'The email address told whenever a protected permission is given in the admin; without one, none can be given there. Set it on the command line only.', group: 'users', nullable: true)
        ->define(AccountSettings::REGISTRATION, 'bool', false, label: 'Registration', help: 'Whether visitors can create an account on the site, as members. Only while "Confirm emails" is on too, so the form never tells who has an account.', group: 'users', phrase: 'Visitors {value}.', valueLabels: ['on' => 'can create accounts', 'off' => 'can\'t create accounts'], synonyms: ['sign up', 'accounts'])
        ->define(AccountSettings::EMAIL_VERIFICATION, 'bool', false, label: 'Confirm emails', help: 'Whether people who register confirm their email, by opening an emailed link, before they can sign in. Registration is open only while it\'s on.', group: 'users', phrase: 'People who register {value}.', valueLabels: ['on' => 'confirm their email first', 'off' => 'don\'t confirm their email'])
        ->define(AccountSettings::PASSWORD_RESET, 'bool', false, label: 'Password reset', help: 'Whether users who forgot their password can choose a new one through an emailed link.', group: 'users', phrase: 'People who forgot their password {value}.', valueLabels: ['on' => 'can choose a new one by email', 'off' => 'ask an admin'])
        ->define(MailSettings::FROM, 'string', null, label: 'Email sender', help: 'Who emails come from, e.g. "Tournament news <news@example.com>". Empty for the site title and noreply@ the site\'s domain.', group: 'users', nullable: true, phrase: 'Emails are sent as {value}.', valueLabels: ['' => 'the site\'s title and noreply@ its domain'], format: 'sender', synonyms: ['sender', 'from address'])
        ->define(AuditLog::RETENTION_SETTING, 'int', 365, label: 'Keep the audit log', help: 'How many days to keep who did what. 0 keeps it forever.', group: 'users', phrase: '{value, plural, one {Who did what is kept [for # day].} other {Who did what is kept [for # days].}}', min: 0, lowering: '{value, plural, one {Entries older than # day are deleted at the next daily clean-up and can\'t be brought back.} other {Entries older than # days are deleted at the next daily clean-up and can\'t be brought back.}} Entries about giving or taking away protected permissions are always kept.', unlimited: 'Who did what is kept [forever].', synonyms: ['activity', 'audit log'])
        ->define(PruneFailedJobs::RETENTION_SETTING, 'int', 7, label: 'Keep failed background jobs', help: 'For how many days jobs that failed after their retries, such as emails that couldn\'t be sent, are kept for a look and a retry. They can hold what was sent, links included. At least 1.', group: 'users', phrase: '{value, plural, one {Failed background jobs are kept [for # day].} other {Failed background jobs are kept [for # days].}}', min: 1, lowering: '{value, plural, one {Jobs that failed more than # day ago are deleted at the next daily clean-up.} other {Jobs that failed more than # days ago are deleted at the next daily clean-up.}} They can\'t be retried after that, and emails among them will never be sent.')
        ->define(SignInListener::PASSWORD_LOGIN_SETTING, 'bool', true, label: 'Password sign-in', help: 'Whether users can sign in with a password. Turn it off when everyone signs in another way, e.g. with single sign-on.', group: 'users', phrase: 'People {value}.', valueLabels: ['on' => 'can sign in with a password', 'off' => 'can\'t sign in with a password'])
        // The site's /.well-known/security.txt: served while there's a contact, and its check is dated.
        ->define(SecurityTxt::CONTACTS, 'list', [], label: 'Security contacts', help: 'Whom to tell about a security problem with the site, separated by commas: "mailto:" and an email address, an https:// address of a form, or "tel:" and a number. While there\'s one, the site serves /.well-known/security.txt.', group: 'site', phrase: 'Its security contacts are {value}.')
        ->define(SecurityTxt::POLICY, 'string', null, label: 'Security policy', help: 'The page that says how to report a security problem and what happens then: a page of the site, e.g. "/security", or an https:// address.', group: 'site', nullable: true, phrase: 'How to report one is at {value}.', onlyWhen: [SecurityTxt::CONTACTS => null])
        ->define(SecurityTxt::REVIEWED_AT, 'string', null, label: 'Contacts checked on', help: 'When the contacts were last checked, as YYYY-MM-DD. It\'s set when they change; security.txt says they hold for a year after it. Set it to today when you\'ve checked them.', group: 'site', nullable: true, phrase: 'They were last checked on {value}.', onlyWhen: [SecurityTxt::CONTACTS => null])
        // Read when the application is built: changing it rebuilds the application (quire:theme:use does that right away).
        ->define(Themes::SETTING, 'string', Themes::DEFAULT, label: 'Theme', help: 'The ID of the site\'s theme, e.g. "acme-dark". Empty for Quire\'s built-in templates.', group: 'appearance', nullable: true, phrase: 'The site looks like the theme {value}.', ability: 'quire.themes.manage'),

    // Visitors are guests; users have one or more of these roles. Extensions can add more.
    new Extend\Permissions()
        ->role(Role::MEMBER, 'Member')
        ->role(Role::EDITOR, 'Editor')
        ->role(Role::ADMIN, 'Admin')
        // The pages of the admin interface, whichever extension adds them (routes in the group "admin").
        ->ability(AdminAccessListener::ABILITY, 'Use the admin interface', roles: [Role::EDITOR], group: 'admin')
        // Site management: admins only (they have every ability), unless granted to other roles.
        ->ability('quire.settings.manage', 'Change the site\'s settings', roles: [], group: 'admin')
        ->ability('quire.themes.manage', 'Change the site\'s theme', roles: [], group: 'admin')
        ->ability('quire.navigation.manage', 'Change the site\'s menus', roles: [], group: 'admin')
        ->ability('quire.extensions.manage', 'Enable, disable and purge extensions', roles: [], group: 'admin')
        ->ability('quire.users.manage', 'Add, change, suspend and delete users', roles: [], group: 'admin')
        ->ability('quire.permissions.manage', 'Change roles and what they may do', roles: [], group: 'admin')
        ->ability('quire.schema.manage', 'Make and change content types in the admin, and remove a retired field\'s values', roles: [], group: 'admin')
        ->ability(AuditLog::ABILITY, 'See the audit log: who did what, and when', roles: [], group: 'admin')
        ->ability(ViewAs::ABILITY, 'See the site and the admin as another user, without changing anything', roles: [], group: 'admin')
        // Strict: whoever has it can give themselves every other one.
        ->ability(StrictGrants::ABILITY, 'Give out protected permissions', roles: [], group: 'admin', strict: true, why: 'It lets someone give any protected permission to anyone, themselves included.', short: 'Giving permissions')
        // Strict: an erase can't be undone, and an export hands out everything about a person.
        ->ability(PersonalDataRequests::ABILITY, 'Answer requests for a person\'s data: export and erase it', roles: [], group: 'admin', strict: true, why: 'It lets someone download everything the site keeps about a person, and erase it for good.', short: 'Personal data')
        // Items of managed types are written only by their extension's code
        ->rule(ManagedContentRule::class),

    // What people do with the site: admin interfaces, APIs and the audit log go through them (see docs/extensions.md#extendactions).
    new Extend\Actions()
        ->action('content.create', ContentAction\CreateContent::class)
        ->action('content.update', ContentAction\UpdateContent::class)
        ->action('content.transition', ContentAction\TransitionContent::class)
        ->action('content.duplicate', ContentAction\DuplicateContent::class)
        ->action('content.trash', ContentAction\TrashContent::class)
        ->action('content.restore', ContentAction\RestoreContent::class)
        ->action('content.purge', ContentAction\PurgeContent::class)
        ->action('content.submit_changes', ContentAction\SubmitChanges::class)
        ->action('content.review_changes', ContentAction\ReviewChanges::class)
        ->action('content.schedule_changes', ContentAction\ScheduleChanges::class)
        ->action('content.publish_changes', ContentAction\PublishChanges::class)
        ->action('content.discard_changes', ContentAction\DiscardChanges::class)
        ->action('content.comment_changes', ContentAction\CommentOnChanges::class)
        ->action('content.resolve_comment', ContentAction\ResolveComment::class)
        ->action('user.create', UserAction\CreateUser::class)
        ->action('user.invite', UserAction\InviteUsers::class)
        ->action('user.update', UserAction\UpdateUser::class)
        ->action('user.change_roles', UserAction\ChangeRoles::class)
        ->action('user.suspend', UserAction\SuspendUser::class)
        ->action('user.activate', UserAction\ActivateUser::class)
        ->action('user.set_password', UserAction\SetPassword::class)
        ->action('user.remove_password', UserAction\RemovePassword::class)
        ->action('user.delete', UserAction\DeleteUser::class)
        ->action('role.create', PermissionAction\CreateRole::class)
        ->action('role.rename', PermissionAction\RenameRole::class)
        ->action('role.delete', PermissionAction\DeleteRole::class)
        ->action('role.grant', PermissionAction\GrantAbilities::class)
        ->action('role.revoke', PermissionAction\RevokeAbilities::class)
        ->action('setting.set', SetSetting::class)
        ->action('theme.use', UseTheme::class)
        ->action('navigation.publish', PublishMenu::class)
        ->action('extension.enable', ExtensionAction\EnableExtensions::class)
        ->action('extension.disable', ExtensionAction\DisableExtensions::class)
        ->action('extension.purge', ExtensionAction\PurgeExtensions::class),

    new Extend\Formatter()
        ->format('markdown', Format\MarkdownFormat::class)
        ->format('text', Format\TextFormat::class)
        ->format('html', Format\HtmlFormat::class)
        // Content written by editors.
        ->profile('content', formats: ['markdown', 'text', 'html'], shortcodes: ['*'], headingAnchors: true, footnotes: true)
        // Text written by visitors, e.g. comments: basic markup, no images, links marked as user-generated.
        ->profile('comment', formats: ['markdown', 'text'], sanitizer: 'basic', images: false, linkRel: ['nofollow', 'ugc']),

    // Tasks of core that run on a schedule, in the background (see docs/jobs.md).
    new Extend\Jobs()
        ->schedule('quire.publish-due', 'every 1 minute', PublishDueContent::class)
        ->schedule('quire.collect-garbage', '30 3 * * *', CollectGarbage::class)
        ->schedule('quire.prune-audit-log', '45 3 * * *', PruneAuditLog::class)
        ->schedule('quire.prune-failed-jobs', '50 3 * * *', PruneFailedJobs::class)
        ->schedule('quire.prune-personal-data', '55 3 * * *', PrunePersonalDataRequests::class)
        ->schedule('quire.recheck-content', '15 4 * * *', RecheckContent::class)
        ->schedule('quire.apply-schema-steps', '35 * * * *', ApplySchemaSteps::class),

    new Extend\ContentWorkflow()
        ->status(Status::DRAFT)
        ->status(Status::SCHEDULED)
        ->status(Status::PUBLISHED)
        ->status(Status::ARCHIVED)
        ->transition(Status::PUBLISH, from: [Status::DRAFT, Status::SCHEDULED, Status::ARCHIVED], to: Status::PUBLISHED)
        ->transition(Status::SCHEDULE, from: [Status::DRAFT, Status::SCHEDULED], to: Status::SCHEDULED)
        ->transition(Status::UNPUBLISH, from: [Status::PUBLISHED, Status::SCHEDULED, Status::ARCHIVED], to: Status::DRAFT)
        ->transition(Status::ARCHIVE, from: [Status::PUBLISHED], to: Status::ARCHIVED),

    // Content types made in the admin
    new Extend\SchemaKinds()
        ->kind(ContentTypeKind::class),

    new Extend\ContentType('post')
        ->label('Post', 'Posts')
        ->phrases([
            'new' => 'New post',
            'all' => 'All posts',
            'count' => '{count, plural, one {# post} other {# posts}}',
            'search' => 'Search {count, plural, one {# post} other {# posts}}…',
            'empty' => 'No posts yet.',
        ])
        ->capabilities(Capability::REVISIONS, Capability::SCHEDULING, Capability::EXCERPT, Capability::LISTABLE, Capability::SEARCHABLE, Capability::AUTHOR)
        ->permalink('/blog/{slug}')
        ->sortBy('published_at', 'desc'),

    new Extend\ContentType('page')
        ->label('Page', 'Pages')
        ->phrases([
            'new' => 'New page',
            'all' => 'All pages',
            'count' => '{count, plural, one {# page} other {# pages}}',
            'search' => 'Search {count, plural, one {# page} other {# pages}}…',
            'empty' => 'No pages yet.',
        ])
        ->capabilities(Capability::HIERARCHICAL, Capability::REVISIONS, Capability::SEARCHABLE, Capability::AUTHOR)
        ->permalink('/{path}')
        ->sortBy('position'),

    // Relations every query can load with ->with(...).
    new Extend\Query()
        ->relation('parent', Relation\ParentLoader::class)
        ->relation('children', Relation\ChildrenLoader::class)
        ->relation('translations', Relation\TranslationsLoader::class),
];
