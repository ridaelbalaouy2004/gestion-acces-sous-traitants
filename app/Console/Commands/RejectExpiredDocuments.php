<?php

namespace App\Console\Commands;

use App\Services\DocumentExpirationRejectionService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:reject-expired-documents')]
#[Description('Reject documents whose current version has expired')]
class RejectExpiredDocuments extends Command
{
    public function handle(DocumentExpirationRejectionService $rejectionService): int
    {
        $rejectedCount = $rejectionService->rejectExpiredDocuments();

        $this->info("{$rejectedCount} document(s) expiré(s) rejeté(s).");

        return self::SUCCESS;
    }
}
