<?php

declare(strict_types=1);

namespace App\Transcode\Application\Port\Intro;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use RuntimeException;

#[Exclude]
final class AudioFingerprintExtractionException extends RuntimeException {}
