<?php

namespace InformaticadosLago\CensoVias;

use Illuminate\Support\ServiceProvider;
use InformaticadosLago\CensoVias\Commands\ImportCensoViasCommand;

class CensoViasServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/censo-vias.php', 'censo-vias');
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                ImportCensoViasCommand::class,
            ]);

            $this->publishes([
                __DIR__ . '/../config/censo-vias.php' => config_path('censo-vias.php'),
            ], 'censo-vias-config');
        }
    }
}
