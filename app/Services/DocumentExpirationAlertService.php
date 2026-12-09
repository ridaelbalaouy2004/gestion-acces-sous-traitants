<?php

namespace App\Services;

use App\DocumentExpirationPolicy;
use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyEmployeeTraining;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use Illuminate\Support\Carbon;

class DocumentExpirationAlertService
{
    /**
     * @param  iterable<Company|CompanyEmployee|CompanyMachinery|CompanyTooling>  $entities
     * @return array<int, array<int, array{message: string, label: string, tone: string}>>
     */
    public function forEntities(iterable $entities): array
    {
        $alertsByEntity = [];

        foreach ($entities as $entity) {
            $alerts = [];

            foreach ($this->alertsForDocuments($entity->documents) as $documentAlerts) {
                array_push($alerts, ...$documentAlerts);
            }

            usort($alerts, fn (array $left, array $right): int => strcmp($left['expires_at'], $right['expires_at']));
            $alertsByEntity[$entity->getKey()] = $alerts;
        }

        return $alertsByEntity;
    }

    /**
     * @param  iterable<CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument>  $documents
     * @return array<int, array<int, array{message: string, label: string, tone: string, expires_at: string}>>
     */
    public function forDocumentsById(iterable $documents): array
    {
        return $this->alertsForDocuments($documents);
    }

    /**
     * @return array<int, array{message: string, label: string, tone: string, expires_at: string}>
     */
    public function forTraining(CompanyEmployeeTraining $training): array
    {
        $alert = $this->alertForDate(
            $training->expires_at,
            'Formation : '.$training->title,
            today()->startOfDay(),
        );

        return $alert === null ? [] : [$alert];
    }

    /**
     * @param  iterable<CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument>  $documents
     * @return array<int, array<int, array{message: string, label: string, tone: string, expires_at: string}>>
     */
    private function alertsForDocuments(iterable $documents): array
    {
        $today = today()->startOfDay();
        $alertsByDocument = [];

        foreach ($documents as $document) {
            if (
                ! ($document instanceof CompanyDocument
                    || $document instanceof CompanyEmployeeDocument
                    || $document instanceof CompanyMachineryDocument
                    || $document instanceof CompanyToolingDocument)
                || ! $document->exists
                || $document->status === $document::STATUS_REJECTED
                || ! DocumentExpirationPolicy::requiresExpirationDate($document::class, $document->type)
            ) {
                continue;
            }

            $alert = $this->alertForDate(
                $document->effectiveExpiresAt(),
                method_exists($document, 'displayLabel')
                    ? $document->displayLabel()
                    : ($document->label ?: $document::labelForType($document->type)),
                $today,
            );

            if ($alert !== null) {
                $alertsByDocument[$document->getKey()] = [$alert];
            }
        }

        return $alertsByDocument;
    }

    /**
     * @return array{message: string, label: string, tone: string, expires_at: string}|null
     */
    private function alertForDate(?Carbon $expirationDate, string $label, Carbon $today): ?array
    {
        if ($expirationDate === null) {
            return null;
        }

        $expiresAt = $expirationDate->copy()->startOfDay();

        if ($expiresAt->lt($today)) {
            $message = 'Expiré';
            $tone = 'expired';
        } elseif ($expiresAt->isSameDay($today)) {
            $message = "Expiration aujourd'hui";
            $tone = 'upcoming';
        } else {
            $daysRemaining = (int) $today->diffInDays($expiresAt);

            if ($daysRemaining > 7) {
                return null;
            }

            $message = $daysRemaining.' '.($daysRemaining === 1 ? 'jour' : 'jours').' avant expiration';
            $tone = 'upcoming';
        }

        return [
            'expires_at' => $expiresAt->toDateString(),
            'message' => $message,
            'label' => $label,
            'tone' => $tone,
        ];
    }
}
