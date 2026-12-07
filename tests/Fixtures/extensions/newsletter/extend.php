<?php

declare(strict_types=1);

use Quire\Forms\Extend\Form;
use Quire\Forms\FieldPrivacy;

/*
 * Forms with the newsletter's opt-in box, as a site declares them, for the newsletter's tests.
 */
return [
    // Mails the visitor a download link, which carries the confirm button
    new Form('report')
        ->label('Get the report')
        ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To send you the link', days: 730), subject: true)
        ->optIn('newsletter', 'quire-newsletter.subscribe', 'Also send me the newsletter', 'Optional. We ask you to confirm in the email.')
        ->notify(['office@example.test'])
        ->delivers('publication', 'pdf'),
    // Mails the visitor nothing: the newsletter sends its own confirm mail
    new Form('ask')
        ->label('Ask')
        ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To answer you', days: 365), subject: true)
        ->field('question', 'text', 'Your question', required: true, privacy: FieldPrivacy::identity('To answer you', days: 365))
        ->optIn('newsletter', 'quire-newsletter.subscribe', 'Also send me the newsletter')
        ->notify(['office@example.test']),
];
