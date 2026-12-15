<?php

declare(strict_types=1);

use Quire\Admin\Extend\Admin;
use Quire\Csp\Csp;
use Quire\Csp\PolicyKind;
use Quire\Extend;
use Quire\Forms\EmailField;
use Quire\Forms\FormsSettings;
use Quire\Forms\Internal\Admin\FormBuilderController;
use Quire\Forms\Internal\Admin\RecipientsStatement;
use Quire\Forms\Internal\Admin\SubmissionsController;
use Quire\Forms\Internal\FormKind;
use Quire\Forms\Internal\FormShortcode;
use Quire\Forms\Internal\Http\DownloadController;
use Quire\Forms\Internal\Http\SubmitController;
use Quire\Forms\Job\PruneSubmissions;

/*
 * Forms on the site: declared in code (Forms\Extend\Form) or made in the admin (the "form" kind), put in
 * pages with [[form name=…]], kept as long as visitors were told, and mailed to the site.
 */
return [
    new Extend\Services()
        ->autoload('Quire\\Forms\\', __DIR__.'/src', exclude: [
            __DIR__.'/src/Extend',
            __DIR__.'/src/Job',
            __DIR__.'/src/FieldPrivacy.php',
            __DIR__.'/src/FormsSettings.php',
            __DIR__.'/src/EmailField.php',
            __DIR__.'/src/Internal/FormKind.php',
            __DIR__.'/src/Internal/FormDefinition.php',
            __DIR__.'/src/Internal/FormField.php',
            __DIR__.'/src/Internal/SubmissionRows.php',
            __DIR__.'/src/Internal/Admin/CsvExport.php',
            __DIR__.'/src/Internal/Delivery/DeliveryTarget.php',
            __DIR__.'/src/Internal/Job/SendDownloadLink.php',
            __DIR__.'/src/Internal/Job/RunOptIn.php',
            __DIR__.'/src/OptIn.php',
            __DIR__.'/src/MailBlock.php',
            __DIR__.'/src/GuardResult.php',
        ]),

    new Extend\Migrations('Quire\\Forms\\Migrations', __DIR__.'/migrations'),

    new Extend\Views()
        ->namespace('quire_forms', __DIR__.'/templates'),

    new Extend\Assets()
        ->stylesheet('quire-forms/forms.css'),

    new Extend\FieldTypes()
        ->type(FormKind::EMAIL, EmailField::class),

    new Extend\SchemaKinds()
        ->kind(FormKind::class),

    new Extend\Formatter()
        ->shortcode('form', FormShortcode::class, trusted: true),

    new Extend\Routes()
        // A download link's pages: opening changes nothing, the buttons act
        ->get('/forms/download/{token}', DownloadController::ROUTE, [DownloadController::class, 'show'], requirements: ['token' => '[A-Za-z0-9_.-]{1,100}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value])
        ->post('/forms/download/{token}', DownloadController::ROUTE.'_take', [DownloadController::class, 'download'], requirements: ['token' => '[A-Za-z0-9_.-]{1,100}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value])
        ->post('/forms/download/{token}/renew', DownloadController::ROUTE.'_renew', [DownloadController::class, 'renew'], requirements: ['token' => '[A-Za-z0-9_.-]{1,100}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value])
        ->post('/forms/{name}', SubmitController::ROUTE, SubmitController::class, requirements: ['name' => '[a-z][a-z0-9_]{0,63}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value]),

    new Extend\Settings()
        ->define(FormsSettings::NOTIFY_TO, 'string', '', label: 'Send submissions to', help: 'One address per line. Leave it empty to send them to the site\'s admins. A form can name its own.', widget: 'textarea', phrase: 'New messages are e-mailed to {value}.', valueLabels: ['' => 'the site\'s admins'], synonyms: ['form messages', 'recipients']),

    new Extend\Jobs()
        ->schedule('quire-forms.prune', '50 3 * * *', PruneSubmissions::class),

    // Submissions are personal data: admins only, unless the owner gives others the right
    new Extend\Permissions()
        ->ability(SubmissionsController::ABILITY, 'See, export and delete form submissions', roles: [], group: 'admin'),

    new Extend\Routes(group: 'admin')
        // The builder: "/forms/build" isn't a page, and submissions' paths take an ID after the name
        ->add('/forms/build/new', FormBuilderController::ROUTE.'_new', [FormBuilderController::class, 'edit'], ['GET', 'HEAD', 'POST'])
        ->add('/forms/build/{name}', FormBuilderController::ROUTE, [FormBuilderController::class, 'edit'], ['GET', 'HEAD', 'POST'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}'])
        ->add('/forms/build/{name}/fields/{field}/purge', FormBuilderController::ROUTE.'_purge', [FormBuilderController::class, 'purge'], ['GET', 'HEAD', 'POST'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}', 'field' => '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}'])
        ->get('/forms', SubmissionsController::ROUTE, [SubmissionsController::class, 'index'])
        ->get('/forms/{name}', SubmissionsController::ROUTE.'_form', [SubmissionsController::class, 'form'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}'])
        ->get('/forms/{name}/export.csv', SubmissionsController::ROUTE.'_export', [SubmissionsController::class, 'export'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}'])
        ->get('/forms/{name}/{id}', SubmissionsController::ROUTE.'_submission', [SubmissionsController::class, 'submission'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}', 'id' => '[0-9a-f-]{36}'])
        ->add('/forms/{name}/{id}/delete', SubmissionsController::ROUTE.'_delete', [SubmissionsController::class, 'delete'], ['GET', 'POST'], requirements: ['name' => '[a-z][a-z0-9_]{0,63}', 'id' => '[0-9a-f-]{36}']),

    new Extend\Assets()
        ->stylesheet('quire-forms/admin.css', group: 'admin'),

    new Admin()
        ->menu('quire-forms.submissions', 'Forms', SubmissionsController::ROUTE, ability: SubmissionsController::ABILITY, section: 'site', order: 30)
        ->settingsOn(SubmissionsController::ROUTE)
        ->statements(RecipientsStatement::class, ability: SubmissionsController::ABILITY),
];
