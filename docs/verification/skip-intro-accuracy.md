# Skip Intro accuracy measurement

The detector found 14 of 16 labeled intros in generated episodes and none of the
eight short titles in two local Danish TV seasons. A hit requires both boundaries
to fall within two seconds of their labels. The two generated no-intro pilots
received no segment.

## Television results

The local corpus contained six episodes from one season and two from another.
All eight selected files lacked usable named chapters. The labels cover the
standalone series title. In the six-episode season, the title follows a cold open.
Cast credits also appear inside dialogue and recaps. In the two-episode season,
a brief title leads into an episode-specific preview.

Frame samples identified the titles and their surrounding cuts independently of
the audio matcher. The labels were frozen before the detector results were read.
The benchmark used the same worker FFmpeg and detector as the generated cohort.
Files, episode-level labels and predictions stayed local.

| Local season | Standalone title duration | Hits within two seconds | No segment | Incorrect interval | Extraction failures |
| --- | --- | --- | --- | --- | --- |
| Six-episode season | 4.2–5.5 s | 0/6 | 6 | 0 | 0 |
| Two-episode season | 1.85 s | 0/2 | 2 | 0 | 0 |
| Combined | | 0/8 (0%) | 8 | 0 | 0 |

Every episode had a title, so a television false-positive rate on episodes
without an intro is unmeasured. The chapterless matcher requires 15 seconds of
corroborating audio. All eight titles fell below that threshold. An exploratory
short-window comparison on the six-episode season found a recurring cue outside
the title that matched more strongly than the titles themselves. Lowering the
threshold would risk skipping recap or story footage. Administrators can enter
the short title boundaries manually.

The corpus provides a measured result for short titles. Accuracy on independently
labeled TV seasons with longer recurring themes still needs a suitable cohort.

## Generated cohort and scoring

[The generator](../../tests/Fixtures/Intro/generate.php) creates
`synthetic-intro-v2`: two separate synthetic seasons, one for development and one
held out, with different seeds and theme melodies. Each season contains nine
selected episode/file placements: one named chapter, four ordinary or delayed
intros (including a selected alternate edition), one no-intro pilot, one unique
intro without corroborating audio, and two episodes sharing one file. Closing
credits reuse the theme in the three ordinary files. The late intro starts after
the file midpoint. The shared file contains
`S01E08` and `S01E09` chapter headings; the runner probes them and calls the same
`EpisodeChapterOwnership` resolver as the queue handler. The JSON records its
resolved ownership ranges. Each episode contributes once; the alternate edition does not add a second vote for that episode.

These are generated PCM tracks in Matroska containers. Chapter metadata is
embedded in those files and read back with FFprobe before
detection. The named opening tests chapter precedence; the episode headings test
source-file ownership. Ground truth is the generator's fixed insertion times, established before detection. Synthetic held-out results
remain synthetic, even though their season and melody differ from development.

[The runner](../../scripts/intro/benchmark.php) calls `IntroDetector::advance` until
completion, using `TranscodeIntroAudioExtractor` and `RawAudioFingerprintAdapter`.
It performs no manual correction. It rejects duplicate placement identities,
changed file hashes and a season shared by the two splits. It reports a hit only
when both boundaries are within 2,000 milliseconds of their labels. Misses,
ambiguous results and failures stay in the positive denominator. False segments
are counted against every labeled no-intro episode. A zero denominator is reported
as `null` (unmeasured); failures have a separate count. The JSON also retains every
episode's labels, detections, boundary errors, source hashes and extraction errors.

## Generated results on 2026-11-28

The [complete result](skip-intro-synthetic-v2.json) records detector
`intro-chromaprint-v3`, fingerprint `chromaprint-algorithm-1-v1` and FFmpeg 8.1
from the worker image below. The JSON pins the manifest and detector source hashes.
Development evidence identified repeated closing themes as ambiguous; the final
held-out run followed the detector freeze. No coefficients were changed from
held-out results.

| Cohort | Analysis path | Intro hits / labeled intros | False segments / no-intro labels |
| --- | --- | --- | --- |
| All synthetic | All | 14/16 (87.50%) | 0/2 (0%) |
| All synthetic | Named chapter | 2/2 (100%) | 0/0 (unmeasured) |
| All synthetic | Fingerprint fallback | 12/14 (85.71%) | 0/2 (0%) |
| Development | All | 7/8 (87.50%) | 0/1 (0%) |
| Development | Named chapter | 1/1 (100%) | 0/0 (unmeasured) |
| Development | Fingerprint fallback | 6/7 (85.71%) | 0/1 (0%) |
| Held-out | All | 7/8 (87.50%) | 0/1 (0%) |
| Held-out | Named chapter | 1/1 (100%) | 0/0 (unmeasured) |
| Held-out | Fingerprint fallback | 6/7 (85.71%) | 0/1 (0%) |

All 18 placements completed without extraction or execution failure. Both misses
are the labeled unique intros, which have no matching peer and return no segment.
Their boundary error is unmeasured because neither boundary was detected. For the
12 fingerprint hits, the largest absolute start error was 981 milliseconds and
the largest absolute end error was 781 milliseconds. Named-chapter errors were
zero. The two no-intro pilots returned no segment.

A separate cold-open regression placed the same 30-second theme at 2:00, 2:50
and 5:00 in three ten-minute episodes. The 2:50 title crossed a fingerprint
window boundary. The worker found all three intros, with start errors up to
438 milliseconds and end errors up to 1,076 milliseconds. Generate this cohort
with `php tests/Fixtures/Intro/generate.php --delayed-titles OUTPUT` and run
the same benchmark on its manifest. An additional stress case used independent
stationary noise on either side of the same three titles. Local fingerprint
contrast kept the noise out of all three matches, with maximum boundary error
of 1,419 milliseconds.

The checked-in [manifest](../../tests/Fixtures/Intro/manifest.json) retains labels,
selected edition identities, file hashes and relative filenames. The generator used host
FFmpeg 8.1.3 only for lossless Matroska muxing; extraction and detection used the
worker's FFmpeg 8.1 with Chromaprint. The host build lacks that muxer and cannot
substitute for the worker in this benchmark. On 2026-12-02 the PHP generator
reproduced the checked-in manifest byte for byte with host FFmpeg 8.1.3. Its PCM,
chapter metadata and Matroska files for this corpus and the delayed-title cohort
matched those the earlier generator wrote on the same host.

## Reproduction

Run from the repository root with PHP 8.5 and Swoole, Composer dependencies and an
FFmpeg build with the Chromaprint muxer, plus FFprobe beside that binary. Generation requires an FFmpeg Matroska
muxer. The output directory contains only generated media and labels.

```sh
php tests/Fixtures/Intro/generate.php /tmp/baander-intro-corpus-v2
php scripts/intro/benchmark.php /tmp/baander-intro-corpus-v2/manifest.json /usr/bin/ffmpeg development > /tmp/intro-development.json
php scripts/intro/benchmark.php /tmp/baander-intro-corpus-v2/manifest.json /usr/bin/ffmpeg held-out > /tmp/intro-held-out.json
php scripts/intro/benchmark.php /tmp/baander-intro-corpus-v2/manifest.json > /tmp/intro-all.json
```

Fix the detector after inspecting development results, then run the held-out split.
A held-out result used to tune the detector becomes development evidence; create a
new held-out cohort before measuring again. The benchmark's exit status is nonzero
for extraction or execution failures. An ordinary miss is a measured outcome and
does not change the exit status; no percentage threshold has been approved.

For the recorded worker run, the image was
`baander-development-worker:b92d2d64e4a863d68f217ec7d0e3874b2f9c9e24-9657f45a1b6907b392ebea965d0aa1ee`
(image ID `sha256:609313d6db09f757c082bb29f7c50f545de41921f5853194ddc8f5a8a746454e`).
The bind mounts need access under the host's container security policy:

```sh
DOCKER_CONTEXT=default docker run --rm --user root --security-opt label=disable \
  -v "$PWD:/app:ro" \
  -v /tmp/baander-intro-corpus-v2:/tmp/baander-intro-corpus-v2:ro \
  -w /app --entrypoint php \
  baander-development-worker:b92d2d64e4a863d68f217ec7d0e3874b2f9c9e24-9657f45a1b6907b392ebea965d0aa1ee \
  scripts/intro/benchmark.php /tmp/baander-intro-corpus-v2/manifest.json
```

## Independently labeled seasons

For a television corpus, use the generated manifest's structure with `kind` set to
`independently-labeled-television` and a new `version`. Record rights/provenance and
labels before detection, fix one selected edition per episode, and keep entire
seasons in one split. Set `expected` to `null` only after confirming absence by
viewing the selected file; otherwise record both source-file boundaries in
milliseconds. Set `path` to `chapter` only for a usable named chapter, and to
`fingerprint` otherwise, including misses. Supply the audio stream index, duration, timestamp origin, season number and
episode number for that file. The runner probes chapters and derives ownership
ranges from the episode headings. Relative media paths resolve against the manifest's directory. Keep private
paths and restricted labels local; publish aggregate counts and versions as rights
permit.
