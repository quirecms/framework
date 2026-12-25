<?php

declare(strict_types=1);

use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command as MigrationCommand;
use Quire\Audit\AuditLog;
use Quire\Audit\AuditUndo;
use Quire\Backup\BackupLog;
use Quire\Content\Revision\PendingRevisionComments;
use Quire\Content\Revision\PendingRevisionWriter;
use Quire\Csp\Csp;
use Quire\Csp\Internal\NoThirdPartySources;
use Quire\Csp\ThirdPartySourcesInterface;
use Quire\Database\MigrationsFactory;
use Quire\Database\SchemaAssetFilter;
use Quire\Extension\Boot\OfflineBoot;
use Quire\Extension\ExtensionContributions;
use Quire\Extension\InstalledExtensions;
use Quire\Extension\State\PinnedStateListener;
use Quire\Formatter\EmbedGuardInterface;
use Quire\Formatter\Internal\DocumentStructure;
use Quire\Formatter\Internal\ExternalImages;
use Quire\Formatter\Internal\NoEmbedGuard;
use Quire\Formatter\Internal\StructureMark;
use Quire\Health\HealthCheckInterface;
use Quire\Http\Session\SessionHandlerFactory;
use Quire\Permission\Access;
use Quire\Routing\ContentRouteLoader;
use Quire\Routing\ExtensionRouteLoader;
use Quire\Settings\SettingsTransfer;
use Quire\Storage\ObjectStore;
use Quire\Storage\StorageDisks;
use Quire\Theme\ContentPreviews;
use Quire\Theme\Navigation\Internal\StoredMenus;
use Quire\Theme\Navigation\Internal\TopLevelPages;
use Quire\Theme\Navigation\NavigationProviderInterface;
use Quire\User\Preference\UserPreferences;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpFoundation\Session\Storage\Handler\PdoSessionHandler;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()
        ->defaults()
            ->autowire()
            ->autoconfigure();

    $services->instanceof(HealthCheckInterface::class)
        ->tag('quire.health_check');

    $services->load('Quire\\', '../src/')
        ->exclude([
            '../src/QuireBundle.php',
            '../src/Database/{DatabaseSchema,MigrationStorage}.php',
            // Extenders and their context are used while the container is built, not as services.
            '../src/Extend/',
            '../src/Extension/Boot/',
            '../src/Health/HealthStatus.php',
            // A page's head tags, made per page.
            '../src/Head/Head.php',
            // A public page, as providers list it.
            '../src/PublicUrl/PublicUrl.php',
            '../src/Mail/{Mail,MailNotConfiguredException,MailSettings}.php',
            // Values, not services.
            '../src/Csp/{Policy,PolicyKind}.php',
            '../src/Theme/{ThemeProblem,TemplateUrls}.php',
            '../src/Theme/Navigation/{NavigationItem,ThemeMenu}.php',
            '../src/Theme/Navigation/Menu/{InvalidMenuException,MenuItem,MenuTree,StaleMenuException,StoredMenu}.php',
            '../src/Setup/SetupStep.php',
            '../src/Extension/ExtensionManifest.php',
            // Language packages: values, and what's used while the container is built
            '../src/Translation/{ArtifactStatus,Locales,PlainTexts,TranslationArtifact,TranslationArtifacts,TranslationDelivery,TranslationsDeclaration,VersionLine}.php',
            '../src/Translation/Internal/{ArtifactLoader,TranslationArtifactsPass}.php',
            '../src/Extension/ExtensionType.php',
            '../src/Extension/Exception/',
            '../src/Extension/Event/',
            '../src/Extension/ResolvedExtensions.php',
            '../src/Extension/Rebuild/RebuildFailedException.php',
            // The state store is chosen in QuireBundle::loadExtension(), depending on "quire.extensions.pinned".
            '../src/Extension/State/{DatabaseExtensionStateStore,PinnedExtensionStateStore,SiteRequiredStateStore,ExtensionStateStoreInterface}.php',
            '../src/Settings/{Event,Exception}/',
            '../src/Settings/{SettingDefinition,SettingType}.php',
            '../src/Maker/{ExtensionSkeleton,ThemeSkeleton}.php',
            '../src/Maker/Internal/',
            '../src/Schema/Internal/{AdminLayer,SchemaChangeRefusedException}.php',
            // Values, and a serializer made per transport
            '../src/PersonalData/{EmailAddress,ExportPage,ExportGroup,ErasePage}.php',
            '../src/PersonalData/Internal/RecipientHeaders.php',
            '../src/PersonalData/Job/',
            '../src/Content/Type/{Capability,ContentTypeDefinition}.php',
            '../src/Content/Field/{FieldDefinition,FieldExpression,FieldType}.php',
            '../src/Content/Internal/{Fields,RelationFieldsPass}.php',
            '../src/Formatter/{CompiledText,FormatContext,FormatterProfile,Shortcode}.php',
            '../src/Formatter/{Exception,Internal}/',
            '../src/Content/Type/Exception/',
            '../src/Content/{Content,Status}.php',
            '../src/Content/{Command,Event,Exception,File}/',
            '../src/Content/Internal/{Locales,Row}.php',
            '../src/Content/Revision/{Comment,CommentAnchor,CommentThread,Diff,DiffLine,Merge,PendingRevision,PublicChange,PublicChangeKind,PublicNote,Review,ReviewState,Revision,Snapshot,Verdict}.php',
            '../src/Content/Revision/Internal/',
            '../src/Content/Workflow/ContentSubject.php',
            '../src/Content/Console/ConsoleErrors.php',
            '../src/Storage/{Disk,StoredObject}.php',
            '../src/Storage/Job/CollectGarbage.php',
            '../src/Content/Job/PublishDueContent.php',
            '../src/Content/Check/Job/{RecheckContent,RecheckLinkingContent}.php',
            '../src/Audit/{AuditEntry,AuditPage,AuditQuery,Origin}.php',
            '../src/Audit/Event/',
            '../src/Audit/Job/PruneAuditLog.php',
            '../src/Action/{ActionDefinition,Arguments,CommandLine,Parameter,ParameterType}.php',
            '../src/Action/Exception/',
            '../src/Jobs/{Job,JobReport,PruneFailedJobs,ScheduledTask}.php',
            '../src/Storage/Exception/',
            '../src/Content/Query/{ContentPage,ContentQuery}.php',
            '../src/Content/Query/Exception/',
            '../src/Content/Query/Internal/{NoMatch,QueryFields,QueryServicesPass}.php',
            '../src/Content/Permalink/{NoPageException,PermalinkPattern,Redirect,Resolution}.php',
            '../src/Content/Permalink/Internal/PermalinkSettings.php',
            '../src/Backup/{BackupContents,BackupRun}.php',
            '../src/User/{User,Role,CreateUser,UpdateUser,Invitation}.php',
            '../src/Audit/UndoPlan.php',
            '../src/Settings/SettingsImport.php',
            '../src/Extension/Contributions.php',
            '../src/User/Preference/{PreferenceDefinition,InvalidPreferenceException}.php',
            '../src/Permission/UserAccess.php',
            '../src/User/Exception/',
            '../src/Permission/Internal/{ContentAbilities,PermissionsPass}.php',
            '../src/Backup/Exception/',
            '../src/Theme/{Exception,Event}/',
            '../src/Theme/Seo/SeoTags.php',
            '../src/Theme/Internal/{ThemeChain,ThemePreviews,TemplatePathsPass,SlotsPass,AssetsPass,ImportMapConfigReader}.php',
        ]);

    $services->set(InstalledExtensions::class)
        ->arg('$installedJsonPath', param('quire.composer.installed_json'));

    // The rest of Boot/ runs while the container is built; this one runs extenders afterwards.
    $services->set(OfflineBoot::class);

    $services->set(ExtensionRouteLoader::class)
        ->tag('routing.loader');

    $services->set(ContentRouteLoader::class)
        ->tag('routing.loader');

    $services->set(SchemaAssetFilter::class)
        ->tag(SchemaAssetFilter::TAG);

    // Other sites' hosts in the policy: none, until quire/privacy replaces this (see Csp\Internal\CspSourcesPass).
    $services->alias(ThirdPartySourcesInterface::class, NoThirdPartySources::class);
    // Trusted shortcodes' embeds as they are, until quire/privacy replaces this with click-to-load.
    // The structure the renderer gives every theme (headings' links, notes, tables, code), after the sanitiser
    // The site's menus: the ones people published, around core's top-level pages for those they haven't
    $services->set(TopLevelPages::class);
    $services->alias(NavigationProviderInterface::class, TopLevelPages::class);
    $services->set(StoredMenus::class)->decorate(NavigationProviderInterface::class)->args(['$inner' => service('.inner')]);
    // One per process: the renderer's mark for its own ids, which MarkdownFormat and DocumentStructure share
    $services->set(StructureMark::class);
    $services->set(DocumentStructure::class);
    $services->set(ExternalImages::class);
    $services->set(NoEmbedGuard::class);
    $services->alias(EmbedGuardInterface::class, NoEmbedGuard::class);
    // For extensions and themes that print inline code with a nonce, and for tests.
    $services->set(Csp::class)->public();

    // Storage is for extensions; nothing in core uses it yet, and unused private services are removed.
    $services->set(StorageDisks::class)->public();
    $services->set(ObjectStore::class)->public();
    // For extensions recording their actions.
    $services->set(AuditLog::class)->public();
    // For admin interfaces: undoing what the audit log records.
    $services->set(AuditUndo::class)->public();
    // For admin interfaces: moving settings between sites.
    $services->set(SettingsTransfer::class)->public();
    // For admin interfaces: what each extension adds.
    $services->set(ExtensionContributions::class)->public();
    // For admin interfaces and APIs; nothing in core edits pending revisions.
    $services->set(PendingRevisionWriter::class)->public();
    $services->set(PendingRevisionComments::class)->public();
    // For admin interfaces' previews of how items will appear.
    $services->set(ContentPreviews::class)->public();
    // For telling people when the site was last backed up.
    $services->set(BackupLog::class)->public();
    // For admin interfaces and extensions: what another user may do, and each person's preferences.
    $services->set(Access::class)->public();
    $services->set(UserPreferences::class)->public();

    // Sessions in PostgreSQL, for applications that choose them (framework.session.handler_id).
    $services->set(SessionHandlerFactory::SERVICE, PdoSessionHandler::class)
        ->factory([service(SessionHandlerFactory::class), 'create']);

    // Quire's migrations have their own Doctrine Migrations setup and commands, next to the application's.
    $services->set(MigrationsFactory::SERVICE, DependencyFactory::class)
        ->factory([service(MigrationsFactory::class), 'create']);

    foreach ([
        'migrate' => MigrationCommand\MigrateCommand::class,
        'status' => MigrationCommand\StatusCommand::class,
        'list' => MigrationCommand\ListCommand::class,
        'execute' => MigrationCommand\ExecuteCommand::class,
        'version' => MigrationCommand\VersionCommand::class,
        'up-to-date' => MigrationCommand\UpToDateCommand::class,
        'current' => MigrationCommand\CurrentCommand::class,
        'latest' => MigrationCommand\LatestCommand::class,
    ] as $name => $class) {
        // Not autoconfigured: that would also register them under Doctrine's own names.
        $command = $services->set('quire.migrations.command.'.$name, $class)
            ->autowire(false)
            ->autoconfigure(false)
            ->args([service(MigrationsFactory::SERVICE), 'quire:migrations:'.$name])
            ->tag('console.command', ['command' => 'quire:migrations:'.$name] + ('migrate' === $name ? ['description' => PinnedStateListener::DESCRIPTION] : []));

        if ('migrate' === $name) {
            // It also keeps a pinned site's extensions and theme (PinnedStateListener): its help says so.
            $command->configurator([PinnedStateListener::class, 'describe']);
        }
    }
};
