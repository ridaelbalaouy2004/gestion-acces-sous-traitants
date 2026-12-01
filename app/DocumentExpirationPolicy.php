<?php

namespace App;

use App\Models\CompanyDocument;
use App\Models\CompanyEmployeeDocument;
use App\Models\CompanyMachineryDocument;
use App\Models\CompanyToolingDocument;

final class DocumentExpirationPolicy
{
    public static function requiresExpirationDate(string $documentClass, string $type): bool
    {
        // Keep legacy or custom document types outside the current lists on their existing behavior.
        return match ($documentClass) {
            CompanyDocument::class => in_array($type, [
                CompanyDocument::TYPE_ASSURANCE_AT,
                CompanyDocument::TYPE_ASSURANCE_RC,
                CompanyDocument::TYPE_PREVENTION_PLAN,
            ], true) || ! in_array($type, CompanyDocument::allTypes(), true),
            CompanyEmployeeDocument::class => in_array($type, [
                CompanyEmployeeDocument::TYPE_CIN,
                CompanyEmployeeDocument::TYPE_PHYSICAL_FITNESS,
                CompanyEmployeeDocument::TYPE_ANTHROPOMETRIC_SHEET,
                CompanyEmployeeDocument::TYPE_PERMIT,
                CompanyEmployeeDocument::TYPE_NOMINATIVE_AT,
                CompanyEmployeeDocument::TYPE_HABILITATIONS,
            ], true) || ! in_array($type, CompanyEmployeeDocument::allTypes(), true),
            CompanyMachineryDocument::class => in_array($type, [
                CompanyMachineryDocument::TYPE_INSURANCE,
                CompanyMachineryDocument::TYPE_TECHNICAL_INSPECTION,
                CompanyMachineryDocument::TYPE_REGULATORY_CERTIFICATE,
            ], true) || ! in_array($type, CompanyMachineryDocument::allTypes(), true),
            CompanyToolingDocument::class => $type === CompanyToolingDocument::TYPE_INSPECTION_CERTIFICATE
                || ! in_array($type, CompanyToolingDocument::standardTypes(), true),
            default => false,
        };
    }
}
