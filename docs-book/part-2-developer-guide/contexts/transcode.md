# Transcode

`src/Transcode/` transcodes video to CMAF with FFmpeg. It is the most infrastructure-heavy context in the codebase: it manages long-running encoding jobs, produces HLS v6 and DASH manifests, keeps a seek-aware segment priority queue, and hands FFmpeg commands to the worker deployment pair, where the execution unit runs the native encoder.

## Lifecycle

A transcode runs across the web application, PostgreSQL, the worker deployment pair and shared storage; no Messenger message carries it, and the web request starts no encoder.

```mermaid
flowchart TD
    accTitle: From a session request to served segments
    accDescr: The web request commits the transcode session and its execution request in PostgreSQL. The control unit claims the request when a media job slot is free and sends bounded native requests to the execution unit over the private IPC socket. FFmpeg writes the generation directory on shared storage, the child persists job state with fenced writes, the web application serves the published files and the browser rereads after a change hint.
    subgraph web[Web application]
        request[Session request]
        delivery[Served segments]
    end
    subgraph pg[PostgreSQL]
        runtime[(Execution request)]
        jobs[(Job state)]
    end
    subgraph control[Control unit]
        coordinator[Media coordinator] -->|Free slot| child[Media job child]
    end
    subgraph execution[Execution unit]
        daemon[Native daemon]
    end
    subgraph storage[Shared storage]
        generation[(Generation directory)]
    end
    request -->|Transaction| runtime
    runtime -->|Pending| coordinator
    child -->|Lease| runtime
    child -->|IPC socket| daemon
    daemon -->|FFmpeg| generation
    child -->|Fenced writes| jobs
    generation --> delivery
    jobs --> delivery
    jobs -->|Hint| browser[Browser]
    browser -->|Reread| delivery
```

## Domain Models

### Aggregate Roots

| Root | Description |
|------|-------------|
| `TranscodeJob` | A single encoding job with status, progress tracking, and quality tier |
| `TranscodeSession` | A live transcoding session with real-time state, priority, and lifecycle |

Each root keeps its fields in a state object, `TranscodeJobState` or `TranscodeSessionState`, which its private constructor, `create()` and `reconstitute()` share, as the project's aggregate root convention requires.

### Value Objects

| Type | Kind | Description |
|------|------|-------------|
| `SegmentMetadata` | Value object | Metadata for an encoded segment (index, duration, size, keyframe, encoding time, and completion timestamp) |
| `QualityTier` | Value object | Quality ladder definitions (resolution, the bitrate `libx265` gets, HEVC codec parameters) |
| `AudioProfile` | Value object | Audio encoding settings (codec, bitrate, channels) |
| `LoudnessStandard` | Enum | Audio normalization targets (e.g., EBU R128) |
| `SessionState` | Enum | `Pending`, `Preparing`, `Active`, `Paused`, `Completed`, `Failed`, `Cancelled` |
| `SessionPriority` | Enum | Session priority for the segment queue (`Critical`, `High`, `Normal`, `Low`, `Bulk`) |
| `TranscodeStatus` | Enum | Job status values |
| `VideoProbeResult` | Value object | Parsed output from FFprobe |
| `AudioStreamInfo`, `SubtitleTrackInfo` | Value object | One audio or subtitle stream FFprobe found, with its language, codec and default flag |
| `ColorSpace` | Value object | A source's color primaries, transfer and matrix, read from FFprobe |
| `EncoderProfile` | Value object | The hardware or software encoder configuration `HardwareCapabilitiesProber` qualified, and the factor by which its streams' bitrates differ from the tier's. `scripts/stream-calibration/` holds the tools that measured the factors |
| `HardwareAccelerator` | Enum | `None`, `Nvenc`, `Vaapi`, `VideoToolbox`, `Qsv`, `Amf` |
| `ToneMapMethod` | Enum | HDR tone-mapping method: `Hable`, `Reinhard`, `BT2446`, `None` |
| `AacImplementation` | Enum | The `transcode.aac_implementation` setting (see [Ports](#ports)) |
| `PresentationSelection` | Value object | The presentation an encode produces: mode, source hash, selected video and audio streams, output container and encoding fingerprint |
| `StreamType` | Enum | `Video`, `Audio`, `Subtitle`, each encoded separately |

## Domain Services

| Service | Purpose |
|---------|---------|
| `QualityLadder` | Defines the available quality tiers and their encoding parameters |
| `AudioProcessingRules` | Rules for audio encoding, normalization, and loudness targeting |
| `VideoProcessingRules` | Video encoder flags for software and hardware encoders including VVC, GOP sizing, RFC 6381 codec strings, and HDR tone-mapping rules |

## Commands & Handlers

| Command | Handler | Purpose |
|---------|---------|---------|
| `CreateTranscodeSessionCommand` | `CreateTranscodeSessionHandler` | Start a new transcoding session |
| `PauseTranscodeSessionCommand` | `PauseTranscodeSessionHandler` | Pause an active session |
| `ResumeTranscodeSessionCommand` | `ResumeTranscodeSessionHandler` | Resume a paused session |
| `CancelTranscodeSessionCommand` | `CancelTranscodeSessionHandler` | Cancel a session and clean up resources |
| `UpdateTranscodeSessionCommand` | `UpdateTranscodeSessionHandler` | Update session state |
| `UpdateTranscodePositionCommand` | `UpdateTranscodePositionHandler` | Update playback position (drives the segment priority queue) |
| `FailInterruptedTranscodeSessionsCommand` | `FailInterruptedTranscodeSessionsHandler` | Mark non-terminal sessions for interrupted jobs as failed |
| `CleanupOrphanedJobsCommand` | `CleanupOrphanedJobsHandler` | Expire stale sessions, then remove stale or incomplete jobs; scheduled hourly on install |
| `ExpireStaleTranscodeSessionsCommand` | `ExpireStaleTranscodeSessionsHandler` | End the sessions of clients that left, through `StaleTranscodeSessionExpiry`; scheduled every minute on install. Every session untouched for 24 hours ends. Of the sessions touched since, it leaves out those whose execution has finished and asks Session's `PlaybackClientPresenceInterface` in one read which of the tabs named by the others' request identities have been unregistered for 60 seconds |
| `SweepTranscodeCacheCommand` | `SweepTranscodeCacheHandler` | Sweep idle video and audio rendition cache directories by TTL and LRU size budget, and the files of disc menu sessions no worker can run again; fail the menu and title sessions whose worker's lease lapsed, then delete the disc menu sessions that failed or closed more than a day ago, each in statements of 1,000 rows; scheduled daily at 04:30 UTC on install. `app:transcode:cache-sweep` calls the handler's `sweep()` with its own options, and its dry run fails and deletes no session |

## Ports

This context defines the following port interfaces, among others:

| Port | Purpose |
|------|---------|
| `FFmpegPortInterface` | Video probing, loudness analysis, audio-only fMP4 encodes and subtitle extraction |
| `TranscodeJobPortInterface` | Job lifecycle operations |
| `TranscodeSessionPortInterface` | Session lifecycle operations |
| `SegmentCachePortInterface` | In-memory caching of encoded segments |
| `TranscodeStoragePortInterface` | Persistent storage of segment files |
| `TranscodeStreamingPortInterface` | Streaming segment delivery to clients |
| `StreamAuthPortInterface` | Stream signing/authentication |
| `AudioRenditionPortInterface` | Cached on-the-fly audio transcoding of a track to a format and bitrate; published to Media through the `Transcode Audio Rendition Contract` Deptrac layer with `AudioRenditionFormat`, `AudioRenditionFailedException` and `TranscodeSettingDefinitions` |
| `PdfDocumentPortInterface` | Page sizes, text, a cover, page pictures and words with their places of an untrusted PDF, and the words that Tesseract reads from the picture of a page, from Poppler's programs and Tesseract under the [disc runtime's confinement](../../../packages/baander-disc-runtime/README.md#confined-programs-for-documents); published through the `Transcode Document Contract` Deptrac layer. Every answer carries a `DocumentOutcome`. `LimitReached` stands for a run past its time, memory or file size or past 256 MiB in its scratch folder, a document of more than 10,000 pages, text past 8 MiB or five minutes, a cover of more than 10 million pixels and a page picture of more than 50 million |
| `ComicArchivePortInterface` | Page sizes in pixels, the bytes of `ComicInfo.xml`, a cover and page pictures of an untrusted comic, from `baander-comic` and FFmpeg under the same confinement; see [Pages of Comics](#pages-of-comics). In the same Deptrac layer, with the same `DocumentOutcome` |
| `PagePicturesInterface` | The picture of one page of a PDF or a comic at a width of 1,600 or 2,400 pixels, or of 240 for an overview, drawn on request; see [Page Pictures](#page-pictures). In the same Deptrac layer |
| `PageWordsInterface` | The words of one PDF page with their boxes, lines and blocks, read on request; see [Page Words](#page-words). In the same Deptrac layer |
| `BookDocumentPortInterface` | What an untrusted EPUB book says of itself, its contents, the text of its sections and its cover; see [Books](#books). In the same Deptrac layer, with the same `DocumentOutcome` |
| `PreparedBooksInterface` | The files that a client shows of a book, rebuilt from what is allowed when somebody opens it; see [The prepared form](#the-prepared-form). In the same Deptrac layer |

The `AacImplementation` value object maps the `transcode.aac_implementation` setting to FFmpeg's codec names (`libbac`, `libfdk_aac`, `aac`). `AudioRenditionExecutor` reads the setting per rendition and probes the source codec; `CreateTranscodeSessionHandler` reads it once and stores it in the session's `DesiredTranscodeState`, from which every FFmpeg spawn of that session takes it. `SegmentEncoder::buildStreamArgs` forces the selected decoder on the mapped AAC audio stream and names the selected encoder; without an implementation it emits the built-in codec, which is what `EncodePresentationIdentity` hashes, so the identity is the same for all three. `AacImplementationProbe` lists the implementations the binary offers once per job and refuses an unavailable selection before the spawn.

## Audio Renditions

Media's `GET /api/stream/track` streams a track transcoded to Opus, AAC or MP3 when the request names a `format`. Media checks library access and reads the system settings `transcode.enabled` (off by default) and `transcode.max_bitrate` (kbps, default `320`) on every request; `TranscodeSettingDefinitions` contributes both, plus `transcode.aac_implementation` (default `bac`), which Transcode reads when it encodes AAC. With transcoding off, a request with a format is `403` and no encode starts. Otherwise Media caps the requested bitrate at the maximum, or uses the maximum when none is requested, and calls `AudioRenditionPortInterface::open()`. `AudioRenditionFormat::supportedBitrate()` then snaps the bitrate down to the highest step of `BITRATE_LADDER` that the format supports (seven steps from 64 to 320 kbps; Opus at most 256 kbps), limiting each format to at most seven bitrate choices.

`AudioRenditionCache` admits durable work through `AudioRenditionRuntimePort`.
The runtime key includes the track, format, bitrate and source signature. The
signature fingerprints the resolved source path, modification time and size, so
a repaired source rename selects a separate rendition even when the track ID and
file metadata stay unchanged. The output root is
`audio-renditions/<track>/<signature>/` under the transcode storage root. Repeated
requests for the unchanged source reuse that identity. This is a path and metadata
fingerprint; it does not detect a same-path replacement that preserves both size
and modification time.

Songs are asked for by the request that streams them: `open()` and `openCopy()` admit
the work and wait for it. A file of a book or an episode is prepared by the negotiation
of its delivery. `prepare()` and `prepareCopy()` queue the work and return at once, and
the stream routes call `openPrepared()` and `openPreparedCopy()`, which wait for such
work and answer null when there is none. Neither begins anything.

### Waiting for a rendition

A request waits up to 60 seconds for the first bytes of an encode, or for the whole of a
copy. It looks at the files of the expected attempt every 50 ms and at the row about once
a second, and output brings the next look at the row forward. The row alone says whether
the output counts. A reader of a running encode looks at the row about once a second too,
and at once when the file has got its final name. After each look `PooledDatabase` takes
the connection back, as it does for [page pictures](#page-pictures), so neither ten
listeners who wait nor an hour of streaming uses up the connections of a web worker.

### The queue

`requested_at` says when somebody last asked for the work. A waiting request writes it
with each look at the row, and a negotiation with each answer. The worker first takes
what was asked for within the last 30 seconds, in the order in which it was queued.
What was left follows, the latest first. `MediaWorkerRunner` removes at most once a
minute what nobody has asked for within an hour. Work that a worker holds stays.

A song takes seconds to convert, and a book up to an hour. Two rules keep the songs
moving:

- A member has at most two unfinished conversions of books and episodes.
  `requester_user_id` names the member until the conversion ends. One that is queued
  and was not asked for within 30 seconds makes way for a new one; one that runs does
  not. A copy counts for nobody.
- A conversion of more than ten minutes of audio does not take the last free audio
  slot. The row has the length for books and episodes only (`length_ms`), so a song never
  counts as long. A deployment with a single audio slot runs long ones there, because
  they could run nowhere else.

`enqueue()` locks the member's row in `users` before it counts, so that two requests of
one member take turns. The deletion of an account takes the same row first, and then
clears `requester_user_id`.

### Attempts

The media worker discovers committed pending admissions and claims an execution
generation. `AudioRenditionExecutor` verifies the source signature before encoding,
holds the rendition's filesystem lock and delegates FFmpeg to native execution.
Each generation writes its own `.part` file, then renames it to the final file while
holding durable ownership. A busy filesystem lock defers the attempt. An expired
claim can be recovered in a new generation; stale workers cannot publish its
output. Encoding requires the separately deployed media worker, including for
requests made outside Swoole.

A complete rendition is served as a file with Range support. Otherwise the request
waits for its accepted generation to produce bytes and returns a progressive stream
with `Accept-Ranges: none`. The reader remains pinned to that generation and rejects
ownership loss. A failed encode or startup timeout raises
`AudioRenditionFailedException`, which Media maps to HTTP `500` for a song and `409`
for a book or an episode.

A failure is final when the file is at fault: FFmpeg or FFprobe failed on a source that
can be read, or the source is not what the import found. One without the selected AAC
implementation stays until another one is selected. Another attempt follows a full
disk, a source that cannot be read, a run past its time and a killed process
(`failure_retryable`). A request for a song makes that attempt at once. A negotiation
makes it a minute after the failure at the earliest and reports the failure until then,
because a client asks again every few seconds.

`SweepTranscodeCacheHandler` treats `audio-renditions/<track>` as one cache unit
under the same size budget as video directories. It stays for at least 14 days after its
last use, because a book is heard over weeks. Delivery records the use as the file's
access time, to the hour. The modification time stays as it is: it is the `Last-Modified`
of the response, and a player that sends another one in `If-Range` gets the whole file
instead of the bytes it asked for.

A rename can leave the previous completed output until that sweep removes it. If a
completed file has been evicted, the next request for the song, or the next negotiation
for a book, queues the observed completed generation again, and a worker rebuilds it
from the same source.

## Page Pictures

`PagePicturesInterface::page()` answers the path of a JPEG of one page of a PDF or a comic. The web server draws nothing. It queues work in PostgreSQL and waits for the file, as it does for an audio rendition.

A picture is `page-pictures/<first two of key>/<key>/<width>/<page>.jpg` under `CONVERT_STORAGE_PATH`, moved there in one step. The key names a file within its library: Reading takes 16 hex digits of a SHA-256 over the library's id, the hash that the library scan computed, and a number that goes up when pages are drawn in another way. The pictures of any run and of any copy of the file in that library are interchangeable, and no library shows a picture drawn from another one's file. A picture that is there is served without a look at the queue.

One job draws a batch of eight pages, or of 24 at 240 pixels, where the start of a job costs more than its pictures. `BatchWait` admits the batch that holds the page. Once a reader has one of the last two pages of a batch, `PagePictures` admits the next batch too, unless it is complete. A page that is asked for at a width for reading also brings the small pictures of up to 240 pages from that page on, when its own one is missing. The apps show one enlarged while the page is being drawn.

`PagePictureBatches` keeps one row per batch in `page_picture_batches`. A claim lasts 15 seconds, and the job renews it each second. A drawn batch loses its row and a stopped one returns to the queue. A failed one keeps its `DocumentOutcome` until a request reopens it, and of several readers who found one failure only the first does. A batch whose job died stays claimed until its lease ends, and is claimed again. `lost_claims` counts these deaths: a job that dies stops the media worker and with it what others play, so after the third in a row the batch fails, and no request reopens it until its row goes after a day. A request or an admission that finds its batch pending takes the file's path, size and time over.

The column `waiting` holds an entry for each request that waits for a page of the batch: a token, the page, and the time of its last mark. A request adds its entry also while the batch is being drawn, marks it about once a second, and removes it when its page is there, when the batch fails, or when its client has gone. An entry without a mark for five seconds counts for nothing and goes with the next write, so a web worker that died leaves no reader behind. A request that ends after 20 seconds leaves its entry, because the web app asks again within those five. A batch that nobody ever asked for, one drawn ahead, has null in the column.

All readers of a batch and its job write one row. Every step is a single statement without a transaction, so no lock outlives a statement. A query that waits for a lock would stop every request of its web worker, because the PostgreSQL I/O of a Swoole worker does not yield. A waiting request therefore passes over a row that another session holds (`SKIP LOCKED`), reads it instead, and writes its mark at its next look.

The worker first takes the batches that a request waits for, those at the widths for reading and those for words before the small pictures of an overview, and each kind in the order in which it was queued. The batches ahead follow, again the widths for reading first and then the small pictures, and those whose readers left come last, beginning with the one that was queued last. When it looks for work, at most once a minute, `MediaWorkerRunner` removes the batches that have been queued for an hour and that nobody waits for, and the failures older than a day.

A page that a reader waits for comes before all work that nobody waits for. `BatchTurn` holds to this while a batch is drawn: after each published page, and four times a second in between, it asks the queue which pages of its batch requests wait for, and whether a request waits for a batch that could be claimed instead. When somebody waits for a missing page of this batch and nobody for the one in work, the run ends and the next one begins with that page. When nobody waits for a missing page of this batch and somebody for another batch, the job puts its batch back, keeps the finished pages, and ends, and the worker starts a job for the other one. A batch that a reader waits for never gives way, so two readers cannot keep each other from their pages. A book has one result and gives way to nothing once its preparation has begun.

`WaitingClient` tells a request that its client has gone. It asks the server for the connection that `ConnectionOfRequest` keeps with each request. nginx closes its connection to the web server when a browser gives a request up, and the request ends at its next look for the file. Without this, every page that a reader leafed past would be drawn before the one in sight. For the same reason the web app asks for the pages around the shown ones only when those in sight are there.

`PagePictureExecutor` draws the pages that readers wait for, then the rest from the first of these to the end of the batch, then the pages before it, and publishes each page as soon as it is complete. Before each run and each publication it compares the file's size and modification time with those that the scan recorded. If they differ, it publishes nothing more and fails the batch without a `DocumentOutcome`; the pages can be drawn again after the next scan. A `pdftoppm` run ends after 30 seconds and keeps the pages it finished. As long as a run finished one, another follows for the rest, so a slow server draws a batch in several runs. A run writes into `page-pictures/scratch`, because the job runs in the control unit and the program in the execution unit, and the two share no temporary folder.

A request looks for its file every 50 ms and at its row about once a second. It ends with `PagePictureFailedException` when the batch fails while it waits, and with `PagePictureBusyException` after 20 seconds, before the web app gives the request up at 30; the batch stays queued, and the web app asks again for up to a minute.

A web worker has few database connections, three in the smallest preset, so a request must not keep one while it waits. After each look at the row, `PooledDatabase` gives the request's entity manager, connection and event manager back to their pools. The next query of the request borrows them again, and entities loaded before are detached. The other pooled services of the request, such as the request stack and the security token, stay with it.

After a batch that is drawn or failed, `PagePictureFiles` adds up the folder, the words of pages included. Beyond `reading.page_cache_gib` (default 5) it deletes the pictures unread for longest until 90 percent of the limit is left. A picture's modification time says when it was read, to the hour. A response sends the open file, so a deletion does not disturb it. The sweep of the transcode cache leaves the folder alone.

On 29 December 2026, the production kernel, the media worker and the image's Poppler 25.03 drew three magazines of 28, 61 and 201 MB on a desktop with 16 threads, which ran other jobs at a load of 5 to 16. The media worker started the job after 3 to 250 ms, the job claimed its batch 0.4 to 0.75 seconds later, and the page followed 0.4 to 0.7 seconds after that at 1,600 pixels. A reader therefore had page 1 or page 40 after 1.0 to 1.3 seconds, and all eight pages after 3.5 to 5.3. At 2,400 pixels the page came after 1.6 to 2.6 seconds and the batch after 6.6 to 12.2. The cover of the largest file took 5.6 seconds at 1,600 pixels: it holds two CMYK pictures with soft masks, which Poppler converts pixel by pixel at any width. `pdftoppm` alone drew the first pages of 54 other magazines in 0.1 to 1.3 seconds each.

On 1 January 2027, a browser jumped to ten pages that were not drawn yet, in three magazines in a development preview on the same desktop. Before batches gave way, a page came after 5.4 seconds in the median and 10.2 at most, at a load of 17 to 23. Since then it has been 1.2 and 2.1 seconds, at a load of 10. When somebody leafed through 15 pairs of pages in two seconds, the pair where they stopped came after 27.8 seconds before and about 2 since.

### Pages of Comics

A comic is an archive with a picture for each page. `PagePictureExecutor` tells it from a PDF by the first bytes of the file, and `ComicArchive` draws it. Queue, batches, files and widths are those above.

`baander-comic list` names the entries of the archive, and `ComicEntries` makes the pages of them: the files whose extension is that of a picture, without hidden ones and those that macOS adds, ordered folder by folder with numbers compared as numbers. The import and each batch make this list anew, so a page number means the same entry in both. `baander-comic extract` then writes the pages of the batch into the scratch folder, as many as fit into three quarters of its limit, and FFmpeg turns one after the other into a JPEG. Each drawn page is published and each unpacked one deleted before the next part. An archive that is compressed as a whole is read from its start for each part. A part has two minutes, a page 30 seconds, and all pages of a batch together two and a half minutes, because they hold the only slot that draws pages. Behind a damaged entry the reader goes on, in a new run where the archive ends for libarchive there.

FFmpeg gets the demuxer that belongs to the signature of the picture, not to its name, so no picture can pose as a playlist. It draws no page wider than it is, so a narrow page answers a request for 2,400 pixels with fewer. A page with transparent places lies on white, and a photo that says how it is to be turned stands upright. A very large page is drawn smaller, so that FFmpeg stays at about 440 of the 512 MiB that the launcher allows: it needs about 65 MiB, 3 or 4 bytes for each pixel of the page and 10 for each that it draws, or 20 on white. A page of 1,600 by 28,000 pixels becomes 1,216 by 21,282, or 782 by 13,684 with transparent places. A cover holds at most 8 million, because the import decodes it in its own memory. A page over 64 MiB is not drawn, nor is an animated WebP or a TIFF with JPEG data, which FFmpeg does not read.

A page that cannot be drawn ends nothing: the executor asks for all missing pages of the batch at once, in the order above, and the batch fails with its reason after all others are published. A PDF batch ends at such a page, because one run of `pdftoppm` draws several.

The import reads the size of a page from the first 128 KiB of its picture. Where they do not hold it, it reads the whole picture, and asks ffprobe for the size of a JPEG XL, which PHP does not know. PHP and FFmpeg get only files that begin like a picture. After five minutes the pages that are left stay unmeasured. A page that nothing can measure has the size 0 by 0, and clients give it the usual shape.

On 31 December 2026, in the CI image on a desktop with 16 threads that ran other builds, the import read a RAR archive of 165 MB with 579 pages in 1.7 seconds. Its first page followed after 0.3 seconds, eight pages of 2,024 by 2,892 pixels at 1,600 after 0.9, and 24 at 240 after 1.5. FFmpeg drew pages of up to 8,000 by 12,000 pixels within the 512 MiB of the launcher.

### Page Words

A comic has no words, and none are recognized on it.

`PageWordsInterface::words()` answers the words of a page in reading order, each with its box, its line and its block. They take the way of the pictures: a batch in `page_picture_batches`, here with no `width` and with `words` in its key, a job on the page slot, and a file per page, `page-pictures/<first two of key>/<key>/words/<page>.json.gz`.

A batch holds 50 pages. `pdfinfo` gives the sizes of its pages and `pdftotext -bbox-layout -cropbox` the boxes. The boxes are those of the page as `pdftoppm` draws it, cropped and turned. The page size in the same output is that before the turn, which swaps width and height for a quarter turn, so the shares of the page are taken from the size that `pdfinfo` gives. `PlacedWords` reads the output by the line and keeps at most 5,000 words of a page. A box has the height of the font, so the boxes of large headlines overlap those of the lines beside them.

All words of a run are ready at its end. Each page that a reader waits for therefore has a run of its own before those for the rest of the batch, and a page that no program can read fails the batch without taking the words of the requested ones along. A page without words has a file with an empty list, and is not read again.

In 55 magazines, `pdftotext` took 0.2 seconds for 50 pages, 0.4 at most. The middle page has 316 words, which take 2.6 KB, and the fullest 3,407 with 18 KB.

### Recognized Words

`PdfDocumentPortInterface::recognize()` answers the same for a page whose text the file does not hold. `pdftoppm` draws the page as a grey picture of 200 dots per inch, with the options of the page pictures, so that the boxes fit the page as readers see it; a page of more than 15 million pixels is drawn smaller, because the launcher limits a written file to 16 MiB. Tesseract reads the picture under the same `confine` mode, with the picture as its one file and the scratch folder to write to. The launcher starts it at niceness 19, and `OMP_THREAD_LIMIT` keeps it to one thread. `RecognizedWords` reads its table and leaves out words of which the program is less than 60 percent sure.

A failure of Tesseract is answered as a limit and not as a damaged page: the server drew the picture, so the fault is seldom in the document.

Nothing is queued or cached here. The caller, [Reading](reading.md#recognized-pages), stores the words, which take seconds to make.

These figures decided the settings. The first four rows compare words of three letters or more with the text layer of 48 magazine pages, one of which stands upside down and is not read; Tesseract 5.5.0 ran on one thread per page, twelve pages at a time on 16 threads:

| Resolution and languages | Found | Right | Seconds for the middle page |
|--------------------------|-------|-------|-----------------------------|
| 300 dpi, Danish and English | 90.7 % | 94.4 % | 5.1 |
| 200 dpi, Danish and English | 89.1 % | 94.1 % | 4.2 |
| 200 dpi, Danish | 90.1 % | 95.9 % | 3.8 |
| 200 dpi, all five languages | 90.1 % | 94.6 % | 5.4 |
| The same without the upside-down page, words of 60 percent and more | 91.3 % | 95.6 % | |

Of 60 pages without any text, 33 have more than 100 words, and the slowest took 18 seconds. On 60 pages with 1 to 40 words in their text layer, Tesseract found no more than the layer has. Memory stayed below 200 MB.

## Books

An EPUB book is a ZIP archive with a small website in it: XHTML documents, style sheets, pictures and fonts, and a package document that names them and their reading order. Anybody can have written one, so no client opens it. `BookArchive` answers the import with facts (`BookDocumentPortInterface`) and rebuilds the book for the clients (`PreparedBooksInterface`).

### Reading a book

Two programs read a book, both under the [disc runtime's confinement](../../../packages/baander-disc-runtime/README.md#confined-programs-for-documents). `baander-comic` lists the archive and unpacks it by the numbers of its entries, after `BookArchive` has seen the signature of a ZIP. PHP then reads what was unpacked: `bin/book-reader.php`, started without the settings and extensions of the image, sees its own code and the scratch folder, and nothing else. It runs in a process of its own because the parsers of XML and HTML take their memory outside of PHP's limit, and a hostile file can end the process. The launcher holds it to 512 MiB of private memory, of which PHP itself takes at most 256. When the process ends at a limit or crashes, the answer is `LimitReached` or `Damaged`, and the caller goes on. Something that the reader does not expect makes the book `Damaged` too and is logged as an error. A file that could not be written says nothing about the book: the caller throws.

A book that had found a fault in a parser could write what it likes into the answers, and the process that reads them is an import, or the media job, whose end stops playback for everybody. 4 MiB of JSON can become 230 MiB of arrays. `Answers` therefore takes the answers line by line, with a limit on the length and the number of the lines, and the text of a section is not JSON but as many bytes as its line says.

| Limit | Value |
|-------|-------|
| Files in an archive, and entries of the reading order | 10,000 |
| The list of an archive's files, which comics have too | 24 MiB |
| A document, a style sheet or a drawing | 4 MiB |
| All of them together | 64 MiB, and 32 MiB of text without the markup for the import, which holds it in memory |
| A picture or a font | 64 MiB; a larger one is missing in the book |
| All pictures and fonts of a prepared book | 1 GiB |
| A run of the reader | 2 minutes |
| The preparation of a book | 2.5 minutes, because it holds the only slot that draws pages |

The classes below `Infrastructure/Book/Reader` run in that process and use nothing of the application or its packages. `Package` reads the package document in the words of EPUB 2, EPUB 3 and calibre, and `Contents` the navigation document, or the NCX, or else the headings of the text. Names are found as they are written, percent-decoded, or in other capitals. An entry of the reading order that has no form which a browser shows, or whose file is not there, is no section and takes no number. `Protection` tells scrambled fonts, whose two methods keep the key in the book, from protected files: a book with a protected document is `Encrypted`, and its statement is filled in nevertheless. A protected or missing picture is only missing, and so is a style.

The spine says which way the pages turn. Where it says nothing, `Language` decides by the language of the book: Arabic, Hebrew, Persian, Urdu and some others turn from right to left, unless the tag names another script, as `ar-Latn` does.

A part of the text that got lost makes the book `Damaged`, since a reader would not notice it: when the archive was cut, or when a document was unpacked shorter than the archive says. A ZIP ends with its directory and a record of where that is, so one without them was cut; what is left of it can still say which book it is. In a whole archive a file that the reading order names and that is not there was forgotten by the publisher, and the book opens without it.

The file is decoded by its byte order mark, then by its XML declaration, then as UTF-8. The names of old encodings mean what they mean to browsers: `gb2312` is read as GB18030, `Shift_JIS` as CP932, `euc-kr` as CP949 and `iso-8859-1` as Windows-1252. `Markup` takes the document type off and turns named entities into characters before it parses, so an entity can neither grow nor name a file. A document that is no well-formed XML goes to the HTML parser.

### Places and characters

A place in a book is a section and a character in it. `CharacterCount` counts the text below `body`: a run of tab, line feed, form feed, carriage return and space is one character, across elements too, and none at the start; the contents of `rt` and `rp` are left out; and each `img`, outermost `svg` and outermost `math` is one character, U+FFFC in `BookSection::$text`. Everything else counts by its code points, without normalization. The clients count by the same rule in what they show, and `tests/Fixtures/Books/character-count.json` holds both sides to it. `PreparedBooksInterface::VERSION` goes up when the rebuilding changes what a section holds.

### The prepared form

A prepared book is a folder with `<number>.xhtml` for each section, `s/<number>.css` and `r/<number>.<extension>` for pictures and fonts. All addresses in it are relative.

`SectionWriter` cleans nothing in place. It writes a new document from the nodes that `AllowedNodes` names for XHTML, SVG and MathML. Scripts, event attributes, frames, embedded objects, controls, comments and unknown attributes are not among them. An unknown element leaves its contents to its parent, so what a book offers in place of a film or a script shows. A link to another section becomes `<number>.xhtml#id`; a link to the web or a mail address keeps it in `data-outside` and has no `href`, and any other scheme is dropped. An animation in a drawing cannot change an address or a style. A section in a language from right to left that gives neither its `html` nor its `body` a direction, by `dir` or by a style, gets `dir="rtl"` on `body` when most of its letters go that way.

A drawing can repeat its parts: `use`, masks, clip paths, patterns and markers show what they name, and a part can name others. Nine groups that each show the one before ten times are a thousand million elements, and the browser hangs. `DrawingParts` counts what each part takes, whether an attribute, a `style` or a rule of a sheet names it. A part that takes more than 10,000 elements, or that shows itself, loses its id, so that nothing can show it; so do the costliest ones when all that is named in a document takes more than 100,000. Gradients and filters are drawn once for each use and do not count.

`StyleRewriter` reads styles into the tokens of CSS Syntax 3 and writes them anew from these, so an escaped name is the name that it stands for. An address survives where it names a file of the book. A declaration with a function that is not on the list is left out, among them `image-set()`, `src()` and an `attr()` with a type. An `@import` is replaced by the sheet in its conditions. The rewriting also makes the sizes follow the reader:

| In the book | In the prepared form |
|-------------|----------------------|
| `font-size` and `line-height` in `px`, `pt` and other absolute units, and named sizes | `rem`, with 16 pixels to one |
| The font size of `html` or `:root` | Left out, because the client sets it; `rem` and what `body` measures against the root are multiplied by it |
| `vw`, `vh`, `vmin`, `vmax` and their variants | Multiples of `--book-width` and `--book-height`, one percent of the page's width and height, which the client sets |
| Page breaks | Column breaks. A forced one is written twice, `page` and then `column`: Firefox does not know `column` for `break-before` and `break-after` and keeps `page`, which the engine of the clients carries out itself, while other browsers take the last value |
| Properties with the prefix `-epub-` | Their standard names |

Styles of drawings keep their lengths, since a drawing grows as a whole.

`PreparedBooks` works as the [page pictures](#page-pictures) do, on the same queue and the same slot. A book is a batch of its own kind in `page_picture_batches`, told by `book` in its key, and a request waits up to 20 seconds for its folder. `PagePictureExecutor` prepares the book in the scratch folder and moves it to `prepared-books/<first two of key>/<key>-<version>` in one step, so a book is there whole or not at all. `file()` takes only names that the prepared form can have. Beyond `reading.book_cache_gib` (default 5), `PreparedBookFiles` deletes whole books, those unread for longest first, until 90 percent of the limit is left; the book read last stays whatever its size is. Folders of an older version go with the next eviction.

On 31 December 2026, in the CI image on a desktop with 16 threads that ran other jobs, the import read an ordinary novel in 35 to 130 ms, and _War and Peace_ with 3.2 million characters in 0.3 seconds. The longest book tried, 2,014 sections with 6.3 million characters, took about three seconds to read and four to prepare. A start of the confined PHP takes 17 ms. 4 MiB of nested elements end at the memory limit after 0.6 seconds.

## Domain Events

| Event | Trigger |
|-------|--------|
| `TranscodeJobCreated` | A new encoding job is created |
| `TranscodeJobCompleted` | An encoding job finishes successfully |
| `TranscodeJobFailed` | An encoding job fails |
| `TranscodeSessionAttached` | A client attaches to a transcoding session |

`TranscodeJobService` raises `TranscodeJobCreated`. No code raises `TranscodeJobCompleted`, `TranscodeJobFailed` or `TranscodeSessionAttached`; `TranscodeJobEventSubscriber` logs the first two, and Notification maps them to its background-jobs category.

## API Endpoints

Endpoints are split between session management and streaming delivery.

### Session Management

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/api/transcode/sessions` | List active transcoding sessions for the authenticated user |
| GET | `/api/transcode/sessions/list` | List all transcoding sessions for the authenticated user |
| POST | `/api/transcode/sessions` | Create a new session at a named tier or `source`; a quality the video cannot get answers `422` with reason `requested_quality_unavailable` |
| GET | `/api/transcode/sessions/{publicId}` | Get a single session |
| PATCH | `/api/transcode/sessions/{publicId}` | Update a session |
| PATCH | `/api/transcode/sessions/{publicId}/pause` | Pause a session |
| PATCH | `/api/transcode/sessions/{publicId}/resume` | Resume a paused session |
| POST | `/api/transcode/sessions/{publicId}/position` | Update playback position |
| DELETE | `/api/transcode/sessions/{publicId}` | Cancel a session |

### Job Management

| Method | Path | Purpose |
|--------|------|---------|
| GET | `/api/transcode/jobs` | List the caller's orphaned transcoding jobs in accessible libraries; an administrator sees every user's |
| GET | `/api/transcode/jobs/list` | List transcoding jobs for the authenticated user |
| GET | `/api/transcode/jobs/{publicId}` | Get the status of one of the caller's jobs; another user's job answers `404` unless the caller is an administrator |
| GET | `/api/transcode/jobs/{publicId}/metrics` | Encoding metrics of one of the caller's jobs, with the same `404` for another user's job |
| POST | `/api/transcode/jobs/cleanup` | Trigger orphaned-job cleanup |

### Streaming

| Method | Path | Purpose |
|--------|------|---------|
| POST | `/api/stream/sign` | Sign a master manifest URL for playback (token and DPoP proof required; library membership checked); a quality the video cannot get answers `422` with reason `requested_quality_unavailable`: a tier the source does not fit, a tier the quality policy or the worker's encoder does not take, or a `source` quality that cannot be encoded |
| GET | `/api/transcode/{videoId}/quality-ladder` | Available quality tiers (token and DPoP proof required; library membership checked) |
| GET | `/api/transcode/{videoId}/master.m3u8` | HLS master manifest (signed URL) |
| GET | `/api/transcode/{videoId}/manifest.mpd` | DASH manifest (signed URL) |
| GET | `/api/transcode/{jobPublicId}/tracks/{track}/media.m3u8` | HLS media playlist for the video or audio track (signed URL) |
| GET | `/api/transcode/{jobPublicId}/subtitles/{language}/media.m3u8` | HLS subtitle manifest (signed URL) |
| GET | `/api/transcode/{jobPublicId}/tracks/{track}/init.mp4` | Init segment for the video or audio track (signed URL) |
| GET | `/api/transcode/{jobPublicId}/tracks/{track}/segment.m4s?index={index}` | Media segment for the video or audio track (signed URL) |
| GET | `/api/transcode/{jobPublicId}/subtitles/{language}/{segment}.vtt` | Subtitle segment (signed URL) |
| GET | `/api/transcode/artifacts/{jobPublicId}/{generation}/master.m3u8` | Completed video HLS master playlist (`CompletedVideoController`, signed URL) |
| GET | `/api/transcode/artifacts/{jobPublicId}/{generation}/tracks/{track}/media.m3u8` | Completed video HLS track playlist (`CompletedVideoController`, signed URL) |
| GET | `/api/transcode/artifacts/{jobPublicId}/{generation}/tracks/{track}/init.mp4` | Completed video track initialization segment (`CompletedVideoController`, signed URL) |
| GET | `/api/transcode/artifacts/{jobPublicId}/{generation}/tracks/{track}/segment.m4s?index={index}` | Completed video track media segment (`CompletedVideoController`, signed URL) |

The live media playlist, init segment, media segment and subtitle segment routes take a required `generation` query naming the pinned transcode execution generation. The signed URLs in the master manifest carry it; a request without it answers `404`. Completed video artifact routes carry `{generation}` in the URL path.

The live routes require `{videoId}` and `{jobPublicId}` to be public IDs and `{language}` to be a source subtitle track key: `s<index>`, such as `s0`, for an embedded stream, or `x` and 32 hexadecimal characters for a sidecar file. `{segment}` is always `full`. The `security.yaml` rows that admit delivery without a token match the same patterns, so any other path under `/api/transcode/`, such as `/api/transcode/jobs/master.m3u8`, needs authentication.

A signed URL is not bound to the user who presents it, but it serves only while the owner of each job it names may still play the job's video. Each live manifest, segment and subtitle request checks that once, after the signature, through `LiveDeliveryAccessPort`; the master and DASH manifests check every job of their rendition set. A lost library, a disabled owner and a missing job all answer `409` (`Playback media is unavailable.`). The wait for a segment to be published re-resolves the job every 0.25 seconds without repeating the check. Completed video artifacts check the job owner the same way in `CompletedVideoDeliveryAdapter`.

## Cross-Context Relationships

| Direction | Context | Details |
|-----------|---------|---------|
| Depends on | Shared | `Uuid`, `PublicId`, `NativeExecutionClientInterface`, `Async`, `JobMonitoringMiddleware` |
| Depended on by | Party | Reads the transcode slots its members' playbacks hold through `PartyTranscodeSlotUsagePortInterface`, and ends the playbacks its grant no longer covers through `PartyPlaybackEndPortInterface` (the `Transcode Party Playback Contract` Deptrac layer); `PartyTranscodeSlots` implements both |
| Depended on by | Media | The track stream transcodes audio through `AudioRenditionPortInterface` and reads `TranscodeSettingDefinitions` keys (the `Transcode Audio Rendition Contract` Deptrac layer); playback delivery uses `MediaExecutionPolicyInterface`, `CompletedVideoArtifactPort`, `CompletedVideoDeliveryPort`, `CopyPresentationPortInterface` and `StreamAuthPortInterface` (the `Transcode Delivery Contract` layer) |
| Depended on by | Catalog | Ingest probes audio and video files through `AudioProbePortInterface` and `VideoProbePortInterface` (the `Transcode Probe Contract` layer) |
| Depended on by | Notification | Maps `TranscodeJobCompleted` and `TranscodeJobFailed` to its background-jobs category |
| Depends on | Catalog | Reads videos through `VideoPortInterface`; the worker, session start and completed-artifact reuse resolve the source file with an unrestricted scope, so a file that no longer resolves inside one of the video's libraries is refused |
| Depends on | Auth | `AuthenticatedUserIdentityInterface`, `UserIdentifierResolverInterface` |
| Depends on | Media | `PlaybackMediaAccessInterface` |
| Depends on | Party | When a request names a party and the caller's own libraries refuse the video, `AuthorizedPlayback` and `EncodePresentationAdapter` read `PartyPlaybackGrantPortInterface`, and `PartyTranscodeSlots` admits a party start only while one of the party's transcode slots is free (the `Party Playback Grant Contract` Deptrac layer) |
| Depends on | QoL | QoL contracts only. `TranscodeSessionSubscriber` injects `StreamAdmissionPortInterface` directly to evaluate stream admission and record completion; `QualityFilteringStreamingDecorator` wraps `TranscodeStreamingService` (decoration priority `-1`) to filter manifests by the allowed-tier contract; `QualityLadderPort` and `EncoderProfileFingerprintAdapter` implement QoL contracts |

## Infrastructure

### FFmpeg

The FFmpeg classes build commands and read their results. `ProcessExecutor` sends every command through the native execution client that the media job child configures at launch, so inside the worker pair a command runs only in the execution unit. A worker that requires native execution refuses to run a command locally; the local `proc_open` path exists for standalone tools.

| Component | Purpose |
|-----------|---------|
| `SegmentEncoder` | The stream encode's FFmpeg command, one process per tier that writes the fMP4 video and audio tracks: the encoder profile's flags, the tier's rate control, the video and audio filter chains, and the segment duration |
| `SubtitleAssetPreparation`, `SubtitleAssetWorker` | Extract a text track or font of a file when a player first asks for it, as a `PrepareSubtitleAsset` message, and cache it: 16 MiB a file, 256 MiB a video, 512 MiB together. `ListedSubtitleExtraction` reads a Matroska film's text tracks from the blocks its cue index lists: `MatroskaSubtitleExcerpt` copies them into a small Matroska file, which FFmpeg converts in the film's place. The selected track comes first, then the others, as far as the cache has room for them. The index counts as complete when it lists as many blocks as the statistics tags state, when mkvmerge wrote it and the tags state no number, or when FFmpeg wrote it and the film does not begin before time zero, because FFmpeg lists no block from there. Any other film is read whole, once for all text tracks, because their cues lie all along the file. Such an extraction may take the source's size at 10 MB/s, between 2 and 50 minutes, which stays under the transport's one-hour redelivery timeout; one that runs out of time is not retried. The [players wait](../development/video-playback-controls.md#audio-tracks-and-timing) for as long as it runs |
| `StreamBurnInFilters` | Draws one subtitle into a stream's picture after the tier's filters: a script through libass, or an image stream through `overlay`, read from 30 seconds before the start of a file. An image is scaled for each frame, because FFmpeg assumes a canvas until the first cue names its own. The filter graph names the picture first: with the subtitle first, FFmpeg 8.1 stopped answering in 16 of 120 runs of one command, against none of 300 |
| `FFmpegArguments`, `FFprobeArguments` | Literal argument lists for encodes, subtitle extraction and probes. `FFmpegArguments::inputClause()` writes every input: a format whitelist and `-protocol_whitelist file` before `-i`, chosen by `FFmpegInputKind` |
| `FFmpegAdapter` | `FFmpegPortInterface`: probing, loudness analysis, audio-only init and media segment encodes, and subtitle extraction |
| `FFprobeAdapter` | Audio and video probing (duration, codecs, resolution) |
| `VideoFilterBuilder`, `AudioFilterBuilder` | Scaling, tone mapping, loudness normalization and downmix filters from a probe result. A chain that tone-maps an HDR source, or keeps its HDR in a download, first states the source's colours on its frames: a decoded frame lacks those that only the container names, and FFmpeg's `zscale` refuses it then. A software chain scales with `flags=bicubic`. At the 360p tier's bitrate, `libx264` scored VMAF 74.6 on an animated and 76.0 on a live-action 18-second sample with it, and 42.0 and 47.0 with `fast_bilinear`; decoding and scaling 24 seconds of 1080p to 720p took 2.20 and 2.11 seconds |
| `HardwareCapabilitiesProber` | Qualifies the configured accelerator's HEVC encoder at worker start, or its H.264 encoder when the HEVC one fails: a test clip encoded with the stream's codec flags, rate control and DASH muxing must decode in software without errors to its source's frames. Without a configured accelerator, the software encoder qualifies by the same round trip, and startup stops with `SoftwareEncoderUnavailable` when it fails |
| `ProcessExecutor` | Sends each command through the native execution client in admitted workers and runs it locally only in standalone tools |

Every FFmpeg and ffprobe input names what it is, and the kind decides which demuxers may open it. FFmpeg checks the format whitelist against the demuxer it probed and passes the list to every nested demuxer, so a DASH manifest, an HLS playlist, a concat script or an IMF playlist under a media file name is refused before it can open the file it names. A source test fails on a literal `-i` anywhere else in `src/`.

| Input kind | Used by | Format whitelist |
|------------|---------|------------------|
| Library audio | Import probe, audio rendition and its probes | the audio demuxers of `MediaContainer`: `mp3,flac,ogg,wav,aac,mov,asf,aiff` |
| Library video | Import probe, play-time probe, keyframe listing, encode, stream copy, subtitle extraction, timeline preview | the video demuxers of `MediaContainer`: `mov,matroska,avi,asf` |
| Published presentation | The probe of a worker's own `manifest.mpd` | `dash,mov` |
| Generated source | Hardware capability probes | none; the input is forced to `lavfi` |

`MediaContainer` in the Shared kernel is the one table of supported containers: the extensions the scanner discovers, the FFmpeg demuxer that must recognize the content and the media type of the original. `docker/ffmpeg/expected-capabilities.txt` lists every whitelisted demuxer, so the FFmpeg capability gate proves the build has them. The whitelist is part of the encode argument list, which `EncodePresentationIdentity` hashes, so changing it changes every encode fingerprint and completed encode artifacts are encoded again on their next play.

The probes name every entry they read: no container tag is printed, and of the stream tags only `DURATION`, `language` and `title`, which give a Matroska film's end and name its tracks. One named tag can still be large, so the output bound of native execution remains the barrier. The copy keyframe listing decodes nothing: it stream-copies the video stream through the `noise=drop=not(key)` bitstream filter, which drops every packet that is not a keyframe, into FFmpeg's `framecrc` muxer. Each keyframe costs one line of about 58 bytes, so the listing fits the bound up to some 18,000 keyframes; past that the copy session fails with `The source keyframe listing failed:` and the bound's reason. A 3.09 GB film with 3,229 keyframes printed 187,432 bytes. Subtitle extraction runs at `-loglevel error -nostats`, so FFmpeg's input dump, which prints every tag, stays out of its error output.

Before a copy starts, the media child reads the whole source and compares its xxh3 digest with the source hash the session was admitted with. The keyframe listing of a file reads the whole source too, so the child starts it first and reads the digest beside it: both take the file's pages from one reading of the disk. The listing's result is used only after the digest matched, and a digest that does not match, a stop or a cancellation ends the listing. The probe follows when both are done, because a deployment runs one helper command at a time. `SourceFileDigest` reads 1 MiB at a time, because inside `Coroutine\run()` the file hook sends each read to Swoole's I/O thread and a stream's default 8 KiB reads cost one round trip each. It yields to the scheduler at least every 50 ms, checks for a stop or a lost lease every 250 ms and reads the claim's record once a second, so a stop ends the read within about 250 ms and a cancellation within about a second. A seek, pause or resume leaves the source unchanged, so the read continues through it and the copy starts at the cursor in the claim's latest record. The web player sends a resumed Play's cursor as soon as the start answers, so that seek can arrive during the read. In the worker image with two CPUs and the 3.09 GB film in the page cache, the digest took 0.53–0.65 s; the earlier 8 KiB reads with a 1 ms pause per MiB took 8.7–11.4 s. On 2026-12-25, with four CPUs and a 12.2 GB film on an NVMe disk that was not in the page cache, the digest and then the listing took 5.4, 7.1 and 10.1 s, and both at once 3.2–3.3 s; with the disk limited to 300 MB/s, 41.1 s and 38.6 s. A host whose free memory cannot hold the film reads it from the disk twice when one follows the other, which was not measured. Each execution logs `Video execution started` at info level once, at its first FFmpeg spawn, with `claimToAcceptedMs`, `verifyMs`, `probeMs`, `keyframeListingMs`, `prepareAndSpawnMs` and `claimToSpawnMs`; an encode logs no verification or keyframe listing time. For a file, `keyframeListingMs` is what the listing took beyond the digest.

Delivery offers a Blu-ray title's copy only at the Source quality; Auto and the tiers keep encoding the title until the copy has been measured on real discs, for the seek and listing costs below. A copy of a Blu-ray title reads no digest and logs `verifyMs` as null. Its source hash is the disc title binding's identity, which covers the backup, the title key and the revision of the disc's confirmed title table but not the disc's content, so nothing on disk can be compared with it. Before any media command the worker compares the admitted hash with the one the catalog resolves from the disc's latest scan, as an encode does. The probe, the keyframe listing or the entry point probe, and the copy open the playlist through the `bluray:` input under `baander-disc-menu confine`. `CopySourceTiming` takes the title's length from the playlist rather than from FFmpeg's bitrate estimate, accepts HEVC as well as H.264, and accepts any audio codec, which `CopyAudioConversion` encodes to AAC with the session's audio profile and AAC implementation. A converted copy seeks with `-noaccurate_seek` and trims its audio with `atrim` at the boundary. Under `-copyts` and `-seek_timestamp 1`, FFmpeg 8.1's accurate seek trims decoded audio from the seek time plus the input's start time, and on a title clock that starts at 600 seconds it dropped all of the audio. A DVD title is never copied: `CopyPresentationService`, `CopySegmentArguments` and the subscriber refuse it.

A copy also converts AAC that starts after its boundary. MP4 delays a track whose first packet comes after the presentation's start with an empty edit, and Chromium's Media Source ignores empty edits. A copied AAC stream that became audible 0.5 seconds after its video carried an empty edit of 479 ms, the delay less the 1024-sample priming, and Chromium buffered it from zero, 479 ms early; Firefox buffered it from 0.479 seconds. Converted and padded, the same audio buffered in Chromium from −0.021 seconds, its priming, and ended with the video at 20.02 seconds. `CopySourceTiming` takes the selected audio's start from its earliest packet among the probe's 128, priming included, or from the stream's `start_time` when the probe read none of its packets. `audioStartsAfter()` asks for a conversion when that start lies more than 1 ms, Matroska's timestamp resolution, after the boundary: AAC that becomes audible within one frame of the boundary still has its first packet before it and stays copied, at its source channels. The subscriber decides at every start, since a later boundary can lie past the audio's start. Every converted copy, Blu-ray titles included, ends its audio filters with `aresample=<rate>:first_pts=<boundary in samples>`, so the encoded audio starts at the boundary with silence before the first decoded sample, as an encode's `aresample=first_pts=0` does. A `remux` deployment cannot encode audio, so it keeps late AAC copied and logs a warning with `audioDelayMs`.

A time seek on the `bluray:` input is slow in FFmpeg 8.1. On the synthetic HDMV feature (24 MB, 12 seconds) a seek to 7 seconds read 15 GB in 65,284 seeks and took 17.5 seconds. On a 120-second 1080p title at 25 Mbps a seek read 94 GB in 261,924 seeks and took 172 seconds, while on a 600-second 720p title at 3 Mbps it read 19 MB in 246 seeks and took 0.1 seconds. The same seek on the feature's `.m2ts` file opened directly took 85 ms. The protocol answers a byte seek with libbluray's `bd_seek()`, which moves to the access unit at or before the requested byte, while FFmpeg's I/O layer records the byte it asked for, so the transport stream demuxer's timestamp search reads the wrong bytes at every step. Opening the 25 Mbps title with `-skip_initial_bytes` at an access unit's offset plus 19,200 bytes, and plus 1 MB, started reading on that access unit's keyframe in 50–55 ms, while FFmpeg reported the keyframe at the requested byte.

The disc reader therefore lists entry points for a Blu-ray playlist, as the [disc runtime README](../../../packages/baander-disc-runtime/README.md) describes: about every 5 seconds, the byte offset at which a keyframe starts and its title time from the EP map, at most 5.7 ms before the keyframe. `VideoSourceInput::blurayEntryBefore()` picks the latest entry point at least a second before the target, and the encode and the copy both open the playlist there with `-skip_initial_bytes`, one byte seek that lands on the keyframe. The second of lead covers three things: the EP map's precision, a start time FFmpeg reads before the playlist's first keyframe, and audio that starts some milliseconds after the keyframe it is read with. On the 25 Mbps title the first audio packet after an entry point played 3 to 23 ms after its keyframe.

The encode keeps the title's clock with `-copyts` and moves the target to zero with `-itsoffset`. It counts from the start time the job's probe read at the title's head, which is zero on the timeline of an encode from the start, and drops the lead with `trim` and `atrim`. The copy needs its boundary at the keyframe's exact time, because `-output_ts_offset`, the audio `atrim` and the presentation's start time are cut there, so it first runs the keyframe listing from the entry point's offset with `-frames:v 1`, which lists that keyframe alone. A title without entry points, such as one scanned before the reader listed them, seeks by time as before. The next scan adds them without changing the title table's revision, so a presentation keeps its identity.

On a `bluray:` input each line of the keyframe listing also carries the transport stream's stream ID side data: the 120-second title's 120 keyframes printed 13,351 bytes, about 111 bytes each, so the output bound holds some 9,400 keyframes, about 2 hours 37 minutes at one keyframe a second. The listing reads the whole playlist before the first copy; the 401 MB title took 776 ms from the page cache. A copy of a title with entry points lists nothing: the reader states the longest gap between the keyframes of the playlist's EP maps, and `CopySourceTiming::targetDurationForGap()` takes the HLS target duration from it. On six synthetic titles, H.264 and HEVC, the stated gap exceeded the largest gap of the keyframe listing by 5.9 or 6.2 ms, 1.006933 against 1.001 seconds and 2.008178 against 2.002 seconds, and the 6 + gap rule gave the same target duration.

The following measurements were taken on 2026-12-03 in the development worker image with FFmpeg 8.1, with the titles in the page cache, every command under the confinement launcher and the arguments from the worker's own builders. On the 120-second 1080p title at 25 Mbps (401 MB, a closed GOP every 24 frames), a copy at 60 seconds probed its entry point's keyframe in 60 ms and wrote its first video segment after 241 ms, against 173.5 seconds by time seek after a 763 ms keyframe listing. A 720p libx264 encode from 60 seconds wrote its first video segment after 2.1 seconds, against 349.8 seconds by time seek, in which both inputs seek. At 115 seconds the copy took 262 ms and the encode 2.0 seconds. The same held on a 120-second title with an open GOP of 48 frames and three B-frames, on that title split into two 60-second clips with the copy and encode entered before the clip boundary and inside the second clip, on a 30-second HEVC title, and on the synthetic HDMV feature as a folder and an image: first copied segment after 181 to 241 ms, first encoded segment after 1.9 to 2.5 seconds. An encode of the HDMV feature with its PGS stream burned in, entered at the entry point at 4 seconds, passed its encoder the same frames from 6 seconds as one from the start. In every case the copy's frames decoded to the source's frames from its boundary keyframe, and the 48 frames the encode passed to its encoder matched a decode from the title's start trimmed at the target.

A 60-second title with a white frame and a 20 ms beep every 1.001 seconds was measured through FFmpeg, as beep onset minus flash in the first segment. A copy from the start and a copy entered at an entry point both measured −78.0 ms, and a copy after a time seek −77.3 ms. An encode from the start measured −78.0 ms; an encode from 30 seconds measured −89.0 ms entered at an entry point and −89.7 ms by time seek. Neither offset comes from the entry points. FFmpeg's MP4 demuxer reports video with B-frames two frames, 83.4 ms at this rate, later than browsers present it, as the next paragraph shows on file sources; this Blu-ray title has not been measured on a browser's timeline. The reader listed 721 entry points in 31 KB of JSON for a one-hour title and took 2 to 4 ms per test disc.

A copy or an encode of video with B-frames writes `trun` version 1 with signed composition offsets (`movflags=+negative_cts_offsets`), so the first keyframe's composition time equals its decode time. FFmpeg's MP4 demuxer gives such a keyframe a later PTS: ffprobe reported a copy's first keyframe, written at decode time 0 with offset 0, at PTS 1,328 on its 16,000 timescale, two frames at 24000/1001 fps. Chromium's Media Source places each sample at its `tfdt` decode time plus its signed offset, less the media time of the first edit that is not empty. On 2026-12-03, with Playwright 1.64.1, a 20-second Matroska title with three B-frames was appended to Media Source in Chromium and Firefox and played through hls.js 1.7.4 in Chromium. Chromium showed its flash at 1.001 seconds, where FFmpeg reports 1.084, and buffered the copied audio from −0.021 seconds, the AAC priming the audio edit list removes; Firefox showed the flash at 1.02 seconds and not at 0.98 or 1.06. hls.js gave the audio and video buffers the same `timestampOffset`. On Chromium's timeline a copy from the start or from a later keyframe, a copy that converts AC-3 on a clock that starts at 10 seconds, and an H.264 or HEVC encode from the start or from the second segment play the beep within 6 ms of the flash, as `BFramePresentationSyncMediaTest` checks. The 6 ms is an encode from 6 seconds, which shows the source frame at 6.006 seconds at zero. The further 11 to 12 ms of the encodes from 30 seconds above was not measured on a browser's timeline.

### Manifest Generation

| Component | Purpose |
|-----------|---------|
| `ManifestGenerator` | Generates HLS v6 playlists |
| `WebVttTimeline` | Clips and rebases WebVTT subtitle cues to the local timeline of a restarted video generation |
| `QualityLadderRenderer` | Renders quality tier information for clients. `TranscodeStreamingService` replaces its bitrate, and names the manifests' bandwidth, with the rate that the encoder was given, which FFmpeg writes into the presentation |
| `DashManifestGenerator` | Generates DASH manifests |

### Caching and Storage

| Component | Purpose |
|-----------|---------|
| `InMemorySegmentCache` | Hot cache for recently encoded segments |
| `TranscodeFileStorage` | Persistent file storage for segments and manifests |
| `SegmentFileResolver` | Resolves segment paths between cache and storage |
| `PagePictureFiles` | The [page pictures](#page-pictures), their scratch folder and their limit |
| `PreparedBookFiles` | The [prepared books](#the-prepared-form) and their limit |

### Worker pair execution

Encoding runs in the worker deployment pair, not in the web server. The control unit admits work and owns the lease; the execution unit runs the native encoder; PostgreSQL holds the job state that both the web application and the worker read. The web request for a session commits the transcode session and its execution request in one transaction and then polls the request's outcome for up to five seconds; a refused, failed or cancelled outcome, or no acceptance before the admission deadline, is a startup failure the controller reports as `503` with `Retry-After: 2`. A playback start of several tiers commits every tier first and then waits once for all of them through `TranscodeStartupWait`: the media worker launches a child for each pending execution it has a slot for, so the tiers are accepted in parallel and the start waits as long as its slowest tier, at most the five-second deadline. When the wait fails, it refuses the executions still pending; the sessions a worker already accepted stay with the client request, and its next start hands them back. When no worker accepted a session in time, the startup failure names the preparation stage `awaiting_video_slot` if work other than the start's unaccepted sessions fills every video slot. That count is the one `makeRoom` uses below, plus the audio copies that fill copy slots under `remux`. A child counts as the work of the session whose execution its launch has claimed, so a child launched for an admission that was then refused belongs to the session that took its job over. The web player gives a start's signing 15 seconds and signs it again as the same client request after a timeout, a lost connection, a `502` or `504`, or a `503` with `Retry-After`, for up to 90 seconds of the transfer's 120-second preparation. A start that names a quality and is answered `422` with reason `requested_quality_unavailable`, or whose delivery negotiation answers that reason, makes the player continue in Auto rather than end playback.

`TranscodeSessionShare` bounds each user's transcode sessions, encode and copy sessions together, at the `transcode.sessions_per_user` setting. `CreateTranscodeSessionHandler` and `CopyPresentationService::start`, the copy start of delivery negotiation, take the user's advisory lock (`pg_advisory_xact_lock` on the user id, through `TranscodeSessionSharePort`) as the first statement of their transaction, before the video row, so one user's starts count their sessions in turn. Before creating a session, `makeRoom` ends the user's own sessions with the oldest sign of life (`transcode_sessions.updated_at`) that have been silent for two minutes, or throws `TranscodeSessionLimitException` (`409`, reason `transcode_session_limit`), which delivery negotiation passes on. When work already fills the slots that run video executions (`DeploymentProfile::mediaClientIds('video')`: the video slots, or under `remux` the shared copy slots), it also ends the slot holder of any user that has been silent for 70 minutes. The count reads the media worker's slot record, `media_slot_holders` ([Media Work](../architecture/worker-runtime.md#media-work)), for launches whose deployment lease is live. A video or disc menu child on a video slot counts until the worker reaps it, whether or not its execution still runs. While more than four children hold no slot, each child beyond four counts as the video slot the worker withholds for it. A video execution or disc menu without a child counts while it runs in a slot or waits for one within its deadline. A session holds a slot when its child's row is on one, or, without a row, when its execution counts. Audio copies that share the copy slots under `remux` do not count here: no session holds them, so no start can end one for its slot. For each session it ends, it locks the execution row and then the session row, never a second video row, in session id order. It cancels the execution of a running one and releases the job as stale session expiry does. A finished execution stays complete and still names the ended session, so both starts refuse to hand an ended session back to its client and create a new one. `AuthorizedPlayback::start` admits each tier in its own transaction, so it first checks under the same lock that every tier fits. If a later tier is refused, it withdraws the sessions it created.

| Component | Purpose |
|-----------|---------|
| `TranscodeRuntimeState` | The execution request in `transcode_runtime_state`: `lockAdmission` and `admit` inside the producer transaction (an advisory lock on the video, whose starts take turns, and the video's row `FOR KEY SHARE`, so that an import or an analysis holds up no start), `control` for the desired state, position and seek, `pending`, `claim` with a short lease, `renew`, `observe` for the outcome and output directory, and `release`. Writes are fenced on the transcode execution generation and the transcode control revision |
| `MediaWorkerRunner` | The control unit's media coordinator: polls pending video, audio and page work only while a media job slot is free, launches one media job child per request, gives the child its native client slot and generation, and writes its children to the slot record that the web server's slot counts read. Each child's standard output and standard error go to the coordinator's standard error, so the child's log records reach the container output as well as the per-boot log file, as every worker role's records do |
| `bin/worker-media-job.php` | The media job child: confirms the native execution peer is ready, boots a fresh kernel, claims the request and runs the claim |
| `TranscodeSessionSubscriber` | Runs one claimed video request: renews the lease on a timer, probes the source, starts the encoder for the current generation, persists segment and manifest state through the ownership fence, and observes `ready` and `complete`. A failure records the exception's message as the reason of the job and of its execution; an exception without a message is recorded by its class name, file name and line. The run then releases its claim under the transcode control revision it recorded the failure under |
| `TranscodeStreamManager` | One continuous FFmpeg process per job and tier, started, paused, resumed and stopped through `ProcessSpawnerInterface` |
| `NativeProcessSpawner`, `TranscodeProcessPool` | Submit the encoder, probes and subtitle helpers as native execution attempts through `NativeExecutionClientInterface` and retire them with a confirmed outcome |
| `NativeExecutionClient` (Shared) | Speaks to the native execution daemon over the Unix socket on the private IPC volume; every request carries the deployment namespace, boot, lease epoch, client slot and generation |
| Native execution daemon | `bin/worker-native.php` in the execution unit; runs FFmpeg, probes and helpers and reports each attempt's state, output and exit code. Standard output past `NativeExecutionProtocol::OUTPUT_BYTES` (1 MiB) fails that attempt: the daemon kills its process group, blanks its output and reports a non-zero exit with the reason, also when the overflow shows only in the final drain after the command exited 0. Standard error keeps its newest `ERROR_TAIL_BYTES` (64 KiB) behind a truncation marker and fails nothing. A process group not reaped within one second of its stop still poisons the daemon |
| Lease loss | A child whose lease or deployment authority lapses stops its encoder and stops persisting state; after the lease expires the next claim starts a new transcode execution generation, so output of the old generation is not delivered as current output |

### Console Commands

| Command | Purpose |
|---------|---------|
| `app:transcode:session:list` (`TranscodeSessionListCommand`) | List the active transcode sessions of every user, or of one user with `--user` (CLI counterpart of `GET /api/transcode/sessions/`) |
| `app:transcode:session:show` (`TranscodeSessionShowCommand`) | Show one transcode session by `PublicId` (CLI counterpart of `GET /api/transcode/sessions/{publicId}`) |
| `app:transcode:job:cleanup` (`TranscodeJobCleanupCommand`) | Remove transcode jobs that no session uses, with their output (CLI counterpart of `POST /api/transcode/jobs/cleanup`) |
| `app:transcode:cache-sweep` (`SweepTranscodeCacheCommand`) | Sweep old transcode segment cache directories (TTL + LRU size budget; schedulable console command) |
| `app:reading:page-cache` (`PagePictureCacheCommand`) | Show how much the page pictures and the prepared books take, or delete them with `--clear`. No route has the same action |
| `debug:hw-transcode` (`DebugHwTranscodeCommand`) | Show the last worker-published hardware encoder profile, its largest encode frame and sample FFmpeg commands |
