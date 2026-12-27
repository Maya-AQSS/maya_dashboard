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
        $count = $materializer->run();

        $this->info("Re-materialized {$count} recurring panel alert(s).");

        return self::SUCCESS;
    }
}
