<?php

declare(strict_types=1);

use Quire\Admin\Extend\Admin;
use Quire\Extend;
use Quire\Media\FileField;
use Quire\Media\Internal\Action\AddExistingImages;
use Quire\Media\Internal\Action\AddToLibrary;
use Quire\Media\Internal\Action\DescribeFile;
use Quire\Media\Internal\Action\ReplaceFile;
use Quire\Media\Internal\Action\RestoreFile;
use Quire\Media\Internal\Action\TrashFile;
use Quire\Media\Internal\Admin\ChoicesController;
use Quire\Media\Internal\Admin\FileWidget;
use Quire\Media\Internal\Admin\LibraryController;
use Quire\Media\Internal\Admin\LibraryStatements;
use Quire\Media\Internal\Admin\ThumbnailController;
use Quire\Media\Internal\Check\AltTextCheck;
use Quire\Media\Internal\Console\AddCommand;
use Quire\Media\Internal\Console\AddExistingCommand;
use Quire\Media\Internal\Console\DescribeCommand;
use Quire\Media\Internal\Console\ReplaceCommand;
use Quire\Media\Internal\Console\RestoreCommand;
use Quire\Media\Internal\Console\TakedownCommand;
use Quire\Media\Internal\Console\TrashCommand;
use Quire\Media\Internal\Http\DownloadController;
use Quire\Media\Internal\Http\LibraryFileController;
use Quire\Media\Internal\Http\PreviewController;
use Quire\Media\Internal\Library\BrowseRule;
use Quire\Media\Internal\Library\Library;
use Quire\Media\Internal\Library\PurgeTrashedFilesHandler;
use Quire\Media\Internal\Library\RecheckFileUsesHandler;
use Quire\Media\Internal\PruneUploadsHandler;
use Quire\Media\Job\PruneUploads;
use Quire\Media\Job\PurgeTrashedFiles;
use Quire\Media\MediaSettings;
use Quire\User\Role;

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
            __DIR__.'/src/Internal/Action/ActionRefusedException.php',
            __DIR__.'/src/Internal/Library/{AddedImages,FileInUseException,FreeNames,LibraryFile,LibraryFilter,LibraryPage,LibraryRefusedException,LibraryRules}.php',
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
        ->get('/media/preview/{id}', PreviewController::ROUTE, PreviewController::class, requirements: ['id' => '[0-9a-f-]{36}'])
        ->get('/media', LibraryController::ROUTE, [LibraryController::class, 'index'])
        ->get('/media/choices', ChoicesController::ROUTE, ChoicesController::class)
        ->post('/media/upload', 'quire_media_library_upload', [LibraryController::class, 'upload'])
        ->post('/media/add-existing', 'quire_media_library_add_existing', [LibraryController::class, 'addExisting'])
        ->post('/media/undo', 'quire_media_library_undo', [LibraryController::class, 'undo'])
        ->post('/media/{id}', 'quire_media_library_change', [LibraryController::class, 'change'], requirements: ['id' => '[0-9a-f-]{36}'])
        ->post('/media/{id}/thumbnail', ThumbnailController::ROUTE, ThumbnailController::class, requirements: ['id' => '[0-9a-f-]{36}'])
        ->get('/media/{id}/file', LibraryFileController::ROUTE, LibraryFileController::class, requirements: ['id' => '[0-9a-f-]{36}'])
        ->add('/media/{id}/replace', 'quire_media_library_replace', [LibraryController::class, 'replace'], methods: ['GET', 'HEAD', 'POST'], requirements: ['id' => '[0-9a-f-]{36}']),

    new Extend\Views()
        ->namespace('quire_media', __DIR__.'/templates'),

    new Extend\Assets()
        ->stylesheet('quire-media/admin.css', group: 'admin')
        ->script('quire-media/admin.js', group: 'admin'),

    new Extend\Console()
        ->command(AddCommand::class)
        ->command(AddExistingCommand::class)
        ->command(DescribeCommand::class)
        ->command(TrashCommand::class)
        ->command(RestoreCommand::class)
        ->command(ReplaceCommand::class)
        ->command(TakedownCommand::class),

    new Extend\Permissions()
        ->ability(Library::ABILITY, 'Manage the media library: describe, delete, restore and replace its files', roles: [Role::EDITOR], group: 'admin')
        ->ability(BrowseRule::ABILITY, 'Open the media library and use its files (whoever may edit content can)', group: 'admin')
        ->rule(BrowseRule::class),

    new Extend\Actions()
        ->action('quire-media.add', AddToLibrary::class)
        ->action('quire-media.add_existing', AddExistingImages::class)
        ->action('quire-media.describe', DescribeFile::class)
        ->action('quire-media.trash', TrashFile::class)
        ->action('quire-media.restore', RestoreFile::class)
        ->action('quire-media.replace', ReplaceFile::class),

    new Extend\Jobs()
        ->handler(PruneUploadsHandler::class)
        ->handler(PurgeTrashedFilesHandler::class)
        ->handler(RecheckFileUsesHandler::class)
        ->schedule('quire-media.prune-uploads', '20 3 * * *', PruneUploads::class)
        ->schedule('quire-media.purge-trash', '25 3 * * *', PurgeTrashedFiles::class),

    new Extend\Settings()
        ->define(MediaSettings::MAX_UPLOAD_MB, 'int', 20, label: 'Largest upload', help: 'In megabytes (MB), for every file field. Each field can allow less. The server\'s own limit applies too.', phrase: 'Uploads can be up to {value} MB.', min: 1)
        ->define(MediaSettings::TRASH_DAYS, 'int', 30, label: 'Keep deleted files', help: 'In days. After that, a file in the library\'s trash is deleted for good.', phrase: 'Deleted files stay in the trash for {value} days.', min: 1),

    new Admin()
        ->menu('quire-media.library', 'Media', LibraryController::ROUTE, ability: BrowseRule::ABILITY, section: 'media', order: 10, synonyms: ['files', 'images', 'photos', 'PDFs', 'uploads', 'trash'])
        ->fieldWidget(FileField::NAME, FileWidget::class)
        ->settingsPage('Media', order: 40)
        ->statements(LibraryStatements::class, ability: Library::ABILITY, overview: false),
];
