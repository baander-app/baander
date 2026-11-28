<?php

declare(strict_types=1);

namespace App\Catalog\Application\Intro;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use RuntimeException;

#[Exclude]
final class IntroAudioExtractionException extends RuntimeException {}
