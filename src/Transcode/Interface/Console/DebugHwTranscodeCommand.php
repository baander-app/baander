<?php

declare(strict_types=1);

namespace App\Transcode\Interface\Console;

use App\Shared\Interface\Console\TerminalText;
use App\Transcode\Application\Port\HardwareTranscodeDiagnosticsInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Displays the last worker-published hardware transcoding observation.
 *
 * Displays the diagnostic report with the encoder's largest frame, hwaccel flags, decoder
 * flags, and sample FFmpeg commands for each quality tier. It never probes hardware in this
 * process.
 *
 * Usage: php bin/console debug:hw-transcode
 */
#[AsCommand(
    name: 'debug:hw-transcode',
    description: 'Show resolved hardware encoder profile and sample FFmpeg commands.',
)]
final class DebugHwTranscodeCommand extends Command
{
    public function __construct(
        private readonly HardwareTranscodeDiagnosticsInterface $diagnostics,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        try {
            $report = $this->diagnostics->inspect();
        } catch (\RuntimeException $exception) {
            $io->warning(TerminalText::clean($exception->getMessage()));

            return Command::FAILURE;
        }
        sprintf('Last worker observation: %s at %s (not a live measurement).', $report->workerIdentity, gmdate('Y-m-d\TH:i:s\Z', $report->observedAt))
            |> TerminalText::literal(...)
            |> $io->text(...);

        // --- Profile summary ---
        $io->section('Resolved Encoder Profile');
        $io->table(
            ['Property', 'Value'],
            TerminalText::literalRows([
                ['Accelerator', $report->accelerator],
                ['Encoder', $report->encoder],
                ['Decoder', $report->decoder ?: '(per-source)'],
                ['HWAccel Method', $report->hwaccelMethod ?: '(none)'],
                ['HWAccel Device', $report->hwaccelDevice ?: '(auto)'],
                ['HWAccel Output Format', $report->hwaccelOutputFormat ?: '(none)'],
                ['Is Hardware', $report->isHardware ? 'Yes' : 'No (software)'],
                ['Encoder Bitrate Factor', sprintf('%.2f', $report->streamRateFactor)],
                ['Bitrate Multiplier', sprintf('%.2f', $report->bitrateMultiplier)],
                ['Max Encode Frame', $report->maxEncodeFrame],
                ['Largest Tier', $report->largestTier],
            ]),
        );

        // --- FFmpeg flags ---
        $io->section('FFmpeg Input Flags');
        $io->table(
            ['Flag Type', 'Value'],
            TerminalText::literalRows([
                ['HWAccel Flags', $report->hwaccelFlags ?: '(none)'],
                ['Decoder Flags', $report->decoderFlags ?: '(none — resolved per-source at encode time)'],
            ]),
        );

        // --- Per-source decoder resolution ---
        if ($report->isHardware) {
            $io->section('Decoder Resolution Per Source Codec');
            $decoderRows = [];
            foreach ($report->sourceDecoders as $codec => $decoder) {
                $decoderRows[] = [$codec, $decoder ?: '(passthrough)'];
            }
            $io->table(['Source Codec', 'Decoder'], TerminalText::literalRows($decoderRows));
        }

        // --- Sample FFmpeg commands ---
        $io->section('Sample FFmpeg Commands');
        foreach ($report->sampleCommands as $tier => $cmd) {
            $io->text(sprintf('<info>%s</info> (test encode, h264 source):', TerminalText::literal($tier)));
            $io->text(TerminalText::literal($cmd));
            $io->newLine();
        }

        // --- AAC implementations the binary offers ---
        $io->section('AAC Implementations');
        $io->table(['Setting value', 'FFmpeg codec', 'Encoder', 'Decoder'], TerminalText::literalRows($report->aacImplementations));

        // --- HardwareAccelerator reference table ---
        $io->section('Hardware Accelerator Reference');
        $io->table(
            ['Accelerator', 'HEVC Encoder', 'H264 Encoder', 'HWAccel Method', 'Needs Device'],
            TerminalText::literalRows($report->acceleratorReference),
        );

        return Command::SUCCESS;
    }
}
