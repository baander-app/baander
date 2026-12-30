# Spoken Audio Files

Audiobooks and podcasts keep their chapters, lengths and names in many ways, and not every reader or player
understands each of them. This page has a set of real recordings to try a scan with, small generated files for the
tests, and what FFprobe, the project's readers and the players made of them on 2026-12-29.

## Real recordings

```sh
php scripts/spoken-audio-samples.php ~/spoken-samples
```

The script downloads about 1 GB into a folder outside the repository: twelve public-domain audiobooks of LibriVox and
three podcast shows whose licences allow copies. A second run fetches only what is missing. The list, with address,
size, SHA-256 and licence of each file, is in
[`SpokenAudioSamples`](../../../packages/baander-dev-qualification/src/Fixtures/Media/SpokenAudioSamples.php).
`Audiobooks` and `Podcasts` in that folder are one library each:

| Folder | What it is |
|---|---|
| `H. G. Wells/The Time Machine {Mark F. Smith}` | 12 MP3 files, one for each chapter |
| `H. G. Wells/The Time Machine {Mark Nelson}` | The same title by another narrator, as one M4B |
| `L. Frank Baum/Oz/1 - The Wonderful Wizard of Oz` | The first book of a series, 25 MP3 files with ID3v1 tags only |
| `L. Frank Baum/Oz/2 - The Marvelous Land of Oz` | The second one, as one M4B |
| `Charles Dickens/A Christmas Carol/CD1` and `CD2` | A book in disc folders |
| `Joseph Conrad/Heart of Darkness/Part 1` to `Part 3` | A book in part folders |
| `Franz Kafka/The Metamorphosis` | MP3 files of variable bit rate, up to 46 minutes long |
| `Edgar Allan Poe/The Raven.mp3` | A loose file without a length header, beside the next one |
| `Edgar Allan Poe/The Raven and The Philosophy of Composition.m4b` | A loose M4B |
| `Edgar Allan Poe/The Raven and Other Poems` | 12 files in Ogg Vorbis |
| `Alice in Wonderland, Retold in Words of One Syllable` | A title without an author's folder |
| `The Tale of Little Pig Robinson.m4b` | A single file in the library's own folder |
| `Forschergeist` | Episodes with chapters in MP3 and Opus |
| `Binärgewitter` | An episode with chapters in M4A |
| `LibriVox Community Podcast/2012` and `2018` | A show with a folder for each year |

## Generated files

`packages/baander-media-metadata/tests/Fixtures/spoken-audio` holds one file of twelve seconds for each way of keeping
chapters. `generate.php` in that folder makes them again. `SpokenAudioFilesTest` fails when an FFprobe reads them
otherwise than this table says:

| File | Truth | FFprobe 8.1.3 and 8.1.4 | The project's readers |
|---|---|---|---|
| `chapter-track.m4b` | 12.0 s, 3 chapters in a text track | Right | Right |
| `chapter-list.m4b` | 12.0 s, 3 chapters in the `chpl` atom | Right; of 300 chapters it returns 44, because it takes the lowest 8 bits of the count | Right, also with 300 chapters |
| `id3-chapters.mp3` | 12.0 s, 3 `CHAP` frames, the last one stored first | Right length, chapters in the order of storage | Chapters right, no length |
| `cue-sheet.mp3` | 12.0 s, 3 tracks in `cue-sheet.cue` | Right length, no chapters | `CueSheet` gives the chapters, no length |
| `comment-chapters.opus` | 12.0 s, 3 `CHAPTER` comments in a comment header that covers two pages | Right | Chapters right, no length |
| `no-length.mp3`, 10 and 300 times in a row | 120.5 s and 3614.4 s, no length header | 140.5 s and 4215.6 s, estimated from the first frames | No length |

The length of an MP3, Opus or Vorbis file comes from the application's audio probe, and `getChapters()` and `CueSheet`
take it as an argument. For an MP3 without a length header (`Xing` or `Info`) the probe runs FFprobe a second time with
`-count_packets`, which takes 0.2 seconds for an hour. The count times the length of a frame was exact in both cases.
`AudioProbeMp3LengthMediaTest` checks it.

`SpokenAudioTags` reads the facts that audiobook tools write:

| Fact | FFprobe | The project's readers |
|---|---|---|
| Narrator, publisher and series in the MP4 atoms `©nrt`, `©pub` and `©mvn` | Missing | Read |
| Place in the series in the MP4 atom `©mvi` | Missing | Read |
| `SERIES`, `SERIES-PART`, `SUBTITLE` and `ASIN` as iTunes free-form atoms | Reported | Read, before the atoms above |
| ID3 frames `TIT3`, `TPUB`, `TDRL`, `TDES` and `TGID` | Reported | Read |
| Series in the ID3 frames `MVNM` and `MVIN`, feed address in `WFED` | Missing | Read |
| Series in the ID3 frames `TXXX` | Reported | Read, before `MVNM` and `MVIN` |
| Two authors in one ID3v2.4 `TPE1` frame | The first one | Both |

The real recordings show more that a reader has to know:

- An Opus or Vorbis file with a cover has a comment header of several pages, and Auphonic writes the chapters after the
  cover: the Forschergeist episode has 13 of them there.
- LibriVox writes the length into the ID3 frame `TLEN` in seconds, where the standard has whole milliseconds.
  `Id3Reader` takes a number with decimals for seconds. FFprobe goes by the audio.
- Two of the four LibriVox M4B files name no picture type for their cover. `Mp4Parser` then goes by its first bytes.
- An ID3v1 tag has a track number only behind a zero byte. `The Raven.mp3` fills its comment with spaces and has none.
- The text of tags can be poorer than the folder's name: `the_raven` by `poe_ea`, or `A Christmas Carol (version 10)`.

In the seven recordings with chapters, the readers and FFprobe gave the same titles and times.

No real file was found for these formats: chapters in the `chpl` atom alone, an MP3 with a cue sheet, an MP3 of
variable bit rate without a length header, a tag with a narrator or series atom, and ID3 chapters stored out of order.

A crafted file of 100 KB can state more chapters than the memory of a process holds, and the end of an import worker
stops the books beside that file as well. `ChapterList` therefore ends at 10,000 chapters or 1 MiB of titles for a file,
cuts a title to 500 characters and leaves out times past 1,000 hours. `HostileChaptersTest` reads such files and
measures the memory.

## How far players miss a place

`packages/baander-media-metadata/tests/Players/measure.php` makes files of one hour in which one tone names the minute
and another one the second, plays each from six places and reads from the sound where the player really was:

```sh
php packages/baander-media-metadata/tests/Players/measure.php ~/spoken-hours chromium firefox mpv
WEBKIT_IMAGE=mcr.microsoft.com/playwright:v1.64.1-noble \
  php packages/baander-media-metadata/tests/Players/measure.php ~/spoken-hours webkit
```

It needs FFmpeg, mpv, the browsers of Playwright, and 800 MB for the files. Nothing is heard. `media3` as the player
runs `SpokenAudioPlacesTest` on the emulator or device that `adb` sees, once
`./gradlew :playback:installDebugAndroidTest` has put it there.

The largest miss at 10.5, 600.5, 1,234.5, 1,999.5, 2,750.5 and 3,400.5 seconds, in seconds:

| File | Chromium | Firefox | WebKit | mpv | Media3 |
|---|---|---|---|---|---|
| MP3, variable bit rate, with a length header | **7.2** | **8.4** | 0.0 | 0.1 | **5.2** |
| MP3, variable bit rate, without one | **1,360** | **past the end** | **mostly from 0** | 0.0 | **past the end** |
| MP3, constant bit rate, with a length header | 0.1 | 0.0 | 0.0 | 0.1 | 0.1 |
| MP3, constant bit rate, without one | 0.0 | **15.9** | **mostly from 0** | 0.0 | 0.1 |
| M4B with AAC | 0.0 | 0.0 | 0.0 | 0.0 | 0.0 |
| Opus | 0.0 | 0.0 | 0.0 | 0.0 | 0.0 |
| Ogg Vorbis | 0.0 | 0.0 | 0.1 | 0.0 | 0.0 |
| FLAC | 0.0 | 0.0 | 0.1 | 0.0 | 0.1 |
| The first file as a stream copy in MP4 | 0.0 | 0.1 | 0.0 | 0.1 | 0.1 |
| The second file as a stream copy in MP4 | 0.0 | 0.0 | 0.0 | 0.0 | 0.1 |

These players also show a wrong length for the second file: Chromium 6,006 seconds, Firefox 6,502, mpv about 6,000 and
Media3 1,161. For both files without a length header WebKit knew no length when it opened them, and it played from the
beginning in four of six tries with each.

Real files agree. In a LibriVox chapter of 46 minutes with a variable bit rate and a length header, Chromium was up to
5.2 seconds away and Firefox up to 3.0. In `The Raven.mp3`, which has a constant bit rate and no length header, Firefox
was 1.1 seconds early at 500 seconds. As stream copies in MP4, made with the options of `AudioRenditionExecutor`, both
files started within 0.4 seconds of the place.

- **What the server does about it.** A stream copy in MP4 lists the place of every packet, so all players above find the
  place in it. Browsers and Android get one for each MP3 file of a book or an episode that has a variable bit rate or no
  length header ([Books and episodes](../contexts/media.md#books-and-episodes)). The copy of an MP3 file of twenty hours
  and 969 MB took 22 seconds.
- **Low sampling rates:** MP4 has no name for MP3 at 8, 11.025 and 12 kHz, which old recordings of speech have, and
  FFmpeg refuses the copy unless it is told `-strict unofficial`. Measured on 2026-12-30 with such copies of one hour,
  Chromium, Firefox, WebKit and Media3 played all three rates and were at most 0.2 seconds away.
- **When a copy fails,** the original is delivered, because wrong places are better than silence.
- **mpv** finds the place in any MP3 file by reading it from the beginning: 27 to 31 MB for a place near the end of the
  files here, against less than 1 MB in the stream copy.
- **WebKit** is the GStreamer build of Playwright in its Linux image. Safari has a player of its own and was not tried.
- **Media3** was measured with the app's own `Media3Player` on an emulator with Android 16.

## What the web player makes of them

Measured on 2026-12-30 with the player itself: Chromium and Firefox of Playwright 1.64.1 on the host, WebKit in its
image. The sound was recorded behind the two audio elements.

| | Chromium | Firefox | WebKit |
|---|---|---|---|
| Sound at 50:00 in the stream copy of the first file of the table above | 3000.0 s | 3000.1 s | 3000.0 s |
| The same for the second file | 3000.0 s | 3000.0 s | 3000.0 s |
| Longest silence between two files of a book, at 1.5 times | 31 to 34 ms | 12 ms | 9 to 17 ms |
| An MP3 file without a length header, at 1.5 times | Plays to its end | Plays to its end | Plays to its end; a minute took 40 s |

The silence was measured between WAV files, which have none of their own. An encoder of MP3 or AAC adds some.

- **WebKit plays a file at normal speed while the server still converts it,** although its element names the raised rate.
  Chromium and Firefox keep the rate. A complete file plays at the raised rate in WebKit too.
- **WebKit shows a time about one second ahead of the sound** when the sound goes through Web Audio.

Safari was not tried.

## How long a conversion takes

A file that a browser cannot decode is converted as a whole, and the worker breaks a conversion off after an hour. These
are the times of a Ryzen 7 5800X3D on 2026-12-29, with the FFmpeg 8.1.4 of the test image, the arguments of
`AudioRenditionExecutor` and one thread for each conversion, three or four of them at a time. The sources were WMA files
of 10 and 20 hours at 44.1 kHz in stereo, made of a LibriVox chapter that repeats.

| Encoder | 10 hours at the highest rate | 20 hours at 128 kbps | Hours of audio in an hour, at 128 kbps |
|---|---|---|---|
| Opus | 394 s (256 kbps) | 882 s | 82 |
| AAC, Bånder Audio Core | 633 s (320 kbps) | 1,370 s | 53 |
| AAC, fdk-aac | 2,408 s (320 kbps) | not run; one hour took 220 s, so about 4,400 s | 16 |
| MP3 | 1,097 s (320 kbps) | 2,369 s | 30 |

`SpokenConversion` converts to 128 kbps and refuses what is longer than 20 hours for Opus and 10 hours for AAC and MP3.
Every browser of the table above decodes Opus. The longest files need a server with a quarter of this speed for Opus, a
fifth for Bånder Audio Core, a third for MP3 and two thirds for fdk-aac. FFmpeg's own AAC encoder was not measured. A
conversion that takes over an hour fails, and the file then cannot play there.
