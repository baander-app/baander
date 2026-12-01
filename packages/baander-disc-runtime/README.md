# Disc title metadata

`baander-disc-probe` reads the title and chapter tables of a DVD-Video or Blu-ray
backup. It accepts a local ISO or folder and writes one JSON object to standard
output. Build it with a C11 compiler, Make, pkg-config, libdvdread development
headers and libbluray development headers. Debian packages are `build-essential`,
`pkg-config`, `linux-libc-dev`, `libdvdread-dev` and `libbluray-dev`. Runtime
confinement requires Linux with Landlock ABI 3 or newer, `openat2`, `close_range`
and seccomp filtering. The syscall filter builds on x86-64 and AArch64.

```sh
scratch=$(mktemp -d)
make -C packages/baander-disc-runtime OUTPUT="$scratch/baander-disc-probe" check
"$scratch/baander-disc-probe" dvd /absolute/path/to/backup.iso
"$scratch/baander-disc-probe" bluray /absolute/path/to/backup
"$scratch/baander-disc-probe" dvd /absolute/library/root 'Film/Disc 1.iso'
"$scratch/baander-disc-probe" bluray /absolute/library/root Film/BDMV
```

The first argument selects `dvd` or `bluray`. With two arguments, the second is
an absolute path to a regular file or directory. With three arguments, the second
is an absolute library root and the third is a backup path relative to it. The
worker uses this scoped form. `openat2` opens the backup beneath the pinned root
with `RESOLVE_BENEATH` and `RESOLVE_NO_MAGICLINKS`. `.` selects the root itself.
The scoped form refuses absolute backup paths and symlink escapes. Build output
goes to the explicit `OUTPUT` path.
Diagnostics go to standard error. Invalid input or unreadable metadata returns
exit status 1 with empty standard output. Invalid arguments return status 2. A
recognized Blu-ray backup with an empty playlist table returns a successful empty
`titles` array. Missing confinement support also returns status 1 with empty
standard output. The caller enforces source authorization, execution time and
output limits before admitting playback.

Before opening disc metadata, the helper closes inherited descriptors above
standard error. It pins the selected source with an `O_PATH` descriptor, installs
a Landlock rule granting reads inside that inode, and addresses it through
`/proc/self/fd`. A replaced original pathname cannot redirect that open source.
Symlinked members outside the selected folder are denied. The rule denies file
writes and execution. A seccomp filter denies sockets, asynchronous I/O rings,
cross-process memory access, device ioctls and metadata mutations. The helper
requires these restrictions to succeed before invoking either disc library.
[Landlock](https://docs.kernel.org/userspace-api/landlock.html) ·
[Seccomp filter](https://www.kernel.org/doc/html/latest/userspace-api/seccomp_filter.html)

DVD folder inputs accept the disc root or `VIDEO_TS`. Blu-ray folder inputs
accept the disc root or `BDMV`. For `BDMV`, libbluray receives the parent path
through the pinned descriptor while Landlock grants reads only within the
selected `BDMV` directory. Neighboring disc content stays outside its read scope.
[Confinement](src/confinement.h)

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

The confinement checks run in child processes. They verify reads inside the
source, refused sibling and symlink reads, refused writes and metadata changes,
and denied IPv4, IPv6, Unix sockets and `io_uring`. A renamed file retains its
readable identity while its replacement is refused.
[Confinement checks](tests/confinement_test.c)

# DVD menu runtime

`baander-disc-menu` runs the authored navigation of one DVD-Video backup with
libdvdnav. The worker starts it in the scoped form, with an absolute library root
and a backup path relative to it. It applies the same descriptor pinning,
Landlock read rule and seccomp filter as the metadata reader, and it exits when
its parent process does. Build it with a C++20 compiler and the libdvdnav and
zlib development headers. Debian packages are `g++`, `libdvdnav-dev` and
`zlib1g-dev`. `make check` builds both programs and runs the menu checks.

```sh
"$scratch/baander-disc-menu" dvd /absolute/library/root 'Film/Disc 1.iso'
```

Standard input takes one command per line, at most 128 bytes:
`key up|down|left|right|enter`, `pointer X Y`, `activate X Y`,
`menu root|title|chapter|audio|subtitle` and `stop`. Coordinates are coded frame
pixels, for example 720×480 for NTSC. End of input stops the runtime.

Standard output carries version 1 of the protocol as one JSON object per line.
A message with a `bytes` field is followed by exactly that many payload bytes.

| Message | Meaning |
| --- | --- |
| `ready` | Navigation opened the disc. |
| `cell` | Program stream packs of one numbered navigation cell, in chunks of at most 1 MiB. |
| `presentation` | Complete cells that play `once`, `loop` or end in an infinite `still`, with domain, coded size and display aspect. |
| `overlay` | The composed subpicture and selected-button highlight as an RGBA PNG of at most 2 MiB, with the button rectangles and the presentation they belong to. |
| `navigate` | An activation or menu call moved the navigation. Later presentations replace the earlier ones. |
| `title` | Navigation entered a title longer than 60 seconds. It reports the title key, chapter, active audio and subtitle streams and their languages. |
| `ignored`, `error`, `stopped` | A refused command, a fatal failure, or the end of navigation. |

A presentation ends at a program chain change, at a cell the presentation
already contains, or at an infinite still. The cells before a repeated cell play
once, and the repeated cells loop. Cells keep their own timestamps, so a
consumer transcodes each cell separately and joins the results. Short titles,
such as warnings and authored transitions, play inline as presentations.
The runtime waits for input during a loop or an infinite still and skips timed
stills. A disc can leave the button register pointing beyond the current menu's
buttons; the runtime then selects the first button, because libdvdnav refuses
direction keys and activation from that state. Highlights use the selection
colours of the first button group. Each navigation reads at most 160,000 blocks
before it must settle. [Menu runtime](src/menu.cpp) ·
[Subpicture decoding](src/spu.h) · [Overlay composition](src/overlay.h) ·
[Menu checks](tests/menu_test.cpp)
