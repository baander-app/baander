<?php

declare(strict_types=1);

// PHPStan Symfony extension console application loader
// Returns the Console Application for Symfony service container analysis

use App\Kernel;
use Baander\Core\EnvironmentVariable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Dotenv\Dotenv;

require __DIR__ . '/../vendor/autoload.php';

new Dotenv()->bootEnv(__DIR__ . '/../.env');

// Analysis only builds the container, but some services refuse to be built from the values of a
// checkout or an image. Their values are replaced after bootEnv, which would otherwise restore those of .env.
//
// A service that creates its storage directory fails on a host checkout, where the .env path names a
// directory inside the container, so the path moves below the system temp directory.
$conversions = (string) ($_SERVER[EnvironmentVariable::CONVERT_STORAGE_PATH] ?? '');
if (!is_dir($conversions) && !@mkdir($conversions, 0775, true) && !is_dir($conversions)) {
    $_SERVER[EnvironmentVariable::CONVERT_STORAGE_PATH] = $_ENV[EnvironmentVariable::CONVERT_STORAGE_PATH] = sys_get_temp_dir() . '/baander-phpstan/conversions';
}

// The CI image has the .env of a fresh installation, whose TOTP key is still empty, and the cipher checks its length.
if ('' === (string) ($_SERVER[EnvironmentVariable::AUTH_TOTP_ENCRYPTION_KEY] ?? '')) {
    $_SERVER[EnvironmentVariable::AUTH_TOTP_ENCRYPTION_KEY] = $_ENV[EnvironmentVariable::AUTH_TOTP_ENCRYPTION_KEY] = base64_encode(str_repeat("\0", 32));
}

$kernel = new Kernel('dev', true);

return new Application($kernel);
