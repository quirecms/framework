<?php

declare(strict_types=1);

use Quire\Admin\Controller\AuditController;
use Quire\Admin\Controller\ConfirmController;
use Quire\Admin\Controller\ContentChangesController;
use Quire\Admin\Controller\ContentEditController;
use Quire\Admin\Controller\ContentListController;
use Quire\Admin\Controller\ContentMoreController;
use Quire\Admin\Controller\DashboardController;
use Quire\Admin\Controller\ExtensionsController;
use Quire\Admin\Controller\IntentController;
use Quire\Admin\Controller\NavigationController;
use Quire\Admin\Controller\PersonalDataController;
use Quire\Admin\Controller\PreferencesController;
use Quire\Admin\Controller\ProtectedPermissionsController;
use Quire\Admin\Controller\RolesController;
use Quire\Admin\Controller\SchemaController;
use Quire\Admin\Controller\SettingsController;
use Quire\Admin\Controller\SetupController;
use Quire\Admin\Controller\ThemesController;
use Quire\Admin\Controller\UiController;
use Quire\Admin\Controller\UsersController;
use Quire\Admin\Dashboard\Inbox\ChangesInbox;
use Quire\Admin\Dashboard\Inbox\ReportOnlyInbox;
use Quire\Admin\Dashboard\Inbox\ScheduledChecksInbox;
use Quire\Admin\Extend\Admin;
use Quire\Admin\Preferences\AdminPreferences;
use Quire\Admin\Setup;
use Quire\Admin\Site\Statement\HomepageStatement;
use Quire\Admin\Site\Statement\MailStatement;
use Quire\Extend;
use Symfony\Component\Routing\Requirement\Requirement;

/*
 * Quire's admin interface, at /admin (see "quire.routing.admin_prefix"), for users with the ability
 * "quire.admin.access". It uses only what core offers every extension: other extensions add pages to it
 * with Extend\Routes(group: 'admin'), and menu entries and dashboard widgets with Admin.
 */
return [
    // A new site's first steps: the admin's home page and a theme's empty home page show the same list,
    // which other extensions add to as the admin does
    new Extend\SetupSteps()
        ->step('quire-admin.site-name', Setup\SiteNameStep::class, priority: 400)
        ->step('quire-admin.first-post', Setup\FirstPostStep::class, priority: 300)
        ->step('quire-admin.invite', Setup\InviteStep::class, priority: 200)
        ->step('quire-admin.theme', Setup\ThemeStep::class, priority: 100),

    new Extend\Services()
        ->autoload('Quire\\Admin\\', __DIR__.'/src', exclude: [__DIR__.'/src/Extend', __DIR__.'/src/Navigation/MenuItem.php', __DIR__.'/src/Content/{ListState,NextStep}.php', __DIR__.'/src/Content/Job/ApplyToMatching.php']),

    new Extend\Routes(group: 'admin')
        ->get('/', 'quire_admin_dashboard', DashboardController::class)
        ->get('/content/{type}', 'quire_admin_content', ContentListController::class)
        ->post('/content/{type}', 'quire_admin_content_action', [ContentListController::class, 'act'])
        ->post('/content/{type}/undo', 'quire_admin_content_list_undo', [ContentListController::class, 'undo'])
        ->get('/content/{type}/new', 'quire_admin_content_new', [ContentEditController::class, 'new'])
        ->post('/content/{type}/new', 'quire_admin_content_create', [ContentEditController::class, 'create'])
        ->post('/content/{type}/preview/page', 'quire_admin_content_preview_page', [ContentEditController::class, 'previewPage'])
        ->post('/content/{type}/check', 'quire_admin_content_check', [ContentEditController::class, 'checksFragment'])
        ->post('/content/{type}/placement', 'quire_admin_content_placement', [ContentEditController::class, 'placementFragment'])
        ->get('/content/{type}/{id}', 'quire_admin_content_edit', [ContentEditController::class, 'edit'], requirements: ['id' => Requirement::UUID])
        ->post('/content/{type}/{id}', 'quire_admin_content_save', [ContentEditController::class, 'save'], requirements: ['id' => Requirement::UUID])
        ->post('/content/{type}/{id}/unpublish', 'quire_admin_content_unpublish', [ContentMoreController::class, 'unpublish'], requirements: ['id' => Requirement::UUID])
        ->post('/content/{type}/{id}/duplicate', 'quire_admin_content_duplicate', [ContentMoreController::class, 'duplicate'], requirements: ['id' => Requirement::UUID])
        ->get('/content/{type}/{id}/changes/{pending}', 'quire_admin_content_changes', [ContentChangesController::class, 'changes'], requirements: ['id' => Requirement::UUID, 'pending' => Requirement::UUID])
        ->post('/content/{type}/{id}/changes/{pending}', 'quire_admin_content_changes_action', [ContentChangesController::class, 'act'], requirements: ['id' => Requirement::UUID, 'pending' => Requirement::UUID])
        ->post('/content/{type}/{id}/changes/{pending}/comments', 'quire_admin_content_comment', [ContentChangesController::class, 'comment'], requirements: ['id' => Requirement::UUID, 'pending' => Requirement::UUID])
        ->get('/content/{type}/{id}/history', 'quire_admin_content_history', [ContentChangesController::class, 'history'], requirements: ['id' => Requirement::UUID])
        ->post('/content/{type}/{id}/restore', 'quire_admin_content_restore', [ContentChangesController::class, 'restore'], requirements: ['id' => Requirement::UUID])
        ->post('/content/{type}/{id}/place', 'quire_admin_content_place', [ContentChangesController::class, 'place'], requirements: ['id' => Requirement::UUID])
        ->post('/content-undo', 'quire_admin_content_undo', [ContentMoreController::class, 'undo'])
        ->get('/content-search', 'quire_admin_content_search', [ContentEditController::class, 'search'])
        ->get('/settings/export', 'quire_admin_settings_export', [SettingsController::class, 'export'])
        ->post('/settings/import', 'quire_admin_settings_import', [SettingsController::class, 'import'])
        ->post('/settings/defaults', 'quire_admin_settings_defaults', [SettingsController::class, 'restoreDefaults'])
        ->get('/settings/{group}', 'quire_admin_settings', SettingsController::class, requirements: ['group' => '[a-z0-9_.-]+'], defaults: ['group' => null])
        ->get('/site/{extension}', Admin::SETTINGS_ROUTE, [SettingsController::class, 'extension'], requirements: ['extension' => '[a-z0-9-]+'])
        ->post('/settings/{group}', 'quire_admin_settings_save', [SettingsController::class, 'save'], requirements: ['group' => '[a-z0-9_.-]+'])
        ->get('/setup', SetupController::ROUTE, SetupController::class)
        ->post('/setup/test-mail', 'quire_admin_setup_test_mail', [SetupController::class, 'testMail'])
        ->get('/themes', 'quire_admin_themes', ThemesController::class)
        ->get('/themes/{id}/screenshot', 'quire_admin_theme_screenshot', [ThemesController::class, 'screenshot'], requirements: ['id' => '[a-z0-9]+(?:-[a-z0-9]+)*'])
        ->post('/themes', 'quire_admin_themes_use', [ThemesController::class, 'use'])
        ->get('/navigation', 'quire_admin_navigation', NavigationController::class)
        ->get('/navigation/{menu}', 'quire_admin_navigation_menu', NavigationController::class, requirements: ['menu' => '[a-z][a-z0-9_]{0,31}'])
        ->post('/navigation/{menu}', 'quire_admin_navigation_change', [NavigationController::class, 'change'], requirements: ['menu' => '[a-z][a-z0-9_]{0,31}'])
        ->post('/navigation-undo', 'quire_admin_navigation_undo', [NavigationController::class, 'undoPublish'])
        ->get('/users', 'quire_admin_users', UsersController::class)
        ->add('/users/new', 'quire_admin_user_new', [UsersController::class, 'create'], ['GET', 'HEAD', 'POST'])
        ->add('/users/invite', 'quire_admin_users_invite', [UsersController::class, 'inviteMany'], ['GET', 'HEAD', 'POST'])
        ->add('/users/{id}', 'quire_admin_user', [UsersController::class, 'edit'], ['GET', 'HEAD', 'POST'], ['id' => Requirement::UUID])
        ->post('/users/{id}/{action}', 'quire_admin_user_act', [UsersController::class, 'act'], requirements: ['id' => Requirement::UUID, 'action' => 'suspend|activate|invite'])
        ->add('/users/{id}/delete', 'quire_admin_user_delete', [UsersController::class, 'delete'], ['GET', 'HEAD', 'POST'], ['id' => Requirement::UUID])
        ->add('/confirm', 'quire_admin_confirm', ConfirmController::class, ['GET', 'HEAD', 'POST'])
        ->get('/roles', 'quire_admin_roles', RolesController::class)
        ->post('/roles', 'quire_admin_roles_create', [RolesController::class, 'create'])
        ->get('/access', 'quire_admin_access', [RolesController::class, 'check'])
        ->get('/roles/{role}', 'quire_admin_role', [RolesController::class, 'show'], requirements: ['role' => '[a-z][a-z0-9_-]*'])
        ->post('/roles/{role}', 'quire_admin_role_save', [RolesController::class, 'save'], requirements: ['role' => '[a-z][a-z0-9_-]*'])
        ->post('/roles/{role}/review', 'quire_admin_role_review', [RolesController::class, 'review'], requirements: ['role' => '[a-z][a-z0-9_-]*'])
        ->post('/roles/{role}/rename', 'quire_admin_role_rename', [RolesController::class, 'rename'], requirements: ['role' => '[a-z][a-z0-9_-]*'])
        ->add('/roles/{role}/delete', 'quire_admin_role_delete', [RolesController::class, 'delete'], ['GET', 'HEAD', 'POST'], ['role' => '[a-z][a-z0-9_-]*'])
        ->get('/roles/protected/{ability}', 'quire_admin_protected', ProtectedPermissionsController::class, requirements: ['ability' => '[a-z0-9_-]+(?:\.[a-z0-9_-]+)+'])
        ->add('/roles/protected/{ability}/give', 'quire_admin_protected_give', [ProtectedPermissionsController::class, 'give'], ['GET', 'HEAD', 'POST'], ['ability' => '[a-z0-9_-]+(?:\.[a-z0-9_-]+)+'])
        ->post('/roles/protected/{ability}/person', 'quire_admin_protected_person', [ProtectedPermissionsController::class, 'person'], requirements: ['ability' => '[a-z0-9_-]+(?:\.[a-z0-9_-]+)+'])
        ->add('/roles/protected/{ability}/take-back', 'quire_admin_protected_take_back', [ProtectedPermissionsController::class, 'takeBack'], ['GET', 'HEAD', 'POST'], ['ability' => '[a-z0-9_-]+(?:\.[a-z0-9_-]+)+'])
        ->add('/users/{id}/roles/{role}/{action}', 'quire_admin_user_role', [ProtectedPermissionsController::class, 'role'], ['GET', 'HEAD', 'POST'], ['id' => Requirement::UUID, 'role' => '[a-z][a-z0-9_-]*', 'action' => 'give|take-back'])
        ->get('/extensions', 'quire_admin_extensions', ExtensionsController::class)
        ->get('/extensions/{id}/{action}', 'quire_admin_extension_confirm', [ExtensionsController::class, 'confirm'], requirements: ['id' => '[a-z0-9]+(?:-[a-z0-9]+)*', 'action' => 'enable|disable|purge'])
        ->post('/extensions/{id}/{action}', 'quire_admin_extension_act', [ExtensionsController::class, 'act'], requirements: ['id' => '[a-z0-9]+(?:-[a-z0-9]+)*', 'action' => 'enable|disable|purge'])
        ->get('/schema', 'quire_admin_schema', SchemaController::class)
        ->add('/schema/types/new', 'quire_admin_schema_new', [SchemaController::class, 'edit'], ['GET', 'HEAD', 'POST'])
        ->add('/schema/types/{name}', 'quire_admin_schema_type', [SchemaController::class, 'edit'], ['GET', 'HEAD', 'POST'], ['name' => '[a-z][a-z0-9_]{0,63}'])
        ->add('/schema/types/{name}/fields/{field}/purge', 'quire_admin_schema_purge', [SchemaController::class, 'purge'], ['GET', 'HEAD', 'POST'], ['name' => '[a-z][a-z0-9_]{0,63}', 'field' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'])
        ->get('/personal-data', 'quire_admin_personal_data', PersonalDataController::class)
        ->add('/personal-data/new', 'quire_admin_personal_data_new', [PersonalDataController::class, 'create'], ['GET', 'HEAD', 'POST'])
        ->get('/personal-data/{id}', 'quire_admin_personal_data_request', [PersonalDataController::class, 'show'], requirements: ['id' => Requirement::UUID])
        ->get('/personal-data/{id}/download', 'quire_admin_personal_data_download', [PersonalDataController::class, 'download'], requirements: ['id' => Requirement::UUID])
        ->post('/personal-data/{id}/{action}', 'quire_admin_personal_data_act', [PersonalDataController::class, 'act'], requirements: ['id' => Requirement::UUID, 'action' => 'run|close'])
        ->get('/audit', 'quire_admin_audit', AuditController::class)
        ->get('/audit/export', 'quire_admin_audit_export', [AuditController::class, 'export'])
        ->post('/audit/undo', 'quire_admin_audit_undo', [AuditController::class, 'undo'])
        ->add('/preferences', 'quire_admin_preferences', PreferencesController::class, ['GET', 'HEAD', 'POST'])
        ->post('/preferences/hood', 'quire_admin_hood', [PreferencesController::class, 'hood'])
        ->get('/find', 'quire_admin_find', IntentController::class)
        ->post('/find', 'quire_admin_intent', [IntentController::class, 'do'])
        ->post('/find/undo', 'quire_admin_intent_undo', [IntentController::class, 'undo'])
        ->get('/ui', 'quire_admin_ui', UiController::class),

    // How each person likes the admin (see Preferences\AdminPreferences).
    new Extend\Preferences()
        ->define(AdminPreferences::THEME, 'enum', 'system', choices: AdminPreferences::CHOICES[AdminPreferences::THEME])
        ->define(AdminPreferences::CONTRAST, 'enum', 'standard', choices: AdminPreferences::CHOICES[AdminPreferences::CONTRAST])
        ->define(AdminPreferences::TEXT, 'enum', 'md', choices: AdminPreferences::CHOICES[AdminPreferences::TEXT])
        ->define(AdminPreferences::DENSITY, 'enum', 'comfortable', choices: AdminPreferences::CHOICES[AdminPreferences::DENSITY])
        ->define(AdminPreferences::MOTION, 'enum', 'system', choices: AdminPreferences::CHOICES[AdminPreferences::MOTION])
        ->define(AdminPreferences::HOOD, 'bool', false)
        ->define(AdminPreferences::SINGLE_KEYS, 'bool', true),

    new Extend\Views()
        ->namespace('quire_admin', __DIR__.'/templates'),

    new Extend\Assets()
        // Quire UI, the admin's design system, then the admin's own pages.
        ->stylesheet('quire-admin/quire-ui.css', group: 'admin')
        ->stylesheet('quire-admin/admin.css', group: 'admin')
        ->script('quire-admin/admin.js', group: 'admin'),

    new Admin()
        ->menu('quire-admin.dashboard', 'Home', 'quire_admin_dashboard', section: 'general', order: 0)
        ->menu('quire-admin.settings', 'Overview', 'quire_admin_settings', ability: SettingsController::ABILITY, section: 'site', order: 10, synonyms: ['settings', 'site settings', 'status'])
        // Further down the same page
        ->menu('quire-admin.general', 'General', 'quire_admin_settings', ['_fragment' => 'general'], ability: SettingsController::ABILITY, section: 'site', order: 15, synonyms: ['settings', 'site settings'])
        ->menu('quire-admin.themes', 'Look', 'quire_admin_themes', ability: ThemesController::ABILITY, section: 'site', order: 20, synonyms: ['themes', 'appearance', 'design', 'colors'])
        ->menu('quire-admin.navigation', 'Navigation menu', 'quire_admin_navigation', ability: NavigationController::ABILITY, section: 'site', order: 25, synonyms: ['menus', 'menu', 'navigation', 'header', 'footer', 'links'])
        ->menu('quire-admin.extensions', 'Extensions', 'quire_admin_extensions', ability: ExtensionsController::ABILITY, section: 'site', order: 20, group: 'operator', synonyms: ['plugins', 'add-ons'])
        ->menu('quire-admin.schema', 'Content types', 'quire_admin_schema', ability: SchemaController::ABILITY, section: 'site', order: 10, group: 'operator')
        ->menu('quire-admin.setup', 'Server setup', SetupController::ROUTE, ability: SetupController::ABILITY, section: 'site', order: 30, group: 'operator')
        ->menu('quire-admin.audit', 'Activity', 'quire_admin_audit', ability: AuditController::ABILITY, section: 'activity', order: 10)
        ->menu('quire-admin.users', 'Users', 'quire_admin_users', ability: UsersController::ABILITY, section: 'users', order: 10)
        ->menu('quire-admin.roles', 'Roles', 'quire_admin_roles', ability: RolesController::ABILITY, section: 'users', order: 20)
        ->menu('quire-admin.access', 'Check access', 'quire_admin_access', ability: RolesController::ABILITY, section: 'users', order: 30)
        ->menu('quire-admin.personal-data', 'Personal data requests', 'quire_admin_personal_data', ability: PersonalDataController::ABILITY, section: 'users', order: 40)
        ->inbox(ChangesInbox::class)
        ->inbox(ScheduledChecksInbox::class)
        ->inbox(ReportOnlyInbox::class, ability: SetupController::ABILITY)
        ->statements(HomepageStatement::class, ability: SettingsController::ABILITY)
        ->statements(MailStatement::class, ability: SetupController::ABILITY),
];
