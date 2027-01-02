<?php

declare(strict_types=1);

// Loaded before the media job: this process has submitted a native command and not released it.
use App\Shared\Infrastructure\Worker\NativeExecutionClient;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

(new ReflectionProperty(NativeExecutionClient::class, 'open'))->setValue(null, ['media-page-0:1:1' => true]);
