<?php

declare(strict_types=1);

namespace Quire\Permission;

/**
 * What decides whether someone has an ability, one case per {@see AccessCause}. Later versions may add
 * cases: say something general for one you don't know.
 *
 * @api
 */
enum AccessCauseKind: string
{
    /** No such ability is declared */
    case UnknownAbility = 'unknown_ability';

    /** They're suspended: they have only what everyone has while signed out */
    case Suspended = 'suspended';

    /** They're an admin, and it isn't a protected permission */
    case Admin = 'admin';

    /** One of their roles has it by default */
    case Role = 'role';

    /** One of their roles has it because the site gave it to that role */
    case RoleAdded = 'role_added';

    /** Their role gives only this protected permission, to single people */
    case Personal = 'personal';

    /** Everyone has it by default */
    case Everyone = 'everyone';

    /** Everyone has it because the site gave it to everyone */
    case EveryoneAdded = 'everyone_added';

    /** A rule gives it to them */
    case RuleGrants = 'rule_grants';

    /** A rule refuses it, whatever roles say */
    case RuleRefuses = 'rule_refuses';

    /** None of their roles has it */
    case NoneOfTheirRoles = 'none_of_their_roles';

    /** They have no roles, and everyone doesn't have it */
    case NoRoles = 'no_roles';

    /** It's a protected permission: being an admin isn't enough */
    case Protected = 'protected';

    /** The site took it from their roles, which have it by default */
    case TakenFromRoles = 'taken_from_roles';

    /** The site took it from everyone, who has it by default */
    case TakenFromEveryone = 'taken_from_everyone';

    /** Only for items they wrote */
    case OwnOnly = 'own_only';

    /** Rules of extensions may decide differently for particular items */
    case PerItem = 'per_item';
}
