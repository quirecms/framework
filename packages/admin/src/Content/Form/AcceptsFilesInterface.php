<?php

declare(strict_types=1);

namespace Quire\Admin\Content\Form;

use Quire\Content\Content;
use Quire\Content\Field\FieldDefinition;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * A field widget that takes a file, e.g. an attachment's. Implemented next to
 * {@see FieldWidgetInterface}: when a type's form has such a widget, the editor sends it as
 * multipart/form-data. The widget's file input is named after the control with "[file]" appended
 * (`name="{{ control.name }}[file]"`), so the control can send other values beside it, such as alt text.
 *
 * Only an explicit save sends files: autosaves, checks and previews never do, and the editor never
 * stores what they send. A widget stores the file itself (it's the field's to decide where and how),
 * and should store it in a transaction of its own, so a save that fails on something else doesn't lose
 * the upload: the form is shown again with the stored file, and nobody uploads twice.
 *
 * @api
 */
interface AcceptsFilesInterface
{
    /**
     * The field's value from what the form sent for the control's name and the file chosen for it.
     *
     * @param mixed        $submitted What the form sent for the control's name, as for {@see FieldWidgetInterface::value()}
     * @param UploadedFile $file      The file chosen in the control's "[file]" input; may be an upload that failed ({@see UploadedFile::isValid()})
     * @param Content|null $item      The item being edited; null for a new one
     *
     * @throws InvalidInputException when the file can't be taken, e.g. "The file is larger than 20 MB."
     */
    public function valueWithFile(FieldDefinition $field, mixed $submitted, UploadedFile $file, ?Content $item): mixed;
}
