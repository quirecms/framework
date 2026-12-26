<?php

declare(strict_types=1);

namespace Quire\Media;

/**
 * The media extension's settings.
 *
 * @api
 */
final class MediaSettings
{
    /** The largest file anyone may upload, in megabytes, whatever a field allows */
    public const string MAX_UPLOAD_MB = 'quire-media.max_upload_mb';

    /** How many days a deleted file stays in the library's trash */
    public const string TRASH_DAYS = 'quire-media.trash_days';
}
