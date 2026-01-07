<?php

namespace RandikaSrimal\QueueManager;

use Illuminate\Support\ServiceProvider;
use RandikaSrimal\QueueManager\Console\Commands\QueueManagerCommand;

class QueueManagerServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     */
    public function register(): void
    {
        // Merge package config with application config
        $this->mergeConfigFrom(
            __DIR__.'/../config/queue-manager.php',
            'queue-manager'
        );
    }

    /**
     * Bootstrap services.
     */
    public function boot(): void
    {
        // Register the command
        if ($this->app->runningInConsole()) {
            $this->commands([
                QueueManagerCommand::class,
            ]);

            // Publish config file
            $this->publishes([
                __DIR__.'/../config/queue-manager.php' => config_path('queue-manager.php'),
            ], 'queue-manager-config');
        }
    }
}
