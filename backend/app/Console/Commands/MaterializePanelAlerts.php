<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PanelAlerts\PanelAlertMaterializer;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('panel-alerts:materialize')]
#[Description('Re-materialize recurring panel alerts whose cron schedule is due')]
class MaterializePanelAlerts extends Command
{
    public function handle(PanelAlertMaterializer $materializer): int
    {
        ['materialized' => $materialized, 'failed' => $failed] = $materializer->run();

        $this->info("Re-materialized {$materialized} recurring panel alert(s).");

        if ($failed > 0) {
            $this->error("{$failed} recurring panel alert(s) could not be processed.");

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
