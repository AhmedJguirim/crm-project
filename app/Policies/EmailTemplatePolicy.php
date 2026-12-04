<?php

namespace App\Policies;

/**
 * Templates are used by every member who sends email, so changing them needs an admin or the owner; every role can
 * see them. See TenantModelPolicy.
 */
class EmailTemplatePolicy extends TenantModelPolicy
{
    protected array $editAbilities = [];

    protected array $manageAbilities = ['create', 'update', 'updateAny', 'replicate', 'reorder', 'delete', 'restore', 'deleteAny', 'restoreAny'];
}
