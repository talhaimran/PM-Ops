<?php

namespace App\Console\Commands;

use App\Services\WebhookService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

#[Signature('webhooks:purge-deliveries')]
#[Description('Delete webhook deliveries older than 30 days (7-R12)')]
class PurgeWebhookDeliveries extends Command
{
    public function handle(WebhookService $webhooks): int
    {
        $count = $webhooks->purge();
        $this->info("Purged {$count} webhook ".Str::plural('delivery', $count).'.');

        return self::SUCCESS;
    }
}
