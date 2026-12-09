<?php

namespace App\Policies;

use App\Models\Quote;
use App\Models\User;

/**
 * See TenantModelPolicy for what each role can do. The status of a quote (sent, accepted, declined, expired, back to
 * draft) is changed by admins, the owner or the quote's creator, like invoices. Exporting is for admins and the owner.
 */
class QuotePolicy extends TenantModelPolicy
{
    protected array $manageAbilities = ['delete', 'restore', 'deleteAny', 'restoreAny', 'export'];

    public function export(User $user): bool
    {
        return $this->can($user, 'export', null);
    }

    /**
     * Whether the user may change the status of the quote: admins and the owner, or a member who created it.
     */
    public function changeStatus(User $user, Quote $quote): bool
    {
        $role = $this->roleOf($user, $quote);

        return $role !== null
            && ($role->canManage()
                || ($role->canEdit() && $quote->created_by !== null && (int) $quote->created_by === $user->getKey()));
    }
}
