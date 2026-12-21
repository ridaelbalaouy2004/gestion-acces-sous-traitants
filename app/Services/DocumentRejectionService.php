<?php

namespace App\Services;

use App\DocumentWorkflowStatus;
use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\CompanyEmployee;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyMachinery;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyTooling;
use App\Models\CompanyToolingDocument;
use App\Models\User;
use App\Notifications\CompanyEmployeeWorkflowNotification;
use App\Notifications\CompanyMachineryWorkflowNotification;
use App\Notifications\CompanyToolingWorkflowNotification;
use InvalidArgumentException;
use LogicException;

class DocumentRejectionService
{
    /**
     * @param  array<string, mixed>  $additionalMetadata
     */
    public function rejectDocument(
        Company|CompanyEmployee|CompanyMachinery|CompanyTooling $dossier,
        CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument $document,
        string $reason,
        ?User $actor,
        array $additionalMetadata = [],
    ): bool {
        if ($document->status === $document::STATUS_REJECTED) {
            return false;
        }

        $statusBeforeRejection = DocumentWorkflowStatus::statusBeforeDocumentRejection($dossier);
        $fromStatus = $document->status;

        $document->update([
            'status' => $document::STATUS_REJECTED,
            'rejection_reason' => $reason,
            'validated_by' => $actor?->getKey(),
            'validated_at' => now(),
        ]);

        $history = $dossier instanceof Company
            ? $dossier->reviewHistory()
            : $dossier->history();

        $history->create([
            ...$this->documentHistoryForeignKey($dossier, $document),
            'user_id' => $actor?->getKey(),
            'action' => 'document_rejected',
            'from_status' => $fromStatus,
            'to_status' => $document::STATUS_REJECTED,
            'reason' => $reason,
            'metadata' => [
                'dossier_status_before_document_rejection' => $statusBeforeRejection,
                ...$additionalMetadata,
            ],
        ]);

        DocumentWorkflowStatus::synchronize($dossier);
        $this->notifyProvider($dossier, $document, $reason);

        return true;
    }

    /**
     * @return array<string, int>
     */
    private function documentHistoryForeignKey(
        Company|CompanyEmployee|CompanyMachinery|CompanyTooling $dossier,
        CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument $document,
    ): array {
        return match (true) {
            $dossier instanceof Company && $document instanceof CompanyDocument => [
                'company_document_id' => (int) $document->getKey(),
            ],
            $dossier instanceof CompanyEmployee && $document instanceof CompanyEmployeeDocument => [
                'company_employee_document_id' => (int) $document->getKey(),
            ],
            $dossier instanceof CompanyMachinery && $document instanceof CompanyMachineryDocument => [
                'company_machinery_document_id' => (int) $document->getKey(),
            ],
            $dossier instanceof CompanyTooling && $document instanceof CompanyToolingDocument => [
                'company_tooling_document_id' => (int) $document->getKey(),
            ],
            default => throw new InvalidArgumentException('Le document ne correspond pas au dossier fourni.'),
        };
    }

    private function notifyProvider(
        Company|CompanyEmployee|CompanyMachinery|CompanyTooling $dossier,
        CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument $document,
        string $reason,
    ): void {
        if ($dossier instanceof Company) {
            return;
        }

        $notification = match (true) {
            $dossier instanceof CompanyEmployee && $document instanceof CompanyEmployeeDocument => new CompanyEmployeeWorkflowNotification(
                $dossier,
                CompanyEmployeeWorkflowNotification::EVENT_DOCUMENT_REJECTED,
                $document,
                $reason,
            ),
            $dossier instanceof CompanyMachinery && $document instanceof CompanyMachineryDocument => new CompanyMachineryWorkflowNotification(
                $dossier,
                CompanyMachineryWorkflowNotification::EVENT_DOCUMENT_REJECTED,
                $document,
                $reason,
            ),
            $dossier instanceof CompanyTooling && $document instanceof CompanyToolingDocument => new CompanyToolingWorkflowNotification(
                $dossier,
                CompanyToolingWorkflowNotification::EVENT_DOCUMENT_REJECTED,
                $document,
                $reason,
            ),
            default => throw new InvalidArgumentException('Le document ne correspond pas au dossier fourni.'),
        };

        $dossier->loadMissing('company.prestataire');
        $provider = $dossier->company->prestataire;

        if ($provider === null) {
            throw new LogicException('Le Prestataire associé au dossier est introuvable.');
        }

        $provider->notify($notification);
    }
}
