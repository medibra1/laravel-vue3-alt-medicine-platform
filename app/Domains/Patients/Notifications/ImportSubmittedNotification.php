<?php

namespace App\Domains\Patients\Notifications;

use App\Domains\Patients\Models\ImportBatch;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the center's managers: an import waits for their approval. Mail
 * too, since nothing reaches the patient files until someone acts.
 */
class ImportSubmittedNotification extends Notification
{
    public function __construct(private readonly ImportBatch $batch) {}

    /**
     * Database first: a mail server that is down must not cost the
     * in-app notification (channels are sent in this order and the
     * first failure stops the rest).
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('notifications.import_submitted.title'))
            ->line(__('notifications.import_submitted.message', $this->params()))
            ->action(__('notifications.import_submitted.action'), route('admin.imports.show', $this->batch));
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'import_submitted',
            'title' => 'notifications.import_submitted.title',
            'message' => 'notifications.import_submitted.message',
            'params' => $this->params(),
            'action_url' => route('admin.imports.show', $this->batch),
        ];
    }

    /** @return array<string, string> */
    private function params(): array
    {
        return [
            'name' => (string) $this->batch->createdBy?->name,
            'file' => $this->batch->original_name,
            'center' => (string) $this->batch->center?->name,
        ];
    }
}
