<?php

namespace App\Console\Commands;

use App\Models\MaterialRequisition;
use App\Services\Logistics\FleetTransportStatusService;
use Illuminate\Console\Command;

class SyncFleetTransportStatusCommand extends Command
{
    protected $signature = 'fleet:sync-transport-status';

    protected $description = 'Poll Logistics 2 transport status every 2 minutes for issued Hospital Fleet requisitions.';

    public function handle(FleetTransportStatusService $service): int
    {
        if (blank(config('services.fleet.transport_status_api_key'))) {
            $this->line('Fleet transport status API key is not configured; skipping sync.');

            return self::SUCCESS;
        }

        $requisitions = MaterialRequisition::query()
            ->where('delivery_method', 'fleet')
            ->where('status', 'issued')
            ->whereNull('acknowledged_at')
            ->orderBy('issued_at')
            ->limit(50)
            ->get();

        $synced = 0;
        $skipped = 0;

        foreach ($requisitions as $requisition) {
            $result = $service->fetch($requisition);
            if ($result['available']) {
                $synced++;
            } else {
                $skipped++;
                if ($result['state'] === 'rate_limited') {
                    break;
                }
            }
        }

        $this->info("Synced {$synced} Fleet delivery transport status(es); {$skipped} pending/unavailable.");

        return self::SUCCESS;
    }
}
