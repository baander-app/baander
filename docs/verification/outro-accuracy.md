# First-credit accuracy measurement

The frozen visual detector found nine of eleven labeled credit starts in a fresh
synthetic held-out season. It found none in the three independently labeled
Caminandes films or the first three Pioneer One episodes. On reused local
television development data, it found six of eight starts. These cohorts measure different things and are reported separately.
At the recorded source revision, fingerprint serving is disabled; usable named
end-credit chapters remain eligible. [Synthetic results](../../scripts/outro/synthetic-visual-v2-results.json)
· [Local television results](../../scripts/outro/local-visual-v3-results.json)
· [Independent animated-short results](../../scripts/outro/caminandes-visual-v3-results.json)
· [Independent live-action results](../../scripts/outro/pioneer-one-visual-v3-results.json)

## Frozen visual-detector results

The recorded detector is `outro-audio-visual-v3`, with source SHA-256
`91b192575237f6be524ec94f1b463bc5e3388ad750c089635b86353f07de5684`.
The classifier hash is
`9f23e364ad5b68d97de15060fddb14aeff6c604c3b6262a277fccafbe7a2c812`.
Each result records the source hashes checked for that run. The benchmark checks
those hashes before and after execution and refuses a run if they change.
The final runs were serialized on the same worker image, with no detector tuning
after any held-out cohort's predictions were inspected.

| Cohort | Use in this evaluation | Hits / credit labels | Misses | Premature or other wrong starts | No-credit false candidates | Failures |
| --- | --- | --- | --- | --- | --- | --- |
| Synthetic visual v2, development | Development | 9/11 | 2 | 0 | 0/5 | 0 |
| Synthetic visual v2, new held-out season | Independent generated held-out data | 9/11 | 2 | 0 | 0/5 | 0 |
| Local six-episode season | Reused live-action TV development | 6/6 | 0 | 0 | Unmeasured | 0 |
| Local two-episode season | Reused live-action TV development | 0/2 | 2 | 0 | Unmeasured | 0 |
| Caminandes, three complete films | Independent animated short-form held-out data | 0/3 | 3 | 0 | Unmeasured | 0 |
| Pioneer One, first three complete episodes | Independent live-action TV held-out data | 0/3 | 3 | 0 | Unmeasured | 0 |

Across the 32 generated placements, chapters contributed 8/8 hits and visually
corroborated audio contributed 10/14. All four generated misses are episodes in
shared files without attributable internal boundaries. All ten labeled negatives
abstained, including a generic title card, upper-left text, subtitles and a bright
object. Both post-credits-scene cases start before the file midpoint and remain
hits. The held-out chapterless hits had signed errors from -267 to +52 milliseconds;
chapter errors were zero. The
[visual-v2 manifest](../../scripts/outro/synthetic-visual-v2-manifest.json), SHA-256
`8d8ebb291f4a5a27614a264b9f41bd042d9da5e6a1574e4a96813139c6f21332`,
uses new melody seeds, shifted timings and additional negative cases. Its held-out
predictions stayed unseen during development corrections.

The six local successes are centered light cast cards on black backgrounds.
Their errors relative to the independent label midpoints were +83 to +241
milliseconds. The two local misses have credits below continuing footage.
Both local seasons had already been evaluated and informed development; neither
is fresh held-out evidence for v3. The split names in their aggregate JSON retain
the original frozen manifest's grouping and do not change this status.

The serving gate was off in all final measurements. The eight generated chapter
points were eligible; all measured fingerprint points were withheld. Raw hits
therefore describe detector behavior, not delivered chapterless countdowns.
There were no execution failures across the 46 placements in the four final
corpora. The blind study is complete, but it does not qualify general chapterless
serving: neither independent real-media cohort yielded a correct marker. Named
end-credit chapters remain eligible.

## Independent live-action held-out cohort

The first three numbered Pioneer One Season 1 episodes were selected from the
[official creator channel](https://www.youtube.com/channel/UC7nNt1foz_OtCVqVRDwjlBA)
before end-credit inspection. Each complete edition combines the official
H.264 360p video with its original English AAC stream, copied without transcoding.
Video, audio and complete-edition hashes were frozen before inspecting credits.
There were no clips, tail substitutions or episode exclusions. The source episodes
are [Earthfall](https://www.youtube.com/watch?v=68RD46kl8ng),
[The Man From Mars](https://www.youtube.com/watch?v=eG-iLENGDrk) and
[Alone in the Night](https://www.youtube.com/watch?v=32YBygD3_iM).
The [archived official VODO release page](https://web.archive.org/web/20120726000133/http://vodo.net/pioneerone)
links [CC BY-NC-SA 3.0](https://creativecommons.org/licenses/by-nc-sa/3.0/).
Attribution: Pioneer One, Josh Bernhard (writer), Bracey Smith (director), and the
official pioneeronetv channel. Complete credits remain in the local editions.

Independent visual labels were frozen before detector output, with conservative
±250 millisecond uncertainty for fades and source-frame quantization. Episode 2's
first closing dedication is included; its later executive-producer card is
separately annotated rather than substituted as the label. The private manifest
SHA-256 is
`2f5d5ea5a0bad34d3363d03ac233c4fa4c709e396bf1a34ab62b8959614fba16`.
The files have no embedded chapters. External publisher chapter descriptions were
encountered during source validation, but were not supplied as detector chapters
or used as the visual ground truth.

The unchanged detector returned unknown for all three episodes. Acoustic matches
were recorded for each, but none produced a qualifying visual point. All three
misses remain in the positive denominator; there were no wrong starts or execution
failures. This independent live-action result does not demonstrate a correct first-credit
marker on held-out real television. The chapterless gate remains off. Any later tuning on
these episodes would make them development data and require a new held-out cohort.
No further tuning or source search was performed for this study.

## Independent animated short-form cohort

All three official numbered Caminandes films were selected at their complete
Blender Studio 1080p editions before inspecting credit timings. No film was removed
for its credit style or its detector result. Their shared season number is a
benchmark grouping, not a provider season. They are externally produced animated
shorts, distinct from local live-action television. The official download pages
identify [Llama Drama](https://studio.blender.org/projects/api/assets/2362/),
[Gran Dillama](https://studio.blender.org/projects/api/assets/2363/) and
[Llamigos](https://studio.blender.org/projects/api/assets/2417/) as CC-BY assets
linked to [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/). Attribution:
Blender Foundation / Blender Studio, with creators named in each complete film.

An independent labeler inspected visual samples 250 milliseconds apart before any
detector output. The first production, director or crew text defines the onset;
closing scenery and logos alone do not. Midpoint labels have nominal uncertainty
of ±125 milliseconds plus source-frame quantization. The frozen private manifest
SHA-256 is
`934af1f2cec34c382920b8f54ed8f08b14d2269594aced94cc8087aac8f10ed8`.
Individual real-media manifests, frame samples and media remain outside the
repository.

All three files lack usable chapters. The benchmark produced no acoustic candidate
for any of them, so their 0/3 result does not validate the visual classifier on
illustrated backgrounds or night-sky credits. All three misses remain in the
positive denominator. No-credit television or animated-short false-positive rates
remain unmeasured because every selected real episode contains credits.

## Development corrections

A compact closing series logo initially qualified as two text bands before the
actual local cast card. Development measurements found four to six bands across
the six true cards, with bright-text widths 125–199 pixels at a 320-pixel frame width.
The false logo had two compact bands spanning 58 pixels. The corrected classifier
requires stronger evidence for a compact unreferenced card and preserves broad
two-line credits. The frozen complete local run places that episode's marker 83
milliseconds after its label midpoint.

The original generated opening-theme case repeated audio while showing ordinary
scene video. It did not cover real opening cast text. The
[opening-credit challenge generator](../../scripts/outro/opening-credit-challenge.php)
adds a multi-line opening cast card to that development episode while retaining
its closing-credit label. It exposed a premature opening marker. The corrected
detector leaves separated plausible credit sequences unknown instead of choosing
the earliest or latest. The
[recorded development challenge](../../scripts/outro/opening-credit-development-results.json)
abstains on that episode and retains eight other credit hits, with no wrong starts
or execution failures. Its extra miss is intentional uncertainty and remains in
the positive denominator. This challenge contains no held-out media.

## Labels and scoring

[The generator](../../scripts/outro/generate.php) writes original picture and audio,
embedded chapters and a manifest before detection. A positive label is the first
visible credit, not the start of its accompanying music. Each placement has one
selected edition and contributes once. The ordinary, alternate-edition and
post-credits cases have distinct source files. Two pairs share files: one pair has
explicit episode headings, and the other has no attributable internal boundary.

[The benchmark](../../scripts/outro/benchmark.php) probes the actual container
chapters and uses the worker's episode-ownership resolver. It rejects changed file
hashes, duplicate placement or episode identities, and a season assigned to both
splits. It does not pass labels to the detector. It measures detector predictions before serving qualification, records acoustic
candidate starts for diagnosis, and separately reports whether the current
fingerprint qualification gate permits each prediction to be served.

A hit falls within 2,000 milliseconds of the label. A missing point is a miss. A
point more than two seconds before the label is a premature start; one more than
two seconds after is another wrong start. Either wrong start, or any point on a
no-credit label, counts as a false trigger. Positive labels remain in the
denominator after failures or abstention. Missing predictions have no signed
error. The JSON reports failures separately; a zero denominator has no rate.

## Initial chapter-reference results

Detector `outro-chapter-reference-v1`, source SHA-256
`70b4831b4ecdf8599509415d6074ffd758821102961258e7de9c7c5ea487af85`, was
frozen before the recorded held-out evaluation. The
[manifest](../../scripts/outro/synthetic-v1-manifest.json) identifies
`synthetic-outro-v1`, with SHA-256
`09c51444daaa5b9ea585d8e11489d7037b08db9ef23de8febbe396d3a6385c90`.
Development and held-out seasons have different melody seeds. The detector was
not tuned on the held-out results.

| Synthetic cohort | Raw hits / credit labels | Misses | Premature starts | Other wrong starts | False candidates / no-credit labels | Failures |
| --- | --- | --- | --- | --- | --- | --- |
| Development | 7/11 | 3 | 1 | 0 | 1/1 | 0 |
| Held-out | 7/11 | 3 | 1 | 0 | 1/1 | 0 |
| Combined | 14/22 | 6 | 2 | 0 | 2/2 | 0 |
| Combined, named chapters | 8/8 | 0 | 0 | 0 | Unmeasured | 0 |
| Combined, audio candidates | 6/14 | 6 | 2 | 0 | 2/2 | 0 |

The six correct audio candidates had signed start errors between -29 and +29
milliseconds. Music beginning over dialogue produced errors of -14,943 and
-14,971 milliseconds. The same recurring music in the no-credit episodes produced
false candidates. Repeated opening and closing music was ambiguous; both opening
theme cases returned no point. All four unattributed shared-file placements
returned no point. Both attributed shared files yielded the two separate chapter
points, including the first episode's point before the file midpoint.

The serving gate admitted only the eight chapter points: 8/22 credit labels and
no false triggers in this generated cohort. Suppressing the unsafe audio
candidates prevents those measured false starts; it does not establish useful
chapterless coverage. These are intermediate results retained for comparison with
visual corroboration.

## Local television labels

The local corpus is the same six-episode season and two-episode season described
in the [Skip Intro study](skip-intro-accuracy.md#television-results). It contains
no usable named credit chapters. Source files and individual labels remain local.
No television media or frame samples are included in the repository.

Before reading outro detector output, a reviewer inspected coarse closing-frame
samples and then half-second samples around the first visible cast or crew credit.
Series-title logos were excluded. Each label is the midpoint between the last
sample without that credit and the first sample with it, with a ±250 millisecond
sampling uncertainty plus source-frame quantization. The six-episode season shows
centered light credits on a black card; the two-episode season shows credits below continuing footage.
The private label manifest SHA-256 is
`c6d500cebb1373e3fd63a9128cf7c0c968a65c0a825dcdc823c21d7449ba2992`.

| Initial detector, local cohort | Hits / credit labels | Misses | False starts | Failures |
| --- | --- | --- | --- | --- |
| Six-episode season | 0/6 | 6 | 0 | 0 |
| Two-episode season | 0/2 | 2 | 0 | 0 |
| Combined | 0/8 | 8 | 0 | 0 |

The [initial local results](../../scripts/outro/local-chapter-reference-v1-results.json)
record these counts and the source hashes. The initial detector requires chapter
references, so it abstained before audio extraction for both seasons. All eight
episodes contain credits; false-positive rates on television without credits remain unmeasured. Both seasons have now been
evaluated. If these results guide changes, a subsequent run of them is development
evidence rather than a fresh held-out test. No additional episodes or seasons are
available in those two local libraries.

## Reproduction

Generation requires PHP 8.5 with Swoole, Composer dependencies and FFmpeg with Matroska, FFV1, PCM and drawtext
support. Detection requires PHP 8.5, Composer dependencies and worker FFmpeg with
Chromaprint, plus FFprobe beside that binary. Generated media stays outside the
repository.

For the current visual cohort and the separate development challenge:

```sh
php scripts/outro/generate.php /tmp/baander-outro-visual-v2 --variant 2
php scripts/outro/benchmark.php /tmp/baander-outro-visual-v2/manifest.json /usr/bin/ffmpeg development > /tmp/outro-visual-development.json
php scripts/outro/benchmark.php /tmp/baander-outro-visual-v2/manifest.json /usr/bin/ffmpeg held-out > /tmp/outro-visual-held-out.json
php scripts/outro/opening-credit-challenge.php /tmp/baander-outro-visual-v2/manifest.json /tmp/baander-outro-opening-credit-development
php scripts/outro/benchmark.php /tmp/baander-outro-opening-credit-development/manifest.json /usr/bin/ffmpeg development > /tmp/outro-opening-challenge.json
```

The original generator variant remains available. Its archived results pin
the original detector; rerunning it against the current detector is a new run.

```sh
php scripts/outro/generate.php /tmp/baander-outro-synthetic-v1
php scripts/outro/benchmark.php /tmp/baander-outro-synthetic-v1/manifest.json /usr/bin/ffmpeg development > /tmp/outro-development.json
php scripts/outro/benchmark.php /tmp/baander-outro-synthetic-v1/manifest.json /usr/bin/ffmpeg held-out > /tmp/outro-held-out.json
```

The recorded extraction used FFmpeg 8.1 in worker image
`baander-development-worker:6fab0f1a45999e373dbb81774bda0b71440e3315-605619cca9ed34037de22d75323047b5`,
image ID `sha256:1cc993ed58580283a58f6753ddf0f6cc6c52d89b6445faf89774fc2b6cf77b57`.
Host FFmpeg 8.1.3 generated the lossless containers. On 2026-12-02 the PHP generator
reproduced both checked-in manifests byte for byte with host FFmpeg 8.1.3, and the
challenge manifest matched the SHA-256 in its recorded results. When using a worker container,
mount the repository and generated corpus read-only, and run the same benchmark
command inside it. The host's FFmpeg lacks the Chromaprint muxer and cannot replace
the worker for audio extraction.

For private television input, use the same manifest fields with
`kind: independently-labeled-television`. Keep whole seasons in one split, pin the
selected file hash, record visual labels before inspecting predictions, and use
`null` only after confirming there are no credits. Keep private paths, frames and
individual labels outside the repository; publish aggregate counts and the
manifest digest. The benchmark exits nonzero for execution or extraction failures,
not for measured misses or false candidates.
