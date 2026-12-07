<?php

namespace App\Services;

use App\DocumentExpirationPolicy;
use App\Models\CompanyDocument;
use App\Models\CompanyDocumentVersion;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyEmployeeDocumentVersion;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyMachineryDocumentVersion;
use App\Models\CompanyToolingDocument;
use App\Models\CompanyToolingDocumentVersion;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class UpdateDocumentVersionDates
{
    public function updateDates(
        CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument $document,
        CompanyDocumentVersion|CompanyEmployeeDocumentVersion|CompanyMachineryDocumentVersion|CompanyToolingDocumentVersion $version,
        User $actor,
        array $attributes,
    ): bool {
        return DB::transaction(function () use ($document, $version, $actor, $attributes): bool {
            $lockedDocument = $document->newQuery()
                ->whereKey($document->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $lockedVersion = $lockedDocument->versions()
                ->whereKey($version->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $versionDates = [];

            if (array_key_exists('issued_at', $attributes)) {
                $versionDates['issued_at'] = $attributes['issued_at'];
            }

            if (
                array_key_exists('expires_at', $attributes)
                && DocumentExpirationPolicy::requiresExpirationDate($lockedDocument::class, $lockedDocument->type)
            ) {
                $versionDates['expires_at'] = $attributes['expires_at'];
            }

            if ($versionDates === []) {
                return false;
            }

            $previousDates = [
                'issued_at' => $this->dateString($lockedVersion->issued_at),
                'expires_at' => $this->dateString($lockedVersion->expires_at),
            ];

            $lockedVersion->fill($versionDates);

            if (! $lockedVersion->isDirty(['issued_at', 'expires_at'])) {
                return false;
            }

            $lockedVersion->save();

            $newDates = [
                'issued_at' => $this->dateString($lockedVersion->issued_at),
                'expires_at' => $this->dateString($lockedVersion->expires_at),
            ];
            $modifiedAt = now();

            $this->createHistoryEntry(
                $lockedDocument,
                $lockedVersion,
                $actor,
                $previousDates,
                $newDates,
                $modifiedAt,
            );

            return true;
        });
    }

    private function dateString(mixed $date): ?string
    {
        return $date instanceof Carbon ? $date->toDateString() : null;
    }

    /**
     * @param  array{issued_at: string|null, expires_at: string|null}  $previousDates
     * @param  array{issued_at: string|null, expires_at: string|null}  $newDates
     */
    private function createHistoryEntry(
        CompanyDocument|CompanyEmployeeDocument|CompanyMachineryDocument|CompanyToolingDocument $document,
        Model $version,
        User $actor,
        array $previousDates,
        array $newDates,
        Carbon $modifiedAt,
    ): void {
        $metadata = [
            'document_version_id' => $version->getKey(),
            'version' => $version->getAttribute('version'),
            'issued_at_before' => $previousDates['issued_at'],
            'issued_at_after' => $newDates['issued_at'],
            'expires_at_before' => $previousDates['expires_at'],
            'expires_at_after' => $newDates['expires_at'],
            'user_id' => $actor->getKey(),
            'modified_at' => $modifiedAt->toIso8601String(),
        ];
        $formatDate = static fn (?string $date): string => $date === null
            ? '—'
            : Carbon::parse($date)->format('d/m/Y');
        $reason = sprintf(
            'Dates de la version %s modifiées (émission : %s → %s ; expiration : %s → %s).',
            $version->getAttribute('version'),
            $formatDate($previousDates['issued_at']),
            $formatDate($newDates['issued_at']),
            $formatDate($previousDates['expires_at']),
            $formatDate($newDates['expires_at']),
        );
        $historyAttributes = [
            'user_id' => $actor->getKey(),
            'action' => 'document_version_dates_updated',
            'reason' => $reason,
            'metadata' => $metadata,
        ];

        if ($document instanceof CompanyDocument) {
            $document->company->reviewHistory()->create([
                ...$historyAttributes,
                'company_document_id' => $document->getKey(),
            ]);

            return;
        }

        if ($document instanceof CompanyEmployeeDocument) {
            $document->employee->history()->create([
                ...$historyAttributes,
                'company_employee_document_id' => $document->getKey(),
            ]);

            return;
        }

        if ($document instanceof CompanyMachineryDocument) {
            $document->machinery->history()->create([
                ...$historyAttributes,
                'company_machinery_document_id' => $document->getKey(),
            ]);

            return;
        }

        $document->tooling->history()->create([
            ...$historyAttributes,
            'company_tooling_document_id' => $document->getKey(),
        ]);
    }
}
