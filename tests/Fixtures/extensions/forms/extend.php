<?php

declare(strict_types=1);

use Quire\Forms\Extend\Form;
use Quire\Forms\FieldPrivacy;

/*
 * A contact form, as a site declares one, for forms' tests.
 */
return [
    new Quire\Extend\Services()->autoload('Quire\\Fixtures\\Forms\\', __DIR__.'/src'),

    new Form('contact')
        ->label('Contact')
        ->field('name', 'string', 'Your name', required: true, privacy: FieldPrivacy::identity('To address you', days: 365))
        ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To answer you', days: 365), subject: true)
        ->field('topic', 'enum', 'Topic', choices: ['Sales', 'Support'], privacy: FieldPrivacy::none(days: 730))
        ->field('seats', 'int', 'Seats', min: 1, max: 20, privacy: FieldPrivacy::none(days: 730))
        ->field('message', 'text', 'Message', required: true, maxLength: 2000, privacy: FieldPrivacy::identity('To answer you', days: 30))
        ->field('consent', 'bool', 'I agree that you keep this to answer me', required: true, privacy: FieldPrivacy::none(days: 365))
        ->notify(['office@example.test'])
        ->confirmation('Thanks! We answer within two working days.')
        ->acknowledge(),

    // A publication's PDF for an address (the media fixture's), and one aimed at a field nobody withholds
    new Form('pdf')
        ->label('Get the PDF')
        ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To send you the link', days: 730), subject: true)
        ->optIn('newsletter', 'quire-fixture-forms.record', 'Also send me the newsletter', 'Optional. We ask you to confirm in the email.')
        ->optIn('updates', 'quire-missing.updates', 'Also send me updates')
        ->notify(['office@example.test'])
        ->delivers('publication', 'pdf'),
    new Form('cover')
        ->label('Get the cover')
        ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To send you the link', days: 730), subject: true)
        ->notify(['office@example.test'])
        ->delivers('publication', 'cover'),
    // A question, with the newsletter on the side
    new Form('question')
        ->label('Ask a question')
        ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To answer you', days: 365), subject: true)
        ->field('question', 'text', 'Your question', required: true, privacy: FieldPrivacy::identity('To answer you', days: 365))
        ->optIn('newsletter', 'quire-fixture-forms.record', 'Also send me the newsletter')
        ->notify(['office@example.test']),
    // Delivers a file, but replies to its emails would go nowhere: never shown
    new Form('pdf_noreply')
        ->label('Get the PDF (no replies)')
        ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To send you the link', days: 730), subject: true)
        ->delivers('publication', 'pdf'),
    // A field asked only for one topic: declared before the field it depends on, to show the order doesn't matter
    new Form('pilot')
        ->label('Pilot')
        ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To answer you', days: 365), subject: true)
        ->field('role', 'enum', 'You are', required: true, choices: ['A plant', 'An integrator', 'Something else'], onlyWhen: ['topic' => ['Pilot']], privacy: FieldPrivacy::none(days: 730))
        ->field('note', 'string', 'Your team', onlyWhen: ['topic' => ['Pilot']], privacy: FieldPrivacy::none(days: 730))
        ->field('topic', 'enum', 'Topic', required: true, choices: ['Pilot', 'Other'], privacy: FieldPrivacy::none(days: 730))
        ->notify(['office@example.test']),
    // The pages fixture's notices, some for members only
    new Form('leaflet')
        ->label('Get the leaflet')
        ->field('email', 'quire-forms.email', 'Your email', required: true, privacy: FieldPrivacy::contact('To send you the link', days: 730), subject: true)
        ->notify(['office@example.test'])
        ->delivers('notice', 'leaflet'),
];
