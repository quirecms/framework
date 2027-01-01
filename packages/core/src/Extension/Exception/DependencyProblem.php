<?php

declare(strict_types=1);

namespace Quire\Extension\Exception;

/**
 * Which dependency stands in the way, of {@see DependencyException}. Later versions may add cases: say
 * something general for one you don't know.
 *
 * @api
 */
enum DependencyProblem: string
{
    /** It requires an extension that isn't installed */
    case NotInstalled = 'not_installed';

    /** Something it requires, directly or not, can't run, or they require each other in a circle */
    case CantRun = 'cant_run';

    /** An extension that stays enabled requires it */
    case Required = 'required';

    /** A content type has a field of one of its types */
    case FieldInUse = 'field_in_use';
}
