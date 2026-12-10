<?php

namespace App\Domains\Patients\Models;

use App\Domains\Auth\Models\User;
use App\Domains\Core\Models\Center;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\MediaLibrary\HasMedia;
use Spatie\MediaLibrary\InteractsWithMedia;

/**
 * One uploaded workbook for one center. Statuses (plain column, not
 * spatie/laravel-model-status: a batch has no history worth keeping
 * beyond reviewed_at/imported_at/undone_at):
 * - analyzed: read and checked, waiting for the uploader;
 * - pending_review: sent to the center's manager for approval;
 * - rejected: refused by the manager;
 * - imported: written to the real tables;
 * - undone: imported, then removed again.
 *
 * @property array<string, mixed>|null $layout
 * @property array<string, mixed>|null $summary
 */
class ImportBatch extends Model implements HasMedia
{
    use InteractsWithMedia;

    public const STATUS_ANALYZED = 'analyzed';

    public const STATUS_PENDING = 'pending_review';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_IMPORTED = 'imported';

    public const STATUS_UNDONE = 'undone';

    protected $guarded = ['id'];

    protected $casts = [
        'layout' => 'array',
        'summary' => 'array',
        'reviewed_at' => 'datetime',
        'imported_at' => 'datetime',
        'undone_at' => 'datetime',
    ];

    /** Still editable: decisions can change, it can be re-analyzed, committed or discarded. */
    public function isOpen(): bool
    {
        return in_array($this->status, [self::STATUS_ANALYZED, self::STATUS_PENDING], true);
    }

    public function hasErrors(): bool
    {
        return ($this->summary['errors'] ?? 0) > 0;
    }

    /** Probable duplicates still waiting for a create/skip/link choice. */
    public function pendingDecisions(): int
    {
        return $this->rows()
            ->where('sheet', 'patients')
            ->whereNotNull('duplicate_patient_id')
            ->whereNull('decision')
            ->count();
    }

    /**
     * The uploaded file stays on the private disk: it holds patient data.
     */
    public function registerMediaCollections(): void
    {
        $this->addMediaCollection('source')->useDisk('local')->singleFile();
    }

    /** @return BelongsTo<Center, $this> */
    public function center(): BelongsTo
    {
        return $this->belongsTo(Center::class);
    }

    /** @return BelongsTo<User, $this> */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /** @return BelongsTo<User, $this> */
    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }

    /** @return HasMany<ImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(ImportRow::class);
    }
}
