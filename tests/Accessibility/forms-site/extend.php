<?php

declare(strict_types=1);

use Quire\Forms\Extend\Form;
use Quire\Forms\FieldPrivacy;

/*
 * The CI's site with a contact form (quire/forms) of every field type, to check the form on a page.
 */
return [
    new Quire\Extend\Assets()->entrypoint('app'),

    new Form('contact')
        ->label('Contact')
        ->field('name', 'string', 'Your name', required: true, privacy: FieldPrivacy::identity('To address you', days: 365))
        ->field('email', 'quire-forms.email', 'Your email', required: true, help: 'We answer to this address.', privacy: FieldPrivacy::contact('To answer you', days: 365), subject: true)
        ->field('topic', 'enum', 'Topic', choices: ['Sales', 'Support'], privacy: FieldPrivacy::none(days: 730))
        ->field('days', 'list', 'Days that suit you', choices: ['Monday', 'Tuesday', 'Wednesday'], privacy: FieldPrivacy::none(days: 730))
        ->field('seats', 'int', 'Seats', min: 1, max: 20, privacy: FieldPrivacy::none(days: 730))
        ->field('budget', 'float', 'Budget', privacy: FieldPrivacy::none(days: 730))
        ->field('date', 'date', 'Preferred date', privacy: FieldPrivacy::none(days: 730))
        ->field('call', 'datetime', 'Call me at', privacy: FieldPrivacy::none(days: 730))
        ->field('message', 'text', 'Message', required: true, maxLength: 2000, privacy: FieldPrivacy::identity('To answer you', days: 90))
        ->field('consent', 'bool', 'I agree that you keep this to answer me', required: true, privacy: FieldPrivacy::none(days: 365))
        ->confirmation('Thanks! We answer within two working days.'),
];
