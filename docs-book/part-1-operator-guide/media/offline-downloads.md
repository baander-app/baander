# Offline downloads

A member who wants to watch a film on a train opens its menu in the native desktop client and chooses **Download…**. The server prepares one plain media file, and the app fetches the file into a folder on that computer, where it plays without a connection. This page explains what the server does in between, which settings bound that work, and how to read a download that waits, pauses or fails.

Downloads are offered by the native client's desktop window. The web app in a browser has no download menu, but an administrator watches everyone's downloads there. Apps of other kinds can use the same [API](../../part-2-developer-guide/development/api-reference.md#offline-downloads).

## What members can download

A download is a movie, an episode, an extra or a disc title, in one of two forms.

The **original file** is the library's own file, byte for byte, with every track it holds. The app offers it when the device plays that file as it is. Nothing is encoded: the server reads the file once to take its checksum, and the device then fetches it from the library.

A **converted file** is an MP4 that the server encodes from the source. The member chooses:

| Choice | Values |
|--------|--------|
| Resolution | The source's own size, or a smaller tier of the [quality ladder](video-transcoding.md#quality-tiers). The tier is the frame the picture is fitted into, standing upright for a video that shows taller than wide; the picture keeps its shape and is never enlarged. |
| Video codec | H.264, HEVC, AV1 or VVC |
| Rate | A quality level from 1, the lowest, to 5, the highest; an average bitrate; or a target file size |
| Audio | One or more of the source's tracks, the title's default one first. A track is copied when MP4 can hold its codec (AAC, AC-3, E-AC-3, FLAC, Opus, MP3 or ALAC) and the device plays it. Any other track is converted to AAC: mono and stereo keep their channels, and more channels become 5.1. |
| Subtitles | Any number of the source's text tracks, which the player can turn on and off, and one track of any kind to burn into the picture, which nothing can turn off |
| Keep HDR | HEVC, AV1 and VVC keep the HDR of an HDR10 or HLG source at 10 bits, for a device whose display shows HDR. Otherwise the picture is converted to SDR. |

Subtitles made of pictures, as DVDs and Blu-rays have them, can only be burned in, because an MP4 cannot hold them for the app's player. A burned-in subtitle keeps its fonts and its look; a text track in the file is plain text.

The converted file also carries the source's chapters, the title with its series, season, episode and date, and the poster as its cover when this server stores one. It is named after the title, as in `Series - S01E02 - Episode.mp4`.

An average bitrate goes up to 1000 Mbps and a target size up to 1024 GB. No codec allows such a rate for every picture size, so a file whose target is out of its codec's reach comes out smaller. A bitrate or size that the audio tracks alone would use up is refused with `rate_too_low`.

A target size is a ceiling: the file may exceed it by at most 2%. A server that cannot get the file that small says so with the reason `target_exceeded` instead of delivering a larger one.

A DVD's quizzes, picture galleries and other titles that jump between their parts cannot be converted, because FFmpeg stops reading at the first jump. Every converted choice of such a title is refused as `server_cannot_encode`. When FFmpeg reads less than nine tenths of a disc title, the download fails with `encode_failed` instead of delivering a file that ends early.

### Estimates

Before the download starts, the member sees how large the file will be. For the original file, a bitrate and a target size, the server computes the size at once.

The size of a quality level depends on the film, so the server measures it. It encodes 32 to 48 samples of about 4 seconds each, spread across the title, with the settings the download would use. It scales the size of the samples up to the whole title and scores their picture against the source with VMAF, on a scale to 100. The score is meant for the kind of screen the device has: phones and tablets, laptops, desktops and 1080p televisions, and 4K televisions each have their own model, and scores from different models do not compare. A result answers again for 30 days, also when another member asks for the same selection.

An estimate of a 1080p film took 2 to 10 minutes on a Ryzen 7 5800X3D, with seven threads for the encoder; H.265 took longest. HDR takes longer, because the samples are converted to SDR before they are scored. Without a GPU that downloads use, that is work for the CPU, and an HDR estimate can take an hour or more.

An estimate needs a download slot, like a download, and goes before the downloads that wait. A member measures one estimate at a time; asking for another selection cancels the one before it. A member who starts a quality-level download without waiting for its estimate loses nothing, because the server measures the samples as the download's first step.

### Presets

A member can save a set of choices for one device under a name, such as "1080p HEVC, high quality", and start a download from it in one step. One preset per device can be the default, and the title's menu then offers it as **Download with** and its name.

A preset's resolution is a ceiling, so a preset for 1080p makes a 720p file from a 720p film. Its audio choice is a list of languages in order; a title that has none of them gets its default track. It can also name one subtitle language, to carry as a track or to burn in. The start takes the title's track in that language, a plain one before a forced one or one for the hard of hearing, and a title without one gets no subtitles.

### Why a choice is missing

The app lists the choices it cannot offer, each with its reason in words. The code is what the API answers. Some of the reasons are the operator's to change:

| Code | Meaning | What to do |
|------|---------|------------|
| `server_cannot_encode` | No encoder on the media worker makes this codec, rate or HDR form, the worker is still checking its encoders, or a DVD title jumps between its parts | Wait for the check after a worker start; then see [Encoders and GPUs for downloads](hardware-acceleration.md#encoders-and-gpus-for-downloads) |
| `no_download_slots` | `download.slots` is 0, so only original files are offered | Raise `download.slots` |
| `downloads_disabled` | The member may not download | Turn on **May download** for the user |
| `user_cap` | The resolution is above the member's **Highest download resolution**, which also covers the original file | Raise the user's limit |
| `quality_policy` | The server's quality policy does not qualify this tier, and playback does not offer it either | See [Quality tiers](video-transcoding.md#quality-tiers) |
| `disc_title` | A disc title has no single original file | None; a converted file is offered |
| `dolby_vision_profile` | The source is Dolby Vision profile 5, which this device or this server cannot convert or play | See [Dolby Vision](#dolby-vision) |
| `above_source` | The tier is larger than the source, or HDR was asked of an SDR source | None |
| `device_cannot_decode` | The device does not play this codec, size or HDR form | None |
| `image_subtitle` | The subtitle track is made of pictures, so it can only be burned in | None |
| `duration_unknown` | The library does not know how long the video is, so a bitrate says nothing about its size | Scan the library again; a quality level and a target size are still offered |
| `rate_too_low` | The bitrate or the size leaves no room for a picture beside the chosen audio tracks | None; the member chooses more, or fewer audio tracks |

## Who may download

The server allows a download when all of these hold, and checks them again each time a member asks for choices, starts or retries a download, a worker takes it up, or the device fetches the file:

1. The account is enabled.
2. It is not a guest account. A guest never downloads, whatever its settings say.
3. The user's setting **May download** is on, as it is by default.
4. A library of the member's own holds the video. Watching it through a party does not count.

A super administrator changes three settings per user, in the user's action menu on the admin **Users** page or with [`app:user:setting`](../commands/app-user-setting.md). Users cannot change them for themselves. To stop one user's downloads, for example:

```bash
dc exec web php bin/console app:user:setting set alice@baander.app download.allowed false
```

## Settings

The server settings are in the group **Downloads** under **Admin → Settings**, and [`app:settings:set`](../commands/app-settings.md) changes them too. A change applies without a restart.

| Setting | Scope | Default | Effect |
|---------|-------|---------|--------|
| `download.slots` (**Download encodes at once**) | Server | `1` | How many downloads and estimates may encode at the same time, each on a video slot that live playback does not need. `0` stops converted downloads and leaves original files on offer. A value above the server's video slots counts as all of them. |
| `download.storage_limit_gb` (**Download storage**) | Server | `100` | How many gigabytes, each 1024³ bytes, converted files and their reservations may take. New downloads wait while it is full. |
| `download.grace_hours` (**Keep fetched downloads**) | Server | `24` | How many hours the server keeps a file after its device confirmed that it holds it. |
| `download.unfetched_days` (**Keep unfetched downloads**) | Server | `30` | How many days the server keeps a prepared file that its device has not fetched. |
| `download.allowed` (**May download**) | User | `true` | Whether the user may download at all, and save the files of magazine issues. |
| `download.max_quality` (**Highest download resolution**) | User | `unlimited` | The largest resolution the user may choose, by the name of a ladder tier such as `1080p` or `4K`. |
| `download.max_active` (**Downloads at once**) | User | `0` | How many downloads the user may have queued, preparing or paused at once; `0` sets no limit. |

The storage limit, the grace hours and the unfetched days are at least 1.

## Download slots and live playback

A download encodes on one of the media worker's [video slots](../configuration/deployment-profiles.md), and live playback always goes first:

- **Starting.** A download starts only while a video slot is free, and only after no video or disc menu has waited for a slot for 10 seconds.
- **Giving the slot back.** When a playback start finds no free slot, the worker takes back the slot of the download it started last. That download stops its running command and becomes `paused` with the reason `live_playback`. It continues by itself, before the downloads that are still queued. Taking a slot back costs the viewer little: on a Ryzen 7 5800X3D with eight slots, the first picture came after about 1.5 seconds instead of 1.4.
- **Holding still.** When a playback start gets a slot of its own, the running downloads keep theirs, but their commands are stopped until the first picture of that start is ready, for at most 10 seconds. The download still reads `preparing`, and its progress stands still for that time.

A paused download keeps the parts it finished. The video is encoded in parts of about two minutes, so a pause costs at most the part, or the audio track, that was running.

Download commands run at the lowest CPU priority, nice 19, below live encodes at nice 10. Their thread counts also keep all download encodes together to about half of the host's CPU threads: with one download slot, a download's encoder gets half of them, and with two slots each gets a quarter. More slots therefore prepare more downloads side by side, but each one slower.

A `remux` deployment encodes no video, so it runs no converted downloads.

## Storage

Converted files and the work behind them live in the directory `downloads` under `CONVERT_STORAGE_PATH`, which the deployment preset keeps on its [conversions volume](../getting-started/storage-and-data.md#shared-media-paths):

| Path | Holds |
|------|-------|
| `downloads/<download ID>/file.mp4` | The prepared file |
| `downloads/<download ID>/work/` | The finished parts of a download in work, removed once the file is ready |
| `downloads/estimates/<estimate ID>/` | The samples of a size estimate |
| `downloads/sources/` | Indexes of the source files that estimates read, kept for 30 days |

The streaming cache has its own budget and its own cleanup, and neither touches these directories. An original file has no copy here and counts for nothing. The server takes the checksum of one original file at a time, so several of them become ready one after the other.

Before a converted download starts its first audio or video encode, it reserves 2.2 times its estimated size: room for the file, and for the parts it is joined from. When the reservation does not fit under `download.storage_limit_gb`, or the file system has less free space than that and the reservations of the downloads in work together, the download waits as `queued` with the reason `storage`. A download without an estimate waits until 1 GB is free for its samples. Downloads are admitted in the order they were queued, so a small one does not pass a large one that waits. A download for which the disk would be too small even without any other download is the exception: it goes on waiting, but the ones behind it pass. A download that could never fit, because its reservation alone is larger than the limit, fails at once with `server_storage_full`.

A download whose encode fills the disk goes back to `queued` with the reason `storage` and keeps its finished parts. It continues once another download ends, a member starts or retries one, or the purge runs, and there is room again.

Lowering the limit removes no file. It holds back new downloads until enough has gone.

A scheduled job, **Purge downloads**, runs every 15 minutes and removes files that are no longer needed:

- a fetched file, once `download.grace_hours` have passed since the device confirmed it; the download becomes `expired`;
- a prepared file that no device fetched for `download.unfetched_days`; the download becomes `released`;
- a prepared file whose video was deleted or whose owner may no longer have it; the download becomes `released`;
- the files of failed, cancelled and released downloads.

[app:download:purge](../commands/app-download-purge.md) runs the same purge at once and lists everything it removes. The purge never touches a file on a member's device.

## What happens when something changes

The worker checks the source and the member's permission each time it takes a download up. A change of permission also takes effect at once.

| Event | Downloads in work | Prepared files on the server |
|-------|-------------------|------------------------------|
| The media worker restarts | Return to the queue and continue from their finished parts. After a crash this takes up to 30 seconds longer, until the old worker's claim has run out. A download that a crash ended three times in a row at the same step fails with `encode_failed`. | Stay |
| The web server restarts | Continue; they run in the worker | Stay. A transfer that is cut continues from the bytes the device has. |
| A new worker image brings another FFmpeg build, or the encoder changes | Start their encode again, because parts from two encoders cannot be joined | Stay |
| The source file is replaced or changed | Fail with `source_changed` the next time the worker takes them up. **Retry** starts a new download from the file as it is now. | A converted file stays. An original file is refused to a device that has not finished fetching it. |
| The video is deleted | Fail with `source_unavailable` the next time the worker takes them up | Released at the next purge |
| **May download** is turned off | Cancelled with `permission_revoked` | Released |
| The member loses the library | Cancelled with `access_revoked`, unless another of their libraries holds the video | Released, with the same exception |
| The account is disabled | Cancelled with `account_departed` | Released |
| The account is deleted, or the member forgets the device | Deleted | Deleted with the download. The purge removes a directory without a download once nothing has changed in it for an hour. |

For a disc title, the server compares the hash that the library scan recorded, so it notices a changed backup after the next scan.

Files already on a device stay there in every case. The server cannot reach into a member's computer, so revoking a permission ends what the server prepares and hands out, not what was fetched before.

## Disc titles

A title of a DVD or Blu-ray backup is only offered as a converted file, because the backup has no single file to hand out. The rest works as for any other video.

## Dolby Vision

A Dolby Vision source with profile 7 or 8 carries a base picture that plays without Dolby Vision, and every converted download is made from it. The result keeps that picture's HDR or becomes SDR, as the member chose. It is never Dolby Vision.

Profile 5 has no such picture. Its frames have the right colors only after each one is reshaped with the metadata it carries, which the server does with FFmpeg's libplacebo filter on a Vulkan device. The worker image carries a software Vulkan device for this, which downloads use up to a frame of 1920x1080, or 1080x1920 for an upright video. A larger frame needs a GPU whose driver downloads use, which so far means an AMD GPU; see [Encoders and GPUs for downloads](hardware-acceleration.md#encoders-and-gpus-for-downloads). Without one, larger frames of such a source are refused with `server_cannot_encode`, and the smaller ones take long: at the speed measured on a Ryzen 7 5800X3D, a two-hour film needs 16 to 18 hours in 1080p, against less than one on an RX 9070 XT. The converted file is HDR10 or SDR. The original file of a profile 5 source is offered only to a device that decodes profile 5.

A profile 5 file in which some frames have lost their metadata fails with `encode_failed`, because those frames would come out in the wrong colors.

## Read a download's state

**Admin → Media → Downloads** (`/admin/media?tab=downloads`) lists every member's downloads with their state, reason, size and age, and shows the storage in use against the limit. **Discard** cancels a download in work, or releases the server's copy of a prepared file. [app:download:list](../commands/app-download-list.md) and [app:download:discard](../commands/app-download-discard.md) do the same on the command line. A download that has ended stays in the list.

| State | Meaning |
|-------|---------|
| `queued` | Waits for a download slot or for storage |
| `preparing` | Is measured, encoded, joined or checked |
| `paused` | Gave its slot to live playback or to an estimate, and continues by itself |
| `ready` | The file waits for the device to fetch it |
| `fetched` | The device confirmed that it holds the file; the server keeps its copy for the grace hours |
| `expired` | The grace hours passed and the server removed its copy |
| `released` | The server gave up its copy without that: no device fetched it, the video was deleted, an administrator discarded it, or the member may no longer have it |
| `failed` | The server could not prepare the file; the member can retry |
| `cancelled` | Was ended by the member, by an administrator, or by a lost permission |

The reason says more about a download that waits, paused, failed or was cancelled:

| Reason | Meaning | What to do |
|--------|---------|------------|
| `slot` | Waits for a free download slot | Nothing, unless every download waits: then check that the media worker runs and that `download.slots` is above 0 |
| `storage` | Waits for room under the storage limit or on the disk, or filled the disk while it was encoded | Raise `download.storage_limit_gb`, free disk space, or discard downloads |
| `live_playback` | A playback start took the slot | Nothing |
| `estimate` | A size estimate took the slot | Nothing |
| `source_unavailable` | The video or its file is gone or unreadable | Check the library's storage and run a scan |
| `source_changed` | The source is not the file the download began with | Retry |
| `encoder_unavailable` | The media worker no longer has an encoder, or a Vulkan device, for the choice | See [Encoders and GPUs for downloads](hardware-acceleration.md#encoders-and-gpus-for-downloads) |
| `server_storage_full` | The reservation alone is larger than the storage limit | Raise the limit and retry, or choose a smaller file |
| `encode_failed` | A command failed, the finished file did not pass its checks, or the worker process died three times in a row at the same step | Read the worker log; see below |
| `run_time_exceeded` | One command ran longer than its limit: 4 hours for a part of the video or an audio track, 1 hour for a sample or for joining | Choose a smaller resolution or a faster codec |
| `target_exceeded` | The file would not fit its target size | Choose a larger size, a smaller resolution or fewer audio tracks |
| `member` | The member cancelled or deleted it | Nothing |
| `permission_revoked` | **May download** was turned off | Nothing |
| `access_revoked` | The member's libraries no longer hold the video | Nothing |
| `account_departed` | The account was disabled | Nothing |
| `admin` | An administrator discarded it | Nothing |

At the log level `warning`, which [`BAANDER_LOG_LEVEL`](../operations/health-and-metrics.md#log-level) sets, the media worker logs the cause of a failure as `A download failed to encode.` with the download's ID, the reason and the error, and `A download estimate failed to measure.` for an estimate. An error that no check foresaw reads `A download ended on an unexpected error.`, and three crashes in a row read `A download failed because its media child died in several runs in a row.` A retry continues from the finished parts while they are still there; the purge removes them within 15 minutes.

## On the device

The app writes to `Baander` in the user's videos folder unless the member picks another folder. It fetches a file as soon as the server has it ready, whichever page is open, and only the files prepared for that device; a file prepared for another device is listed without a way to fetch it.

The app's **Downloads** page also lists the downloads that never reached a device, with the reason: those that failed, those that an administrator or a lost permission ended, and those that the server released before a device fetched them. It reads the latest 50 of these and more with **Load more**. A file that the member has fetched and then deleted has no row.

A file that is still being fetched carries the extension `.part`. The app resumes a transfer from the bytes it has, tries again by itself after a lost connection, pauses when the disk is too full for the rest, and checks the finished file against the server's checksum before it plays it or confirms it to the server. The server starts the grace hours at that confirmation.

A downloaded file plays without a connection and without signing in, from where the member last stopped it on that device. The app keeps the positions watched offline and reports them once that account is signed in and the server answers again. By default the server ignores a position that is older than the one it has saved, so watching offline does not undo progress made on another device since.
