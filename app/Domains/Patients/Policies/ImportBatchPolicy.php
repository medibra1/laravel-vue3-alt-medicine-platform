<?php

namespace App\Domains\Patients\Policies;

use App\Domains\Auth\Models\User;
use App\Domains\Patients\Models\ImportBatch;

/**
 * Who does what with a bulk import, on the center being worked on:
 * - imports.create (manager, practitioner): upload, see their own
 *   imports, send them for approval;
 * - imports.approve (manager): see every import of the center, approve
 *   or reject, undo;
 * - imports.direct (manager, or a practitioner the manager granted it to
 *   on this center): import without waiting for an approval.
 * Global admins can do everything on every center.
 */
class ImportBatchPolicy
{
    public function before(User $user, string $ability): ?bool
    {
        return $user->isGlobalAdmin() ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $user->can('imports.create') || $user->can('imports.approve');
    }

    public function create(User $user): bool
    {
        return $user->can('imports.create');
    }

    public function view(User $user, ImportBatch $batch): bool
    {
        return $this->onActiveCenter($batch)
            && ($batch->created_by === $user->id || $user->can('imports.approve'));
    }

    /**
     * Settle duplicates, discard. The uploader while it's theirs to
     * finish; the manager also while it waits for their approval.
     */
    public function update(User $user, ImportBatch $batch): bool
    {
        if (! $this->onActiveCenter($batch)) {
            return false;
        }

        return match ($batch->status) {
            ImportBatch::STATUS_ANALYZED, ImportBatch::STATUS_REJECTED => $batch->created_by === $user->id || $user->can('imports.approve'),
            ImportBatch::STATUS_PENDING => $user->can('imports.approve'),
            default => false,
        };
    }

    public function importDirectly(User $user, ImportBatch $batch): bool
    {
        return $this->onActiveCenter($batch)
            && $batch->status === ImportBatch::STATUS_ANALYZED
            && $user->can('imports.direct');
    }

    public function submit(User $user, ImportBatch $batch): bool
    {
        return $this->onActiveCenter($batch)
            && $batch->status === ImportBatch::STATUS_ANALYZED
            && $batch->created_by === $user->id;
    }

    public function approve(User $user, ImportBatch $batch): bool
    {
        return $this->onActiveCenter($batch)
            && $batch->status === ImportBatch::STATUS_PENDING
            && $user->can('imports.approve');
    }

    public function undo(User $user, ImportBatch $batch): bool
    {
        return $this->onActiveCenter($batch)
            && $batch->status === ImportBatch::STATUS_IMPORTED
            && $user->can('imports.approve');
    }

    private function onActiveCenter(ImportBatch $batch): bool
    {
        return $batch->center_id === getPermissionsTeamId();
    }
}
