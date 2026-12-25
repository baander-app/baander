<?php

declare(strict_types=1);

namespace SwooleBundle\SwooleBundle\Server\RequestHandler;

use Assert\AssertionFailedException;
use RuntimeException;
use Swoole\Http\Request;
use Swoole\Http\Response;
use SwooleBundle\SwooleBundle\Server\HttpServerConfiguration;
use SwooleBundle\SwooleBundle\Server\Runtime\Bootable;
use Symfony\Component\HttpFoundation\AcceptHeader;

/**
 * Advanced static files server simplifies serving static content directly by swoole server.
 *
 * Code mostly ported from `zendframework/zend-expressive-swoole` package.
 *
 * @see https://github.com/zendframework/zend-expressive-swoole/blob/8b33edb50732961cce9e980c10a5948636b98e4e/src/RequestHandlerSwooleRunner.php
 */
final class AdvancedStaticFilesServer implements RequestHandler, Bootable
{
    private const string MIME_TYPE_APPLICATION_OCTET_STREAM = 'application/octet-stream';

    /** Every file under this public subdirectory carries a content hash in its name. */
    private const string FINGERPRINTED_DIRECTORY = 'assets';

    private const string IMMUTABLE_CACHE_CONTROL = 'public, max-age=31536000, immutable';

    /** The encodings the web build stores beside a fingerprinted file, the smallest first, by their suffix. */
    private const array STORED_ENCODINGS = ['.br' => 'br', '.gz' => 'gzip'];

    /**
     * Default static file extensions supported.
     *
     * @see https://developer.mozilla.org/en-US/docs/Web/HTTP/Basics_of_HTTP/MIME_types/Complete_list_of_MIME_types
     */
    private const array FILE_EXTENSION_MIME_TYPE_DEFAULT_MAP = [
        // fallback for other file types
        '*' => self::MIME_TYPE_APPLICATION_OCTET_STREAM,
        // default list
        '7z' => 'application/x-7z-compressed',
        'aac' => 'audio/aac',
        'arc' => self::MIME_TYPE_APPLICATION_OCTET_STREAM,
        'avi' => 'video/x-msvideo',
        'azw' => 'application/vnd.amazon.ebook',
        'bin' => self::MIME_TYPE_APPLICATION_OCTET_STREAM,
        'bmp' => 'image/bmp',
        'bz' => 'application/x-bzip',
        'bz2' => 'application/x-bzip2',
        'css' => 'text/css',
        'csv' => 'text/csv',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'eot' => 'application/vnd.ms-fontobject',
        'epub' => 'application/epub+zip',
        'es' => 'application/ecmascript',
        'gif' => 'image/gif',
        'htm' => 'text/html',
        'html' => 'text/html',
        'ico' => 'image/x-icon',
        'jpeg' => 'image/jpg',
        'jpg' => 'image/jpg',
        'js' => 'text/javascript',
        'json' => 'application/json',
        'mp4' => 'video/mp4',
        'mpeg' => 'video/mpeg',
        'odp' => 'application/vnd.oasis.opendocument.presentation',
        'ods' => 'application/vnd.oasis.opendocument.spreadsheet',
        'odt' => 'application/vnd.oasis.opendocument.text',
        'oga' => 'audio/ogg',
        'ogv' => 'video/ogg',
        'ogx' => 'application/ogg',
        'otf' => 'font/otf',
        'pdf' => 'application/pdf',
        'png' => 'image/png',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'rar' => 'application/x-rar-compressed',
        'rtf' => 'application/rtf',
        'svg' => 'image/svg+xml',
        'swf' => 'application/x-shockwave-flash',
        'tar' => 'application/x-tar',
        'tif' => 'image/tiff',
        'tiff' => 'image/tiff',
        'ts' => 'application/typescript',
        'ttf' => 'font/ttf',
        'txt' => 'text/plain',
        'wav' => 'audio/wav',
        'weba' => 'audio/webm',
        'webm' => 'video/webm',
        'webp' => 'image/webp',
        'woff' => 'font/woff',
        'woff2' => 'font/woff2',
        'xhtml' => 'application/xhtml+xml',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'xml' => 'application/xml',
        'xul' => 'application/vnd.mozilla.xul+xml',
        'zip' => 'application/zip',
    ];

    private string $publicDir;

    /**
     * @var array<string, string>
     */
    private array $fileExtensionMimeTypeMap;

    /**
     * @param array<string, string> $customMimeTypes
     */
    public function __construct(
        private readonly RequestHandler $decorated,
        private readonly HttpServerConfiguration $configuration,
        array $customMimeTypes = [],
    ) {
        $this->fileExtensionMimeTypeMap = array_merge(self::FILE_EXTENSION_MIME_TYPE_DEFAULT_MAP, $customMimeTypes);
    }

    /**
     * {@inheritDoc}
     *
     * @throws AssertionFailedException
     */
    public function boot(array $runtimeConfiguration = []): void
    {
        if (!$this->configuration->hasPublicDir()) {
            throw new RuntimeException(
                'AdvancedStaticFilesHandler requires setting "public_dir", which is unavailable. '
                . 'Either disable driver or fill "public_dir" setting.',
            );
        }

        $publicDir = realpath($this->configuration->getPublicDir());
        if ($publicDir === false || !is_dir($publicDir)) {
            throw new RuntimeException('The static public directory must exist.');
        }
        $this->publicDir = $publicDir;
    }

    public function handle(Request $request, Response $response): void
    {
        if ($request->server['request_method'] === 'GET') {
            $uri = $request->server['request_uri'];
            $path = $this->publicDir . $uri;
            $resolved = realpath($path);
            $root = rtrim($this->publicDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if ($resolved !== false
                && str_starts_with($resolved, $root)
                && self::isAsset($uri)
                && self::isAsset(substr($resolved, strlen($root)))
                && is_file($resolved)) {
                $response->header('Content-Type', $this->mimeType($resolved));
                // Static files bypass the kernel's response listeners, so they set these here.
                $response->header('X-Content-Type-Options', 'nosniff');
                $response->header('X-Frame-Options', 'DENY');
                if (str_starts_with($resolved, $root . self::FINGERPRINTED_DIRECTORY . DIRECTORY_SEPARATOR)) {
                    $response->header('Cache-Control', self::IMMUTABLE_CACHE_CONTROL);
                    $resolved = self::storedVariant($resolved, $request, $response);
                }
                $response->sendfile($resolved);

                return;
            }
        }

        $this->decorated->handle($request, $response);
    }

    /**
     * A dot-prefixed segment is a dotfile, build metadata such as `.vite/manifest.json`, or a
     * `..` step, and a PHP file is the front controller's source; none of them is an asset.
     * `.well-known` is the one public dot directory (RFC 8615). Checked on the requested path
     * and on the resolved one, so neither a `..` step nor a link reaches a refused file.
     */
    private static function isAsset(string $path): bool
    {
        $segments = explode('/', $path);

        return !array_any($segments, static fn(string $segment): bool => str_starts_with($segment, '.') && $segment !== '.well-known')
            && pathinfo($path, PATHINFO_EXTENSION) |> strtolower(...) !== 'php';
    }

    /**
     * The smallest stored variant of the file that the client accepts, or the file itself. The name of
     * a fingerprinted file changes with its content, so a variant beside it is never out of date.
     */
    private static function storedVariant(string $file, Request $request, Response $response): string
    {
        $stored = array_filter(
            self::STORED_ENCODINGS,
            static fn(string $suffix): bool => realpath($file . $suffix) === $file . $suffix,
            ARRAY_FILTER_USE_KEY,
        );
        if ($stored === []) {
            return $file;
        }

        $response->header('Vary', 'Accept-Encoding');
        $accepted = AcceptHeader::fromString($request->header['accept-encoding'] ?? '');
        $suffix = array_find_key($stored, static fn(string $encoding): bool => ($accepted->get($encoding)?->getQuality() ?? 0.0) > 0.0);
        if ($suffix === null) {
            return $file;
        }

        $response->header('Content-Encoding', $stored[$suffix]);

        return $file . $suffix;
    }

    private function mimeType(string $file): string
    {
        $extension = pathinfo($file, PATHINFO_EXTENSION);

        // eg. "file.js.map"
        if ($extension === 'map') {
            $extension = pathinfo(pathinfo($file, PATHINFO_FILENAME), PATHINFO_EXTENSION);
        }

        return $this->fileExtensionMimeTypeMap[$extension] ?? $this->fileExtensionMimeTypeMap['*'];
    }
}
