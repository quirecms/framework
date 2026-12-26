<?php

declare(strict_types=1);

namespace Quire\Admin\Content\Form;

use Quire\Content\Content;
use Quire\Content\Field\FieldDefinition;
use Quire\Content\Revision\PendingRevision;

/**
 * A field widget that does something once its item is saved, e.g. what a checkbox beside the field asks
 * for. Implemented next to {@see FieldWidgetInterface}. The editor calls it after every explicit save that
 * succeeded, when the save is committed, and never for an autosave.
 *
 * It must not change the item or its changes: what the editor does next, e.g. publishing, is for the version
 * it was given. When it fails, the failure is logged, the person is told, and the editor goes on.
 *
 * @experimental
 */
interface AfterSaveInterface
{
    /**
     * @param mixed                $submitted What the form sent for the control's name, as for {@see FieldWidgetInterface::value()}
     * @param bool                 $fileSent  Whether a file was sent with it (see {@see AcceptsFilesInterface})
     * @param PendingRevision|null $changes   The person's changes to a published item, which the save went to; null when it went to the item
     */
    public function saved(FieldDefinition $field, mixed $submitted, bool $fileSent, Content $item, ?PendingRevision $changes): void;
}
