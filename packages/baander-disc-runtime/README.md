# Disc title metadata

`baander-disc-probe` reads the title and chapter tables of a DVD-Video or Blu-ray
backup. It accepts a local ISO or folder and writes one JSON object to standard
output. Build it with a C11 compiler, Make, pkg-config, libdvdread development
headers and libbluray development headers. Debian packages are `build-essential`,
`pkg-config`, `libdvdread-dev` and `libbluray-dev`.

```sh
scratch=$(mktemp -d)
make -C packages/baander-disc-runtime OUTPUT="$scratch/baander-disc-probe" check
"$scratch/baander-disc-probe" dvd /absolute/path/to/backup.iso
"$scratch/baander-disc-probe" bluray /absolute/path/to/backup
```

The first argument selects `dvd` or `bluray`. The second is an absolute path to a
regular file or directory. Build output goes to the explicit `OUTPUT` path.
Diagnostics go to standard error. Invalid input or unreadable metadata returns
exit status 1 with empty standard output. Invalid arguments return status 2. A
recognized Blu-ray backup with an empty playlist table returns a successful empty
`titles` array. The caller must enforce source authorization, member confinement, execution
time and output limits before admitting playback.

The JSON has `format` and `titles` fields. Each title contains `key`, `number`,
`duration` and `chapters`. Each chapter contains `number`, `start` and `end`.
Durations and positions are seconds with nine decimal places, measured on the
title timeline from zero. Chapter numbers start at one.

DVD identity uses the disc's logical title number, for example `dvd:title:2`.
The reader follows the IFO title, part, program-chain and cell tables. Each chapter
includes the cells through the next part or the end of its program chain.
Alternative angle cells contribute the first angle's duration. DVD frame times
use the authored PAL or NTSC rate. [DVD parsing](src/probe.c)

Blu-ray identity uses the playlist number, for example
`bluray:playlist:00001`. The `number` field is that playlist number and can be zero.
The reader requests every playlist from libbluray and sorts them by playlist
number. Chapter times and total duration come from angle zero, the first angle.
Menu playlists and short extras remain in the returned metadata. The caller can
associate those identities with authored playback and feature choices.
[Playlist and chapter API](https://videolan.videolan.me/libbluray/bluray_8h.html)

The arithmetic checks exercise DVD chapters spanning several programs and cells,
first-angle duration and PAL/NTSC frame conversion. Synthetic fixture verification
uses the generated DVD and Blu-ray folders and images. Compare the JSON from both
representations to verify the same title identities and chapter timeline.
[Arithmetic checks](tests/probe_test.c) ·
[Disc fixtures](../../tests/Fixtures/DiscMenus/bluray/README.md)
