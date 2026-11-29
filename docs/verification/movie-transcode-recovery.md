# Movie transcode recovery measurements

The native measurements below time FFmpeg launch to the first published DASH index whose audio and video timelines extend beyond the requested position. Browser recovery requires the selected picture, synchronized audio and 12 seconds of continuous playback.

## Reported movie

On 2026-11-29 on the local NVMe host, the movie probe reported 3840 × 2160 HEVC at 23.976 fps, a selected video endpoint of 6454.865 seconds and no verified source timestamp origin. The native spot check used Baander's video and audio filters, host FFmpeg 8.1.3, software libx264 at 720p, FFmpeg AAC, the source file on NVMe and the same temporary output filesystem. The target was source second 905. Each row has one sample, collected with other host workloads active.

| Burn-in | Preceding segments | Generation start | First A/V publication | Target covered |
| --- | ---: | ---: | ---: | ---: |
| Off | 3 | 882 s | 14.369 s | 50.665 s |
| Off | 1 | 894 s | 12.404 s | 20.133 s |
| PGS | 3 | 882 s | 24.524 s | 44.569 s |
| PGS | 1 | 894 s | 15.487 s | 20.900 s |

An isolated test with an explicit zero timestamp origin reproduced FFmpeg's accurate-seek trim behavior. The measured HEVC movie follows the unanchored path used in the table. A separate packet probe outside the timed samples confirmed local coverage from second 894 through 905 in 0.147 seconds on this host. The worker uses the shorter restart when it knows the selected video endpoint and finds consecutive video packets across the requested interval. A generated HEVC file reported an average of six frames per second while holding a frame over second 180. The packet probe rejected the shorter start in that held interval. [Origin selection](../../src/Transcode/Domain/ValueObject/VideoProbeResult.php#L259) · [Generation start and packet check](../../src/Transcode/Infrastructure/Swoole/TranscodeSessionSubscriber.php) · [Worker coverage tests](../../tests/Unit/Transcode/Infrastructure/Swoole/TranscodeWorkerExecutionTest.php)

Separately remuxing the selected bitmap track took 5.54 seconds and produced 28,130,930 bytes. The current subtitle preparation cache allows 16 MiB per asset. The bitmap input used by the one-segment sample preserves cues that begin before the generation start. [Bitmap input](../../src/Transcode/Infrastructure/FFmpeg/SegmentEncoder.php#L290) · [Subtitle asset limit](../../src/Transcode/Infrastructure/Subtitle/SubtitleAssetPreparation.php#L17)

## Physical storage spot check

An earlier version of the 960-second 4K HEVC fixture was copied to physical NVMe and HDD. The one-segment command sought to 905 seconds with PGS burn-in using the software profile above. The source fixture began at zero resident bytes for cold rows and was fully resident for warm rows, as reported by `fincore`. Both runs wrote to the same temporary output filesystem.

| Source storage | Source cache | First A/V publication | Target covered |
| --- | --- | ---: | ---: |
| NVMe | Cold | 5.281 s | 7.916 s |
| NVMe | Warm | 4.070 s | 6.192 s |
| HDD | Cold | 8.187 s | 10.466 s |
| HDD | Warm | 4.073 s | 6.403 s |

These four samples characterize source reads and native publication. The browser fixture now adds absolute picture markers in the early and late seek windows and assigns a distinct tone to each eight-second interval. The browser qualification still needs repeated cold and warm trials through the movie controls. An equivalent local Plex instance was unavailable during these observations. [Fixture generator](../../tests/Fixtures/Playback/generate-recovery.php) · [Measurement and acceptance contract](../plans/2026-11-29-2110-fix-movie-transcode-recovery-plan.md#measurement-protocol)

## Chromium before worker refresh

The isolated preview used the three-segment worker snapshot `29ea0334` and the updated player control handling. A forward seek to second 905 displayed the correct 720p frame 17.157 seconds after the timeline gesture. Playback advanced for about one second, then paused for refilling for 4.177 seconds. It resumed and later reported another 0.135-second wait. Both interruptions came from native video `waiting` and `playing` events. The first trial timed out under the 65-second observation deadline. The audio analyser in that run still smoothed tone transitions, with old tones occasionally reported over 150 ms after a change. The observer now samples without frequency smoothing and treats a recorded wait as an interruption of the window. The timed-out seek also let the film advance to the tail before the later quality and subtitle trials. Those trials cannot establish comparable recovery times. [Browser gate and observer](../../ui/web/tests/e2e/playback-destinations/movie-transcode-recovery.spec.ts)
