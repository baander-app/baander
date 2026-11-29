# Subtitle qualification fixtures

These original fixtures have an eight-second, 640×360 flat background. Every subtitle appears at source times 1–3 and 5–7 seconds. The checked-in media is ready for the PHP fixture runner; regeneration needs Python 3 and FFmpeg with libx264 and libass. The stream metadata and SHA-256 hashes are recorded in [media/inventory.json](media/inventory.json).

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

The standalone `.ssa` source uses the original v4 style format; FFmpeg normalizes it when muxing into MKV. The MP4 contains H.264, AAC and a valid `mov_text` track. Adjacent `.en.srt`, `.en.sdh.ass` and `.en.forced.vtt` files exercise sidecar matching. PGS and VobSub are generated directly from original run-length encoded artwork, so regeneration needs no bitmap-subtitle encoder. [Generation source](generate.py)

The font's only visible glyph is an asymmetric staircase. It has no system-font equivalent. ASS displays it in yellow and SSA in green with a 60-unit em; each 16-pixel band is 18, 36 or 54 pixels wide. PGS displays white and VobSub cyan. Bitmap subtitles have 16-pixel bands of 32, 64 and 96 pixels. Both shapes begin at (64, 54). [Font source](generate-font.py) · [Mask verifier](verify.py)

To regenerate into a disposable directory and check all four authored/bitmap formats:

```sh
python3 tests/Fixtures/Transcode/Subtitles/generate.py /tmp/baander-subtitle-fixtures
python3 tests/Fixtures/Transcode/Subtitles/verify.py /tmp/baander-subtitle-fixtures
```

The verifier samples each half-second midpoint from 0.5 through 7.5 seconds, compares the decoded masks, and checks clearance. It rejects a mask overlap of 90% or less, allowing edge antialiasing. Separate negative controls omit the attached font and choose the wrong track; each must fail the expected-glyph mask. It also checks stored hashes, native cue windows and the MP4 subtitle codec. Host verification passed with FFmpeg 8.1.3 on 2026-11-29: 32 mask/timing samples and both negative controls. This verifies fixture content; it does not qualify browser playback.

To rebuild the font itself, install `fonttools==4.69.1` in an isolated Python environment and run `generate-font.py`. The ordinary media generator uses the checked-in font and does not need that package.

The PHP movie fixture copies and indexes the three sidecars with distinct `SIDECAR SRT` and `SIDECAR VTT` words and an orange ASS glyph; its manifest records owned index-row IDs for cleanup. [Fixture implementation](../../Playback/video-fixture.php)

The real application browser matrix is [subtitle-qualification.spec.ts](../../../../ui/web/tests/e2e/playback-destinations/subtitle-qualification.spec.ts). It creates this movie through `video-fixture.php` with `subtitleMatrix: true`, uses the Cinema caption combobox, restricts a positively advertised transport to HLS or DASH, and verifies screenshot differences at source times 2, 4 and 2 seconds. Screenshots cover the composited video area, including sibling subtitle overlays. The capture hides elements marked `data-cinema-chrome` so changing clock labels cannot satisfy a subtitle comparison; subtitle renderers remain visible. Authored and bitmap cases must also match the staircase mask and track-specific color. Off at the same source time supplies the negative control. Native cases additionally check the active cue's words and visible size/background changes. All cases are enabled for Chromium and Firefox. An additional native-SRT case selects the original MP4 over file delivery. The matrix records delivery decisions, selected asset keys and owned producer rows. Text cases must retain the same copy jobs, with no encode job; original file delivery must have no producer job.

Browser-native caption chrome, Safari native HLS and physical receiver playback remain separate qualification gates. The automated Cinema menu matrix does not close them.

The additional Chromium [sidecar scenario](../../../../ui/web/tests/e2e/playback-destinations/subtitle-sidecars.spec.ts) selects all three indexed sidecars from the same movie. It checks distinct words or the orange glyph, signed `x` asset identities and Off clearance.

Browser checkpoint on 2026-11-29: Chromium 156.0.8078.4 passed all six embedded-format HLS cases and the native-SRT DASH case. Each case selected its track through Cinema Settings and checked cue pixels at source times 2, 4 and 2 seconds; text cases also retained the existing copy producer. PGS and VobSub cases observed a selected-track encode. The remaining DASH, original-file, sidecar and Firefox rows stay open until their individual browser checks pass. These results come from `subtitle-qualification.spec.ts`; they do not close native-browser-menu or physical-receiver acceptance.
