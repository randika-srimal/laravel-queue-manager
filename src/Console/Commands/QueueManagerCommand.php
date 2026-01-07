<?php

namespace RandikaSrimal\QueueManager\Console\Commands;

use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class QueueManagerCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'queue:manage {--no-restart : Do not restart workers on failure}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Manage multiple queue workers based on configuration';

    /**
     * Array to store worker processes
     *
     * @var array
     */
    protected $workers = [];

    /**
     * Flag to indicate if shutdown is in progress
     *
     * @var bool
     */
    protected $shuttingDown = false;

    /**
     * Last time memory was checked
     *
     * @var int
     */
    protected $lastMemoryCheck = 0;

    /**
     * Execute the console command.
     */
    public function handle()
    {
        $this->info('🚀 Starting Queue Manager...');
        $this->newLine();

        // Register signal handlers for graceful shutdown
        $this->registerSignalHandlers();

        // Load configuration
        $config = config('queue-manager');
        
        if (empty($config['workers'])) {
            $this->error('No workers configured in config/queue-manager.php');
            return 1;
        }

        // Spawn initial workers
        $this->spawnWorkers($config['workers']);

        // Display worker summary
        $this->displayWorkerSummary();

        // Main monitoring loop
        $this->monitorWorkers($config);

        return 0;
    }

    /**
     * Register signal handlers for graceful shutdown
     */
    protected function registerSignalHandlers()
    {
        if (extension_loaded('pcntl')) {
            pcntl_async_signals(true);

            pcntl_signal(SIGTERM, [$this, 'handleShutdown']);
            pcntl_signal(SIGINT, [$this, 'handleShutdown']);
            pcntl_signal(SIGHUP, [$this, 'handleShutdown']);

            $this->comment('✓ Signal handlers registered (SIGTERM, SIGINT, SIGHUP)');
        } else {
            $this->warn('⚠ PCNTL extension not loaded. Graceful shutdown may not work properly.');
        }
    }

    /**
     * Handle shutdown signal
     */
    public function handleShutdown($signal)
    {
        if ($this->shuttingDown) {
            return;
        }

        $this->shuttingDown = true;
        
        $this->newLine();
        $this->warn('⚠ Shutdown signal received. Terminating workers gracefully...');
        $this->newLine();

        $this->terminateAllWorkers();

        $this->info('✓ All workers terminated. Goodbye!');
        exit(0);
    }

    /**
     * Spawn worker processes based on configuration
     */
    protected function spawnWorkers(array $workersConfig)
    {
        foreach ($workersConfig as $index => $workerConfig) {
            $processes = $workerConfig['processes'] ?? 1;

            for ($i = 0; $i < $processes; $i++) {
                $this->spawnWorker($workerConfig, $index, $i);
            }
        }
    }

    /**
     * Spawn a single worker process
     */
    protected function spawnWorker(array $config, int $configIndex, int $processIndex)
    {
        $command = $this->buildWorkerCommand($config);
        
        $process = Process::fromShellCommandline($command);
        $process->setTimeout(null);
        $process->setIdleTimeout(null);
        $process->start();

        $workerId = "{$configIndex}-{$processIndex}";
        
        $this->workers[$workerId] = [
            'process' => $process,
            'config' => $config,
            'config_index' => $configIndex,
            'process_index' => $processIndex,
            'started_at' => time(),
            'restarted_count' => 0,
        ];

        $this->line("  → Started worker {$workerId}: {$config['connection']}:{$config['queue']} (PID: {$process->getPid()})");
    }

    /**
     * Build the queue:work command for a worker
     */
    protected function buildWorkerCommand(array $config): string
    {
        $php = PHP_BINARY;
        $artisan = base_path('artisan');

        $command = "{$php} {$artisan} queue:work";
        $command .= " {$config['connection']}";
        $command .= " --queue={$config['queue']}";
        $command .= " --memory={$config['memory']}";
        $command .= " --timeout={$config['timeout']}";
        $command .= " --sleep={$config['sleep']}";
        $command .= " --tries={$config['tries']}";

        return $command;
    }

    /**
     * Display summary of spawned workers
     */
    protected function displayWorkerSummary()
    {
        $this->newLine();
        $this->info('✓ All workers started. Total: ' . count($this->workers));
        $this->newLine();
        
        $this->table(
            ['Worker ID', 'Connection', 'Queue', 'Memory Limit', 'PID'],
            collect($this->workers)->map(function ($worker, $id) {
                return [
                    $id,
                    $worker['config']['connection'],
                    $worker['config']['queue'],
                    $worker['config']['memory'] . 'MB',
                    $worker['process']->getPid(),
                ];
            })->toArray()
        );

        $this->newLine();
        $this->comment('Press Ctrl+C to stop all workers gracefully.');
        $this->newLine();
    }

    /**
     * Monitor workers and restart if needed
     */
    protected function monitorWorkers(array $config)
    {
        $memoryCheckInterval = $config['memory_check_interval'] ?? 30;
        $restartDelay = $config['restart_delay'] ?? 2;
        $noRestart = $this->option('no-restart');

        while (!$this->shuttingDown) {
            foreach ($this->workers as $workerId => $worker) {
                $process = $worker['process'];

                // Check if process has terminated
                if (!$process->isRunning()) {
                    $exitCode = $process->getExitCode();
                    
                    $this->warn("Worker {$workerId} terminated (Exit code: {$exitCode})");

                    // Log output if available
                    if ($output = $process->getOutput()) {
                        $this->line("  Output: " . trim($output));
                    }
                    if ($errorOutput = $process->getErrorOutput()) {
                        $this->error("  Error: " . trim($errorOutput));
                    }

                    // Remove the worker
                    unset($this->workers[$workerId]);

                    // Restart if not disabled
                    if (!$noRestart && !$this->shuttingDown) {
                        $this->comment("  → Restarting worker {$workerId} in {$restartDelay}s...");
                        sleep($restartDelay);
                        
                        $this->spawnWorker(
                            $worker['config'],
                            $worker['config_index'],
                            $worker['process_index']
                        );
                        
                        $this->workers[$workerId]['restarted_count'] = ($worker['restarted_count'] ?? 0) + 1;
                    }
                }
            }

            // Check memory usage periodically
            if (time() - $this->lastMemoryCheck >= $memoryCheckInterval) {
                $this->checkWorkerMemory();
                $this->lastMemoryCheck = time();
            }

            // Sleep to avoid excessive CPU usage
            usleep(500000); // 0.5 seconds

            // Handle any pending signals
            if (extension_loaded('pcntl')) {
                pcntl_signal_dispatch();
            }
        }
    }

    /**
     * Check memory usage of workers
     */
    protected function checkWorkerMemory()
    {
        foreach ($this->workers as $workerId => $worker) {
            $process = $worker['process'];
            
            if (!$process->isRunning()) {
                continue;
            }

            $pid = $process->getPid();
            $memoryLimit = $worker['config']['memory'];

            // Get memory usage in MB using ps command
            $memoryUsage = $this->getProcessMemoryUsage($pid);

            if ($memoryUsage !== null && $memoryUsage >= $memoryLimit) {
                $this->warn("Worker {$workerId} exceeded memory limit ({$memoryUsage}MB / {$memoryLimit}MB). Restarting...");
                
                // Stop the process
                $process->stop(3, SIGTERM);
                
                // It will be restarted in the main monitoring loop
            }
        }
    }

    /**
     * Get memory usage of a process in MB
     */
    protected function getProcessMemoryUsage(int $pid): ?float
    {
        try {
            // Use ps command to get RSS (Resident Set Size) in KB
            $output = shell_exec("ps -o rss= -p {$pid}");
            
            if ($output === null || trim($output) === '') {
                return null;
            }

            $rssKb = (int) trim($output);
            return round($rssKb / 1024, 2); // Convert to MB
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Terminate all worker processes
     */
    protected function terminateAllWorkers()
    {
        $timeout = 10; // Maximum wait time in seconds
        $startTime = time();

        foreach ($this->workers as $workerId => $worker) {
            $process = $worker['process'];
            
            if ($process->isRunning()) {
                $this->line("  → Stopping worker {$workerId} (PID: {$process->getPid()})...");
                $process->stop(3, SIGTERM);
            }
        }

        // Wait for all processes to terminate
        while (!empty($this->workers) && (time() - $startTime) < $timeout) {
            foreach ($this->workers as $workerId => $worker) {
                if (!$worker['process']->isRunning()) {
                    $this->comment("  ✓ Worker {$workerId} stopped");
                    unset($this->workers[$workerId]);
                }
            }
            
            if (!empty($this->workers)) {
                usleep(200000); // 0.2 seconds
            }
        }

        // Force kill any remaining processes
        foreach ($this->workers as $workerId => $worker) {
            if ($worker['process']->isRunning()) {
                $this->warn("  ⚠ Force killing worker {$workerId}");
                $worker['process']->stop(0, SIGKILL);
            }
        }

        $this->workers = [];
    }
}
