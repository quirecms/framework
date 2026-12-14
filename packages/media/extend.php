<?php

declare(strict_types=1);

use Quire\Admin\Extend\Admin;
use Quire\Extend;
use Quire\Media\FileField;
use Quire\Media\Internal\Admin\FileWidget;
use Quire\Media\Internal\Check\AltTextCheck;
use Quire\Media\Internal\Console\TakedownCommand;
use Quire\Media\Internal\Http\DownloadController;
use Quire\Media\Internal\Http\PreviewController;
use Quire\Media\Internal\PruneUploadsHandler;
use Quire\Media\Job\PruneUploads;
use Quire\Media\MediaSettings;

/*
 * Media: file fields for content (images and PDFs), uploaded in the editor without their metadata, kept
 * while content uses them, and delivered by who may see the content.
 */
return [
    new Extend\Services()
        ->autoload('Quire\\Media\\', __DIR__.'/src', exclude: [
            __DIR__.'/src/FileField.php',
            __DIR__.'/src/MediaSettings.php',
            __DIR__.'/src/Job',
            __DIR__.'/src/Internal/Image/UnreadableImageException.php',
            __DIR__.'/src/Internal/UploadRefusedException.php',
        ]),

    new Extend\FieldTypes()
        ->type(FileField::NAME, FileField::class),

    // Images for everyone have URLs that can be cached for good; every other file goes through Quire.
    new Extend\Storage()
        ->disk(FileField::PUBLIC_DISK, public: true, label: 'Images in content')
        ->disk(FileField::PRIVATE_DISK, public: false, label: 'Files in content, delivered by Quire'),

    new Extend\Migrations('Quire\\Media\\Migrations', __DIR__.'/migrations'),

    new Extend\ContentChecks()
        ->check('quire-media.alt-text', AltTextCheck::class, 'Images in file fields have alt text'),

    new Extend\Routes()
        ->get('/_quire/files/{id}/{field}/{name}', DownloadController::ROUTE, DownloadController::class, requirements: ['id' => '[0-9a-f-]{36}', 'field' => '[a-z][a-z0-9_]{0,63}', 'name' => '[^/]{1,200}']),

    new Extend\Routes(group: 'admin')
        ->get('/media/preview/{id}', PreviewController::ROUTE, PreviewController::class, requirements: ['id' => '[0-9a-f-]{36}']),

    new Extend\Views()
        ->namespace('quire_media', __DIR__.'/templates'),

    new Extend\Assets()
        ->stylesheet('quire-media/admin.css', group: 'admin'),

    new Extend\Console()
        ->command(TakedownCommand::class),

    new Extend\Jobs()
        ->handler(PruneUploadsHandler::class)
        ->schedule('quire-media.prune-uploads', '20 3 * * *', PruneUploads::class),

    new Extend\Settings()
        ->define(MediaSettings::MAX_UPLOAD_MB, 'int', 20, label: 'Largest upload', help: 'In megabytes (MB), for every file field. Each field can allow less. The server\'s own limit applies too.', phrase: 'Uploads can be up to {value} MB.', min: 1),

    new Admin()
        ->fieldWidget(FileField::NAME, FileWidget::class)
        ->settingsPage('Media', order: 40),
];
