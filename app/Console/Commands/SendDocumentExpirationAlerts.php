<?php

namespace App\Console\Commands;

use App\Services\DocumentExpirationEmailService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('app:send-document-expiration-alerts')]
#[Description('Send document expiration alerts due in seven days')]
class SendDocumentExpirationAlerts extends Command
{
    public function handle(DocumentExpirationEmailService $service): int
    {
        $sent = $service->sendDueAlerts();

        $this->info("{$sent} alerte(s) d'expiration envoyée(s).");

        return self::SUCCESS;
    }
}
