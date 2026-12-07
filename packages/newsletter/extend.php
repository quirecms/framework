<?php

declare(strict_types=1);

use Quire\Csp\Csp;
use Quire\Csp\PolicyKind;
use Quire\Extend;
use Quire\Newsletter\Internal\Http\ConfirmController;
use Quire\Newsletter\Internal\Http\SignupController;
use Quire\Newsletter\Job\PruneSubscribers;

/*
 * A newsletter list visitors join and confirm by email: from a signup form (quire_newsletter_signup(),
 * /newsletter) or a quire/forms form's opt-in box ("quire-newsletter.subscribe").
 */
return [
    new Extend\Services()
        ->autoload('Quire\\Newsletter\\', __DIR__.'/src', exclude: [
            __DIR__.'/src/Job',
            __DIR__.'/src/Internal/Job/SendConfirmation.php',
        ]),

    new Extend\Migrations('Quire\\Newsletter\\Migrations', __DIR__.'/migrations'),

    new Extend\Views()
        ->namespace('quire_newsletter', __DIR__.'/templates'),

    // Opening a confirm link changes nothing; its buttons act
    new Extend\Routes()
        ->get('/newsletter', SignupController::ROUTE, [SignupController::class, 'show'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value])
        ->post('/newsletter', SignupController::SIGNUP_ROUTE, [SignupController::class, 'signUp'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value])
        ->get('/newsletter/confirm/{token}', ConfirmController::ROUTE, [ConfirmController::class, 'show'], requirements: ['token' => '[A-Za-z0-9_.-]{1,100}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value])
        ->post('/newsletter/confirm/{token}', ConfirmController::ROUTE.'_take', [ConfirmController::class, 'confirm'], requirements: ['token' => '[A-Za-z0-9_.-]{1,100}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value])
        ->post('/newsletter/confirm/{token}/renew', ConfirmController::ROUTE.'_renew', [ConfirmController::class, 'renew'], requirements: ['token' => '[A-Za-z0-9_.-]{1,100}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value]),

    new Extend\Jobs()
        ->schedule('quire-newsletter.prune', '55 3 * * *', PruneSubscribers::class),
];
