<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DocumentExpirationAlertNotification extends Notification
{
    use Queueable;

    public const EVENT_EXPIRATION_ALERT = 'document_expiration_alert';

    public function __construct(
        public readonly string $documentLabel,
        public readonly string $companyName,
        public readonly string $expiresAt,
        public readonly string $documentClass,
        public readonly string $documentId,
        public readonly string $versionId,
        public readonly string $companyUrl,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Expiration prochaine d’un document')
            ->greeting('Bonjour '.$notifiable->name.',')
            ->line('Un document de l’entreprise '.$this->companyName.' expire dans 7 jours.')
            ->line('Document : '.$this->documentLabel)
            ->line('Date d’expiration : '.$this->expiresAt)
            ->line('Veuillez renouveler ce document avant sa date d’expiration.')
            ->action('Consulter le dossier', $this->companyUrl);
    }

    /**
     * @return array<string, string>
     */
    public function toDatabase(object $notifiable): array
    {
        return [
            'event' => self::EVENT_EXPIRATION_ALERT,
            'document_class' => $this->documentClass,
            'document_id' => $this->documentId,
            'version_id' => $this->versionId,
            'expires_at' => $this->expiresAt,
        ];
    }
}
