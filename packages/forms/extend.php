<?php

declare(strict_types=1);

use Quire\Csp\Csp;
use Quire\Csp\PolicyKind;
use Quire\Extend;
use Quire\Forms\EmailField;
use Quire\Forms\FormsSettings;
use Quire\Forms\Internal\FormKind;
use Quire\Forms\Internal\FormShortcode;
use Quire\Forms\Internal\Http\SubmitController;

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
        ->post('/forms/{name}', SubmitController::ROUTE, SubmitController::class, requirements: ['name' => '[a-z][a-z0-9_]{0,63}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value]),

    new Extend\Settings()
        ->define(FormsSettings::NOTIFY_TO, 'string', '', label: 'Send submissions to', help: 'Email addresses, one per line, that get each form\'s submissions. Empty: the site\'s admins. A form can name its own.', widget: 'textarea'),
];
