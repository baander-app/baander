<?php

declare(strict_types=1);

namespace Baander\DevQualification\Tests;

use Baander\DevQualification\Fixtures\Media\SpokenAudioSamples;
use Baander\Process\Execution\EngineExecutor;
use Baander\Process\Execution\ExecutionContext;
use Baander\Process\Execution\ProcessSpec;
use Baander\Process\Execution\RunningProcess;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class SpokenAudioSamplesTest extends TestCase
{
    /** The server notes who asks and answers every address with the same bytes. */
    private const string SERVER = '<?php file_put_contents(__DIR__ . "/agents", $_SERVER["HTTP_USER_AGENT"] . "\n", FILE_APPEND); echo "sound";';

    private string $folder;
    private string $address;
    private EngineExecutor $executor;
    private RunningProcess $server;

    protected function setUp(): void
    {
        $this->folder = sys_get_temp_dir() . '/baander-spoken-audio-' . bin2hex(random_bytes(8));
        mkdir($this->folder, 0700);
        file_put_contents($this->folder . '/server.php', self::SERVER);
        $reservation = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($reservation);
        $this->address = (string) stream_socket_get_name($reservation, false);
        fclose($reservation);
        $this->executor = new EngineExecutor(new ExecutionContext(getenv()));
        $this->server = $this->executor->start(new ProcessSpec(argv: [PHP_BINARY, '-S', $this->address, 'server.php'], cwd: $this->folder, processGroup: true));
        $deadline = microtime(true) + 5;
        while (($socket = @stream_socket_client('tcp://' . $this->address, timeout: 0.05)) === false && microtime(true) < $deadline) {
            usleep(10_000);
        }
        self::assertIsResource($socket, 'The server did not start.');
        fclose($socket);
    }

    protected function tearDown(): void
    {
        $this->executor->stop($this->server);
        foreach (['agents', 'server.php', 'Book/chapter.mp3', 'Book/chapter.mp3.part'] as $name) {
            @unlink($this->folder . '/' . $name);
        }
        @rmdir($this->folder . '/Book');
        rmdir($this->folder);
    }

    #[RequiresPhpExtension('curl')]
    public function testDownloadsOnlyWhatIsMissingAndNamesNobody(): void
    {
        $path = $this->folder . '/Book/chapter.mp3';

        self::assertNull(SpokenAudioSamples::fetch($this->sample('sound'), $path));
        self::assertNull(SpokenAudioSamples::fetch($this->sample('sound'), $path));

        self::assertStringEqualsFile($path, 'sound');
        self::assertStringEqualsFile($this->folder . '/agents', "baander-samples\n");
    }

    #[RequiresPhpExtension('curl')]
    public function testKeepsNoFileWhoseChecksumDiffers(): void
    {
        $problem = SpokenAudioSamples::fetch($this->sample('other'), $this->folder . '/Book/chapter.mp3');

        self::assertSame('the checksum differs from the list', $problem);
        self::assertSame([], glob($this->folder . '/Book/*'));
    }

    public function testTheListHoldsTheLayoutsThatAScanHasToRead(): void
    {
        $files = SpokenAudioSamples::files();
        $folders = array_map(dirname(...), array_keys($files));

        self::assertLessThan(3_000_000_000, array_column($files, 'size') |> array_sum(...));
        foreach ($files as $path => $file) {
            self::assertMatchesRegularExpression('/^(CC0|CC BY-SA|Public domain)/', $file['licence'], $path);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $file['sha256'], $path);
            self::assertStringStartsWith('https://', $file['address'], $path);
        }
        self::assertContains('Audiobooks/H. G. Wells/The Time Machine {Mark F. Smith}', $folders);
        self::assertContains('Audiobooks/H. G. Wells/The Time Machine {Mark Nelson}', $folders);
        self::assertContains('Audiobooks/L. Frank Baum/Oz/2 - The Marvelous Land of Oz', $folders);
        self::assertContains('Audiobooks/Charles Dickens/A Christmas Carol/CD2', $folders);
        self::assertArrayHasKey('Audiobooks/Edgar Allan Poe/The Raven.mp3', $files);
    }

    /** @return array{address: string, size: int, sha256: string} */
    private function sample(string $expected): array
    {
        return ['address' => 'http://' . $this->address . '/chapter.mp3', 'size' => strlen($expected), 'sha256' => hash('sha256', $expected)];
    }
}
