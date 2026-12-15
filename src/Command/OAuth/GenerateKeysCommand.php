<?php

declare(strict_types=1);

namespace App\Command\OAuth;

use App\Shared\Interface\Console\TerminalText;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(
    name: 'app:oauth:generate-keys',
    description: 'Create the access token signing key of the configured mode: an HMAC secret or an RSA key pair.',
)]
final class GenerateKeysCommand extends Command
{
    /**
     * @param string $accessTokenSigning The configured OAUTH_ACCESS_TOKEN_SIGNING, which decides the files to create
     */
    public function __construct(
        #[Autowire(param: 'auth.access_token.signing')]
        private readonly string $accessTokenSigning,
        #[Autowire(param: 'auth.access_token.secret_path')]
        private readonly string $accessTokenSecretPath,
        private readonly string $oauthKeysPrivateKeyPath,
        private readonly string $oauthKeysPublicKeyPath,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setHelp('Create the key the configured access token signing mode (OAUTH_ACCESS_TOKEN_SIGNING) reads: an HMAC secret of 256 bits in hmac mode, an RSA key pair in rsa mode. An existing file is never replaced; replace a key with app:auth:rotate-secrets.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $paths = match ($this->accessTokenSigning) {
            'hmac' => [$this->accessTokenSecretPath],
            'rsa' => [$this->oauthKeysPrivateKeyPath, $this->oauthKeysPublicKeyPath],
            default => null,
        };
        if ($paths === null) {
            $io->error(sprintf('OAUTH_ACCESS_TOKEN_SIGNING must be "hmac" or "rsa", got "%s".', $this->accessTokenSigning));

            return Command::FAILURE;
        }

        /** @var array<string, array{stream: resource|null, dev: int, ino: int}> $created */
        $created = [];
        $complete = false;
        try {
            foreach ($paths as $path) {
                if ($path === '' || str_contains($path, '://')) {
                    throw new \RuntimeException('OAuth key targets must be local file paths.');
                }
                clearstatcache(true, $path);
                if (file_exists($path) || is_link($path)) {
                    throw new \RuntimeException(sprintf('Key target already exists: %s. Use app:auth:rotate-secrets to replace existing keys.', $path));
                }
                $directory = dirname($path);
                for ($parent = $directory; ; $parent = dirname($parent)) {
                    if (is_link($parent)) {
                        throw new \RuntimeException(sprintf('Key directory must not contain symlinks: %s', $parent));
                    }
                    if (dirname($parent) === $parent) {
                        break;
                    }
                }
            }
            foreach ($paths as $index => $path) {
                $directory = dirname($path);
                if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
                    throw new \RuntimeException(sprintf('Failed to create directory: %s', $directory));
                }
                $canonicalDirectory = realpath($directory);
                if ($canonicalDirectory === false) {
                    throw new \RuntimeException(sprintf('Failed to resolve key directory: %s', $directory));
                }
                $paths[$index] = $canonicalDirectory . DIRECTORY_SEPARATOR . basename($path);
            }
            if (count($paths) === 2 && $paths[0] === $paths[1]) {
                throw new \RuntimeException('Private and public key targets must be different paths.');
            }

            if ($this->accessTokenSigning === 'hmac') {
                // 256 random bits as 64 hexadecimal digits: the access token secret floor, met by its first rule.
                $contents = [bin2hex(random_bytes(32)) . "\n"];
            } else {
                $io->text('Generating RSA key pair...');
                $contents = $this->rsaKeyPair();
            }

            foreach (array_combine($paths, $contents) as $path => $pem) {
                // Exclusive creation also protects against targets appearing after the preflight check.
                $previousUmask = umask(0077);
                try {
                    $stream = @fopen($path, 'x+b');
                } finally {
                    umask($previousUmask);
                }
                if ($stream === false) {
                    throw new \RuntimeException(sprintf('Failed to exclusively create key file: %s. Use app:auth:rotate-secrets for existing keys.', $path));
                }
                $stat = fstat($stream);
                if ($stat === false) {
                    // Without descriptor metadata, safe ownership checks are unavailable.
                    // Leave the empty file for operator inspection rather than unlink a replacement.
                    fclose($stream);
                    throw new \RuntimeException(sprintf('Failed to inspect created key file: %s', $path));
                }
                $created[$path] = ['stream' => $stream, 'dev' => $stat['dev'], 'ino' => $stat['ino']];
                $stat = fstat($stream);
                if ($stat === false || ($stat['mode'] & 0777) !== 0600
                    || @fwrite($stream, $pem) !== strlen($pem) || !@fflush($stream) || !@fsync($stream)
                ) {
                    throw new \RuntimeException(sprintf('Failed to securely write key file: %s', $path));
                }
            }
            foreach ($created as $path => $file) {
                clearstatcache(true, $path);
                $stat = @lstat($path);
                if ($stat === false || $stat['dev'] !== $file['dev'] || $stat['ino'] !== $file['ino']) {
                    throw new \RuntimeException(sprintf('Key file was replaced during initialization: %s', $path));
                }
            }
            foreach ($created as $path => $file) {
                $closed = fclose($file['stream']);
                $created[$path]['stream'] = null;
                if (!$closed) {
                    throw new \RuntimeException(sprintf('Failed to close key file: %s', $path));
                }
            }
            $complete = true;
        } catch (\Throwable $exception) {
            $io->error(TerminalText::clean($exception->getMessage()));

            return Command::FAILURE;
        } finally {
            foreach ($created as $path => $file) {
                if (!$complete) {
                    clearstatcache(true, $path);
                    $stat = @lstat($path);
                    if ($stat !== false && $stat['dev'] === $file['dev'] && $stat['ino'] === $file['ino']) {
                        if (!@unlink($path)) {
                            $io->error(sprintf('Failed to remove incomplete key file: %s', $path));
                        }
                    }
                }
                if (is_resource($file['stream'])) {
                    fclose($file['stream']);
                }
            }
        }

        $io->success($this->accessTokenSigning === 'hmac'
            ? sprintf('Access token secret created: %s', $this->accessTokenSecretPath)
            : sprintf('Keys generated: %s and %s', $this->oauthKeysPrivateKeyPath, $this->oauthKeysPublicKeyPath));

        return Command::SUCCESS;
    }

    /**
     * A new RSA-2048 key pair as PEM text, private key first, checked by one signature
     * before either file is written.
     *
     * @return array{string, string}
     */
    private function rsaKeyPair(): array
    {
        $privateKey = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        if ($privateKey === false || !openssl_pkey_export($privateKey, $privatePem)) {
            throw new \RuntimeException('Failed to generate or export private key.');
        }
        $publicKeyDetails = openssl_pkey_get_details($privateKey);
        if ($publicKeyDetails === false) {
            throw new \RuntimeException('Failed to extract public key.');
        }
        $publicPem = $publicKeyDetails['key'];
        $exportedPrivate = openssl_pkey_get_private($privatePem);
        $exportedPublic = openssl_pkey_get_public($publicPem);
        if ($exportedPrivate === false || $exportedPublic === false
            || !openssl_sign('OAuth initialization key pair', $signature, $exportedPrivate, OPENSSL_ALGO_SHA256)
            || openssl_verify('OAuth initialization key pair', $signature, $exportedPublic, OPENSSL_ALGO_SHA256) !== 1
        ) {
            throw new \RuntimeException('Failed to validate generated key pair.');
        }

        return [$privatePem, $publicPem];
    }
}
