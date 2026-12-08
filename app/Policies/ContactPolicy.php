<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * See TenantModelPolicy for what each role can do. Importing, exporting and merging contacts is for admins and the owner.
 * A merged contact can never be edited or restored: the merge is the audit trail, there is no unmerge, and its page is read-only (FEAT-156).
 * Erasing a contact's personal data is for admins and the owner; it is refused on a merged contact (its survivor is the one to erase) and on one already
 * erased, and an erased contact can never be edited or restored (FEAT-217).
 * Exporting a contact's personal data is for admins and the owner, and refused on a merged or an erased contact (FEAT-218).
 */
class ContactPolicy extends TenantModelPolicy
{
    protected array $manageAbilities = ['delete', 'restore', 'deleteAny', 'restoreAny', 'import', 'export', 'merge', 'mergeAny', 'erase', 'exportData'];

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

    public function erase(User $user, Model $record): bool
    {
        if ($record->getAttribute('merged_into_id') !== null || $record->getAttribute('erased_at') !== null) {
            return false;
        }

        return $this->can($user, 'erase', $record);
    }

    public function exportData(User $user, Model $record): bool
    {
        if ($record->getAttribute('merged_into_id') !== null || $record->getAttribute('erased_at') !== null) {
            return false;
        }

        return $this->can($user, 'exportData', $record);
    }

    public function update(User $user, Model $record): bool
    {
        if ($record->getAttribute('merged_into_id') !== null || $record->getAttribute('erased_at') !== null) {
            return false;
        }

        return parent::update($user, $record);
    }

    public function restore(User $user, Model $record): bool
    {
        if ($record->getAttribute('merged_into_id') !== null || $record->getAttribute('erased_at') !== null) {
            return false;
        }

        return parent::restore($user, $record);
    }
}
