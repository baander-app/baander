# Subtitle qualification fixtures

These original fixtures have an eight-second, 640×360 flat background. Every subtitle appears at source times 1–3 and 5–7 seconds. The checked-in media is ready for the PHP fixture runner; regeneration needs PHP 8.5 with Swoole and the Composer dependencies, and FFmpeg with libx264 and libass. The stream metadata and xxh3 file hashes are recorded in [media/inventory.json](media/inventory.json).

The text sources, font outlines and bitmap artwork in this directory are dedicated to the public domain under CC0 1.0. They contain no third-party clips, fonts or subtitle samples. The scripts remain under the repository's license.

| MKV stream index | Content | Expected display |
| --- | --- | --- |
| 0 | H.264 video | Flat blue background |
| 1 | AAC audio | Silence |
| 2 | SubRip, English | `NATIVE MARK 1` and `NATIVE MARK 2` |
| 3 | ASS, English SDH | Yellow staircase at (64, 54) |
| 4 | Normalized SSA, English | Green staircase at (64, 54) |
| 5 | WebVTT, English forced | `WEBVTT MARK 1` and `WEBVTT MARK 2`, line 80% |
| 6 | PGS, English | White staircase at (64, 54) |
| 7 | VobSub, English | Cyan staircase at (64, 54) |
| 8 | TTF attachment | `Baander Qualification`, glyph U+E000 |

The standalone `.ssa` source uses the original v4 style format; FFmpeg normalizes it when muxing into MKV. The MP4 contains H.264, AAC and a valid `mov_text` track. Adjacent `.en.srt`, `.en.sdh.ass` and `.en.forced.vtt` files exercise sidecar matching. PGS and VobSub are generated directly from original run-length encoded artwork, so regeneration needs no bitmap-subtitle encoder. [Generation source](generate.php)

The font's only visible glyph is an asymmetric staircase. It has no system-font equivalent. ASS displays it in yellow and SSA in green with a 60-unit em; each 16-pixel band is 18, 36 or 54 pixels wide. PGS displays white and VobSub cyan. Bitmap subtitles have 16-pixel bands of 32, 64 and 96 pixels. Both shapes begin at (64, 54). [Font source](generate-font.php) · [Mask verifier](verify.php)

To regenerate into a disposable directory and check all four authored/bitmap formats:

```sh
php tests/Fixtures/Transcode/Subtitles/generate.php /tmp/baander-subtitle-fixtures
php tests/Fixtures/Transcode/Subtitles/verify.php /tmp/baander-subtitle-fixtures
```

The verifier samples each half-second midpoint from 0.5 through 7.5 seconds, compares the decoded masks, and checks clearance. It rejects a mask overlap of 90% or less, allowing edge antialiasing. Separate negative controls omit the attached font and choose the wrong track; each must fail the expected-glyph mask. It also checks stored hashes, native cue windows and the MP4 subtitle codec. Host verification passed with FFmpeg 8.1.3 on 2026-11-29: 32 mask/timing samples and both negative controls. On 2026-12-02 the PHP verifier passed the same checks on the checked-in media with FFmpeg 8.1.3, and its report matched the earlier verifier's byte for byte. These runs verify fixture content; they do not qualify browser playback.

To rebuild the font itself, run `generate-font.php`. It writes `qualification.ttf` next to the script, or to the path given as its argument, and its output matches the checked-in file byte for byte. The media generator copies the checked-in font rather than rebuilding it.

The PHP movie fixture copies and indexes the three sidecars with distinct `SIDECAR SRT` and `SIDECAR VTT` words and an orange ASS glyph; its manifest records owned index-row IDs for cleanup. [Fixture implementation](../../Playback/video-fixture.php)

The real application browser matrix is [subtitle-qualification.spec.ts](../../../../ui/web/tests/e2e/playback-destinations/subtitle-qualification.spec.ts). It creates this movie through `video-fixture.php` with `subtitleMatrix: true`, uses the Cinema caption combobox, restricts a positively advertised transport to HLS or DASH, and verifies screenshot differences at source times 2, 4 and 2 seconds. An additional native-SRT case selects the original MP4 over file delivery. Each engine has 13 format/transport cases.

Paused diagnostic captures hide only elements marked `data-cinema-chrome`, so changing clock labels cannot satisfy a subtitle comparison. Separate raw captures retain the ordinary paused controls and the playing viewer without injected styles. Playing captures check decoded frame advancement, the second cue window and stable, unobscured content geometry before and after capture. When controls change the picture size, comparisons normalize the content crop to the fixture's 640×360 source coordinates; retained raw images and geometry remain unchanged. Native SRT additionally checks idle controls and restoration of the full video area. [Capture helpers](../../../../ui/web/tests/e2e/playback-destinations/subtitle-pixels.ts)

Authored and bitmap cases must match the staircase mask and track-specific color. Off at the same source time supplies the negative control. Native cases also check active cue words and visible size/background changes. The matrix records delivery decisions, selected asset keys and owned producer rows. Text cases must retain the same copy jobs, with no encode job; original file delivery must have no producer job. Uncaught page errors fail the check. [Browser assertions](../../../../ui/web/tests/e2e/playback-destinations/subtitle-qualification.spec.ts)

Browser-native caption chrome, Safari native HLS and physical receiver playback remain separate qualification gates. The automated Cinema menu matrix does not close them.

The additional [sidecar scenario](../../../../ui/web/tests/e2e/playback-destinations/subtitle-sidecars.spec.ts) runs in Chromium and Firefox. It selects all three indexed sidecars from the same movie and checks distinct words or the orange glyph, signed `x` asset identities, Off clearance, unchanged copy jobs and absence of uncaught page errors.

On 2026-11-29, Chromium 156.0.8078.4 and Firefox 157.0 each passed all 13 standard cases and the separate three-sidecar flow. Chromium's final batch passed 12 checks; two capture races passed focused reruns after the capture helper was corrected. Firefox's final renderer check passed all seven affected cases, retaining the seven unaffected format checks from its earlier 13-case run. The [qualification record](../../../../docs-book/part-2-developer-guide/testing/subtitles.md) records the evidence and remaining manual gates. These results do not qualify browser-native caption controls or physical receivers.
