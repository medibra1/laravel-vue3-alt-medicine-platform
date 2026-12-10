<?php

namespace App\Domains\Patients\Notifications;

use App\Domains\Patients\Models\ImportBatch;
use Illuminate\Notifications\Notification;

/**
 * To the uploader: the manager approved (the data is in) or rejected
 * their import.
 */
class ImportReviewedNotification extends Notification
{
    public function __construct(private readonly ImportBatch $batch, private readonly bool $approved) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        $key = $this->approved ? 'import_approved' : 'import_rejected';

        return [
            'type' => $key,
            'title' => "notifications.{$key}.title",
            'message' => "notifications.{$key}.message",
            'params' => [
                'file' => $this->batch->original_name,
                'reason' => (string) $this->batch->rejection_reason,
            ],
            'action_url' => route('admin.imports.show', $this->batch),
        ];
    }
}
