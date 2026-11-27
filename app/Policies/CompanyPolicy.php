<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * See TenantModelPolicy for what each role can do. Importing, exporting and merging companies is for admins and the owner.
 * A merged company can never be edited or restored: the merge is the audit trail, there is no unmerge, and its page is read-only (FEAT-156).
 */
class CompanyPolicy extends TenantModelPolicy
{
    protected array $manageAbilities = ['delete', 'restore', 'deleteAny', 'restoreAny', 'import', 'export', 'merge', 'mergeAny'];

    public function import(User $user): bool
    {
        return $this->can($user, 'import', null);
    }

    public function export(User $user): bool
    {
        return $this->can($user, 'export', null);
    }

    public function mergeAny(User $user): bool
    {
        return $this->can($user, 'mergeAny', null);
    }

    public function merge(User $user, Model $record): bool
    {
        return $this->can($user, 'merge', $record);
    }

    public function update(User $user, Model $record): bool
    {
        if ($record->getAttribute('merged_into_id') !== null) {
            return false;
        }

        return parent::update($user, $record);
    }

    public function restore(User $user, Model $record): bool
    {
        if ($record->getAttribute('merged_into_id') !== null) {
            return false;
        }

        return parent::restore($user, $record);
    }
}
