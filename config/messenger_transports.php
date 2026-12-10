<?php

declare(strict_types=1);

// Plain data, read by config/packages/messenger.php and, without the kernel, by the worker
// supervisor (bin/worker-supervisor.php) and the autoscaler (bin/worker-autoscaler.php).
return [
    // The worker units consume exactly these receivers, in this order.
    'receivers' => ['async', 'scheduler'],
    // Options shared by both Redis stream transports; the kernel adds the consumer name.
    'redis' => [
        'group' => 'baander',
        'delete_after_ack' => true,
        // MAXLEN trims unread and pending deliveries. Retain accepted work until ack.
        'stream_max_entries' => 0,
        'redeliver_timeout' => 3600,
        'claim_interval' => 60000,
    ],
];
