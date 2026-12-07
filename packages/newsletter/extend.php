<?php

declare(strict_types=1);

use Quire\Csp\Csp;
use Quire\Csp\PolicyKind;
use Quire\Extend;
use Quire\Newsletter\Internal\Http\ConfirmController;
use Quire\Newsletter\Internal\Http\EventsController;
use Quire\Newsletter\Internal\Http\SignupController;
use Quire\Newsletter\Internal\Http\UnsubscribeController;
use Quire\Newsletter\Internal\IssueMail;
use Quire\Newsletter\Job\PruneSubscribers;
use Quire\Newsletter\NewsletterSettings;

/*
 * A newsletter list visitors join and confirm by email: from a signup form (quire_newsletter_signup(),
 * /newsletter) or a quire/forms form's opt-in box ("quire-newsletter.subscribe").
 */
return [
    new Extend\Services()
        ->autoload('Quire\\Newsletter\\', __DIR__.'/src', exclude: [
            __DIR__.'/src/Job',
            __DIR__.'/src/Internal/Job/SendConfirmation.php',
            __DIR__.'/src/Internal/Job/SendIssue.php',
            __DIR__.'/src/Internal/Tokens.php',
            __DIR__.'/src/NewsletterSettings.php',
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
        ->post('/newsletter/confirm/{token}/renew', ConfirmController::ROUTE.'_renew', [ConfirmController::class, 'renew'], requirements: ['token' => '[A-Za-z0-9_.-]{1,100}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value])
        // An issue's link: the page and its button, a mail client's one-click (RFC 8058), and subscribing again
        ->get('/newsletter/unsubscribe/{token}', UnsubscribeController::ROUTE, [UnsubscribeController::class, 'show'], requirements: ['token' => '[A-Za-z0-9_.-]{1,100}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value])
        ->post('/newsletter/unsubscribe/{token}', UnsubscribeController::ROUTE.'_take', [UnsubscribeController::class, 'unsubscribe'], requirements: ['token' => '[A-Za-z0-9_.-]{1,100}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value])
        ->post('/newsletter/unsubscribe/{token}/again', UnsubscribeController::ROUTE.'_again', [UnsubscribeController::class, 'resubscribe'], requirements: ['token' => '[A-Za-z0-9_.-]{1,100}'], defaults: [Csp::ATTRIBUTE => PolicyKind::Private->value])
        // The mail provider's webhook: HTTP Basic credentials, not a session; no CSRF, no page
        ->post('/newsletter/events/postmark', EventsController::ROUTE, EventsController::class),

    // Issues: Markdown without images (mail clients would load them from the site) or shortcodes
    new Extend\Formatter()
        ->profile(IssueMail::PROFILE, ['markdown'], images: false),

    new Extend\Settings()
        ->define(NewsletterSettings::PER_MINUTE, 'int', 50, label: 'Issues sent a minute', help: 'Subscribers an issue is sent to each minute. Your mail provider may limit how fast you send.'),

    new Extend\Jobs()
        ->schedule('quire-newsletter.prune', '55 3 * * *', PruneSubscribers::class),
];
