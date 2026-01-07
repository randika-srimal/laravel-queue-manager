<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Queue Manager Workers Configuration
    |--------------------------------------------------------------------------
    |
    | Here you may configure the worker processes that should be started
    | when running the queue:manage command. Each worker will be spawned
    | as a separate process.
    |
    */

    'workers' => [
        [
            'connection' => 'database',
            'queue' => 'default',
            'processes' => 3,
            'memory' => 128,  // Maximum memory in MB before restart
            'timeout' => 60,  // Maximum execution time per job in seconds
            'sleep' => 3,     // Seconds to sleep when no jobs available
            'tries' => 3,     // Number of times to attempt a job
        ],
        [
            'connection' => 'database',
            'queue' => 'emails',
            'processes' => 2,
            'memory' => 128,
            'timeout' => 120,
            'sleep' => 3,
            'tries' => 2,
        ],
        [
            'connection' => 'redis',
            'queue' => 'high-priority,default',
            'processes' => 5,
            'memory' => 256,
            'timeout' => 60,
            'sleep' => 1,
            'tries' => 3,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Memory Check Interval
    |--------------------------------------------------------------------------
    |
    | How often (in seconds) to check worker memory usage
    |
    */

    'memory_check_interval' => 30,

    /*
    |--------------------------------------------------------------------------
    | Restart Delay
    |--------------------------------------------------------------------------
    |
    | Delay in seconds before restarting a terminated worker
    |
    */

    'restart_delay' => 2,

];
