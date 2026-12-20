<?php

namespace App\Services;

use App\DocumentExpirationPolicy;
use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyEmployeeTraining;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyToolingDocument;
use App\Models\User;
use App\Notifications\DocumentExpirationAlertNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class DocumentExpirationEmailService
{
    public function __construct(private DocumentExpirationAlertService $alertService) {}

    public function sendDueAlerts(): int
    {
        $sent = 0;

        Company::query()
            ->with([
                'prestataire',
                'documents.currentVersion',
                'employees.documents.currentVersion',
                'employees.trainings.currentVersion',
                'machinery.documents.currentVersion',
                'toolings.documents.currentVersion',
            ])
            ->chunkById(100, function (Collection $companies) use (&$sent): void {
                $recipientsByPrestataire = [];

                foreach ($companies as $company) {
                    $prestataire = $company->prestataire;

                    if (! $prestataire instanceof User) {
                        continue;
                    }

                    $recipients = $recipientsByPrestataire[$prestataire->getKey()]
                        ??= $this->recipientsFor($prestataire);

                    if ($recipients->isEmpty()) {
                        continue;
                    }

                    foreach ($company->documents as $document) {
                        $sent += $this->sendDocumentAlert($document, $company, $recipients);
                    }

                    foreach ($company->employees as $employee) {
                        foreach ($employee->documents as $document) {
                            $sent += $this->sendDocumentAlert($document, $company, $recipients);
                        }

                        foreach ($employee->trainings as $training) {
                            $sent += $this->sendTrainingAlert($training, $company, $recipients);
                        }
                    }

                    foreach ($company->machinery as $machinery) {
                        foreach ($machinery->documents as $document) {
                            $sent += $this->sendDocumentAlert($document, $company, $recipients);
                        }
                    }

                    foreach ($company->toolings as $tooling) {
                        foreach ($tooling->documents as $document) {
                            $sent += $this->sendDocumentAlert($document, $company, $recipients);
                        }
                    }
                }
            });

        return $sent;
    }

    /**
     * @return Collection<int, User>
     */
    private function recipientsFor(User $prestataire): Collection
    {
        return collect([$prestataire])
            ->merge(User::reviewersForPrestataire($prestataire, 'entreprises.view')->get())
            ->filter(fn (?User $user): bool => $user instanceof User && filled($user->email))
            ->unique(fn (User $user): string => (string) $user->getKey())
            ->values();
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function sendDocumentAlert(
        CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument $document,
        Company $company,
        Collection $recipients,
    ): int {
        if (
            $document->status === $document::STATUS_REJECTED
            || ! DocumentExpirationPolicy::requiresExpirationDate($document::class, $document->type)
        ) {
            return 0;
        }

        $alerts = $this->alertService->forDocumentsById([$document]);
        $alert = $alerts[$document->getKey()][0] ?? null;

        if ($alert === null || $alert['expires_at'] !== today()->addDays(7)->toDateString()) {
            return 0;
        }

        return $this->sendToRecipients(
            $document,
            $company,
            $recipients,
            $alert['label'],
            $alert['expires_at'],
        );
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function sendTrainingAlert(
        CompanyEmployeeTraining $training,
        Company $company,
        Collection $recipients,
    ): int {
        $alert = $this->alertService->forTraining($training)[0] ?? null;

        if ($alert === null || $alert['expires_at'] !== today()->addDays(7)->toDateString()) {
            return 0;
        }

        return $this->sendToRecipients(
            $training,
            $company,
            $recipients,
            $alert['label'],
            $alert['expires_at'],
        );
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function sendToRecipients(
        CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument|CompanyEmployeeTraining $document,
        Company $company,
        Collection $recipients,
        string $label,
        string $expiresAt,
    ): int {
        $sent = 0;

        foreach ($recipients as $recipient) {
            $sent += DB::transaction(function () use ($document, $company, $recipient, $label, $expiresAt): int {
                $lockedDocument = $document::query()
                    ->lockForUpdate()
                    ->find($document->getKey());

                if (! $lockedDocument instanceof Model) {
                    return 0;
                }

                $lockedDocument->unsetRelation('currentVersion');

                if (
                    ! $lockedDocument instanceof CompanyEmployeeTraining
                    && (
                        $lockedDocument->status === $lockedDocument::STATUS_REJECTED
                        || ! DocumentExpirationPolicy::requiresExpirationDate($lockedDocument::class, $lockedDocument->type)
                    )
                ) {
                    return 0;
                }

                $currentVersion = $lockedDocument->currentVersion()->lockForUpdate()->first();
                $lockedDocument->setRelation('currentVersion', $currentVersion);

                if ($lockedDocument instanceof CompanyEmployeeTraining) {
                    $effectiveExpiresAt = $lockedDocument->expires_at;
                } else {
                    $effectiveExpiresAt = $lockedDocument->effectiveExpiresAt();
                }

                if (
                    $effectiveExpiresAt === null
                    || $effectiveExpiresAt->toDateString() !== today()->addDays(7)->toDateString()
                ) {
                    return 0;
                }

                $versionId = (string) ($currentVersion?->getKey() ?? 'legacy');

                if (
                    ! $lockedDocument instanceof CompanyEmployeeTraining
                    && $lockedDocument->effectiveExpiresAt()?->toDateString() !== today()->addDays(7)->toDateString()
                ) {
                    return 0;
                }

                $alreadySent = $recipient->notifications()
                    ->where('type', DocumentExpirationAlertNotification::class)
                    ->where('data->event', DocumentExpirationAlertNotification::EVENT_EXPIRATION_ALERT)
                    ->where('data->document_class', $document::class)
                    ->where('data->document_id', (string) $document->getKey())
                    ->where('data->version_id', $versionId)
                    ->exists();

                if ($alreadySent) {
                    return 0;
                }

                $companyUrl = $this->companyUrlForRecipient($recipient, $company);

                if ($companyUrl === null) {
                    return 0;
                }

                Notification::send($recipient, new DocumentExpirationAlertNotification(
                    $label,
                    $company->name,
                    $expiresAt,
                    $document::class,
                    (string) $document->getKey(),
                    $versionId,
                    $companyUrl,
                ));

                return 1;
            });
        }

        return $sent;
    }

    private function companyUrlForRecipient(User $recipient, Company $company): ?string
    {
        $prestataire = $company->prestataire;

        if (! $prestataire instanceof User) {
            return null;
        }

        if (
            (int) $recipient->getKey() === (int) $prestataire->getKey()
            && $recipient->roles()->where('name', 'prestataire')->exists()
        ) {
            return route('prestataire.companies.show', ['company' => $company->getKey()]);
        }

        if (! User::reviewersForPrestataire($prestataire, 'entreprises.view')->whereKey($recipient->getKey())->exists()) {
            return null;
        }

        return route('gestionnaire.companies.show', ['company' => $company->getKey()]);
    }
}
