# Disc title metadata

`baander-disc-probe` reads the title and chapter tables of a DVD-Video or Blu-ray
backup. It accepts a local ISO or folder and writes one JSON object to standard
output. Build it with a C11 compiler, Make, pkg-config, libdvdread development
headers and libbluray development headers. Debian packages are `build-essential`,
`pkg-config`, `linux-libc-dev`, `libdvdread-dev` and `libbluray-dev`. Runtime
confinement requires Linux with Landlock ABI 3 or newer, `openat2`, `close_range`
and seccomp filtering. The syscall filter builds on x86-64 and AArch64.

Every compile and link line carries Debian's hardening set: `-fstack-protector-strong`,
`_FORTIFY_SOURCE=3`, `-fstack-clash-protection`, `-fcf-protection` on x86-64 or
`-mbranch-protection=standard` on AArch64, `_GLIBCXX_ASSERTIONS` for C++, and
`-z relro -z now`. The set has variables of its own, so a caller's `CFLAGS` and
`CXXFLAGS` replace only the optimisation level. `make check` first reads both
programs with `readelf` and fails, naming each gap, when either lacks `GNU_RELRO`,
immediate binding, an import of `__stack_chk_fail` or an import of a fortified
`__*_chk` function. Stack-clash protection and `_GLIBCXX_ASSERTIONS` leave no marker
the check can rely on, and the linker drops the IBT and shadow-stack note because
Debian trixie's C start files do not carry it.
[Hardening check](tests/hardening_check.sh)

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
writes and execution. On Landlock ABI 6 and newer, the ruleset also scopes
signals: the helper cannot signal a process outside its Landlock domain. A
seccomp filter denies sockets, asynchronous I/O rings, cross-process memory
access, device ioctls and metadata mutations. It also denies `kill`, `tkill`,
`rt_sigqueueinfo`, `rt_tgsigqueueinfo` and `pidfd_send_signal`, and the `fcntl`
commands `F_SETOWN`, `F_SETOWN_EX` and `F_SETSIG`, which would direct `SIGIO` at
another process. `tgkill` is allowed only within the helper's own thread group,
where `raise`, `abort` and `pthread_kill` use it.

The kernel lets a process change the resource limits, scheduling and priorities of
any process of the same user, and Landlock does not mediate those calls. The filter
allows `prlimit64` only for target 0 or the helper itself; glibc's `getrlimit` and
`setrlimit` and the JVM use that form. It refuses `sched_setaffinity`,
`sched_setscheduler`, `sched_setattr`, `sched_setparam`, `setpriority` and
`ioprio_set` whatever their target, because target 0 of `setpriority` and
`ioprio_set` selects the caller's whole process group or user. The read-only calls
stay open. The filter also refuses directory watches (`inotify_init`,
`inotify_init1`, `inotify_add_watch` and `fanotify_init`). It refuses memory that
`RLIMIT_DATA` does not count: SysV shared memory, message queues and semaphores
(`shmget`, `msgget`, `semget`), `memfd_create`, and `mmap` with `MAP_GROWSDOWN` or
with `MAP_SHARED` and `MAP_ANONYMOUS` together. A SysV object would also outlive the
helper. `fallocate` fails with `EOPNOTSUPP`, on which glibc's `posix_fallocate`
writes the range instead, so a file cannot reserve space past its size. The helper
requires these restrictions to succeed before invoking either disc library.

No process can come from a confined one: the filter refuses `fork` and `vfork`
where the architecture has them, and `clone` without `CLONE_THREAD`, so threads
keep working and no descendant outlives the session. `clone3` is answered with
`ENOSYS`, on which glibc's `pthread_create` falls back to `clone`. `prctl`
refuses only `PR_SET_PDEATHSIG`: the runtime sets that signal before it applies
the filter, so neither the runtime nor code a disc runs can shed or change it,
and a confined process still dies with its parent.
[Landlock](https://docs.kernel.org/userspace-api/landlock.html) ·
[Seccomp filter](https://www.kernel.org/doc/html/latest/userspace-api/seccomp_filter.html)

DVD folder inputs accept the disc root or `VIDEO_TS`. Blu-ray folder inputs
accept the disc root or `BDMV`. For `BDMV`, libbluray receives the parent path
through the pinned descriptor while Landlock grants reads only within the
selected `BDMV` directory. Neighboring disc content stays outside its read scope.
[Confinement](src/confinement.h)

The JSON has `format` and `titles` fields. Each title contains `key`, `number`,
`duration` and `chapters`. Each chapter contains `number`, `start` and `end`. A
DVD title also contains `linear` and `entryPoints`; each of its entry points
contains `search` and `start`. A Blu-ray title also contains `entryPoints`; each of
its entry points contains `offset` and `start`, and a title with entry points also
contains `keyframeGap`. Durations and positions are seconds with nine decimal
places, measured on the title timeline from zero. Offsets are bytes. Chapter
numbers start at one.

DVD identity uses the disc's logical title number, for example `dvd:title:2`.
The reader follows the IFO title, part, program-chain and cell tables. Each chapter
includes the cells through the next part or the end of its program chain.
Alternative angle cells contribute the first angle's duration. A cell's playback
time is a time code at its authored rate. An NTSC time code counts 30 frames to
the second, and each frame lasts 1001/30000 s, so chapter starts and durations
match the title's presentation timestamps. [DVD parsing](src/probe.c)

`linear` is true when FFmpeg's DVD demuxer plays the title as its chapter table
lays it out. The demuxer reads one program chain in cell order and stops at a cell
change that goes back. A title is not linear when the disc marks it as a multi-PGC
or random title, when its chapters lie in more than one program chain or out of
program order, or when a cell before the last carries a command that jumps, calls
or links anywhere other than the next cell. The last cell's command runs after the
whole title has played. Catalog places the longest linear title of a backup on its
movie, or the longest title when none is linear.

An entry point is a time at which a DVD time search lands exactly. A time search
in libdvdnav finds the cell by summing the program chain's cell lengths as time
code, interpolates a block within that cell's block range, and starts at the VOBU
at or before that block. FFmpeg's DVD demuxer then stamps the first keyframe it
reads with the requested time. `search` is a time whose interpolation lands on the
first block of a VOBU, and `start` is where that VOBU's first video picture plays
in the title. The reader lists the start of every cell that is at least a second
long and, unless the cell is interleaved, a VOBU about every 30 seconds inside it.
For each listed VOBU it reads the NAV pack and the first video packet after it.
Entry points cover the program chain in which the title starts. A title has none
when it has alternative angles, forbids time play, or has chapters that leave that
program chain and return to it.

Blu-ray identity uses the playlist number, for example
`bluray:playlist:00001`. The `number` field is that playlist number and can be zero.
The reader requests every playlist from libbluray and sorts them by playlist
number. Chapter times and total duration come from angle zero, the first angle.
Menu playlists and short extras remain in the returned metadata. The caller can
associate those identities with authored playback and feature choices.
[Playlist and chapter API](https://videolan.videolan.me/libbluray/bluray_8h.html)

A Blu-ray entry point is a byte offset into a playlist's stream at which a
keyframe starts. FFmpeg's `bluray:` protocol answers a byte seek with libbluray's
`bd_seek()`, which moves to the access unit at or before the offset, so reading
from an entry point's offset is one byte seek that starts on its keyframe. A time
seek on that protocol is slow on a large title: libbluray lands on an access unit
while FFmpeg's I/O layer records the byte it asked for, so the transport stream
demuxer's timestamp search reads the wrong bytes at every step. The
[Transcode context](../../docs-book/part-2-developer-guide/contexts/transcode.md)
records the measurements.

The reader runs libbluray's time seek for every five seconds of the title and
records the offset and title time of the access unit it lands on. That time,
`start`, comes from the clip's EP map, which stores a presentation time without its
low 9 bits, so it lies up to 512 ticks of the 90 kHz clock (5.7 ms) before the
keyframe; libbluray reports a keyframe less than that before a clip's in time at
the clip's start. `keyframeGap` is the longest stretch between consecutive
keyframes in the clips' EP maps, or from the last of them to the playlist's end,
widened by those 512 ticks. It bounds the segment length of a stream copy without
reading the stream.

A playlist gets entry points only when its first clip starts on a keyframe and all
its clips play on one clock: each clip's presentation timestamps run at the same
offset from the title timeline, as across a seamless connection that keeps its
system time clock. FFmpeg passes timestamps through unchanged when it copies them,
so only then does a title time name one stream time. The reader lists at most
10,000 entry points per disc, about 13.9 hours of playlists, longest playlist
first; a playlist that does not fit gets none. The worker seeks in a title without
entry points with FFmpeg's time seek.

The arithmetic checks exercise DVD chapters spanning several programs and cells,
first-angle duration and PAL/NTSC frame conversion. They also cover time search
lengths, the search offset that lands on a given block, presentation timestamp
wrap, reading the PTS of a pack's first video picture, which cell commands let
playback continue, and title linearity. For Blu-ray they cover EP map times, the
single-clock test and the keyframe gap across clips. Synthetic fixture
verification uses the generated DVD and Blu-ray folders and images. Compare the JSON from both
representations to verify the same title identities and chapter timeline.
[Arithmetic checks](tests/probe_test.c) ·
[Disc fixtures](../../tests/Fixtures/DiscMenus/bluray/README.md)

The confinement checks run in child processes. They verify reads inside the
source, refused sibling and symlink reads, refused writes and metadata changes,
and denied IPv4, IPv6, Unix sockets and `io_uring`. A renamed file retains its
readable identity while its replacement is refused. The signal checks apply the
Landlock scope alone, the syscall filter alone and both together. Under each,
every signal syscall sends signal 0 to the parent, which runs the kernel's
permission check without delivering a signal. The confined process can still
signal itself. The filter checks aim at a sibling process the check starts before
it confines itself, under the filter alone and under the filter with the Landlock
rule. Each call passes values the sibling already has, such as its current
affinity mask and niceness, and succeeds before confinement. Under confinement
each one is refused, and afterwards the check compares the sibling's limits, mask,
niceness and policy with their values before.
[Confinement checks](tests/confinement_test.c) · [Filter probes](tests/filter_probes.h)

# DVD menu runtime

`baander-disc-menu` runs the authored navigation of one DVD-Video backup with
libdvdnav. The worker starts it in the scoped form, with an absolute library root
and a backup path relative to it. It applies the same descriptor pinning,
Landlock read rule and seccomp filter as the metadata reader, and it exits when
its parent process does: the parent-death signal is set before the filter is
applied, and the filter refuses process creation and any change to that signal,
so neither the runtime nor code a disc runs can leave a process behind or
outlive the job. Build it with a C++26 compiler and the libdvdnav and
zlib development headers. Debian packages are `g++`, `libdvdnav-dev` and
`zlib1g-dev`. `make check` builds both programs and runs the menu checks.

```sh
"$scratch/baander-disc-menu" dvd /absolute/library/root 'Film/Disc 1.iso'
```

Standard input takes one command per line, at most 128 bytes, with single
spaces between words:

| Command | Effect |
| --- | --- |
| `key up\|down\|left\|right\|enter` | Moves the highlight or activates the selected button. A direction key that selects a button with an authored auto action also activates it. |
| `pointer X Y`, `activate X Y` | Selects or activates the button at a coded frame pixel, for example within 720×480 for NTSC. Coordinates have one to four digits. |
| `menu root\|title\|chapter\|audio\|subtitle` | Calls the menu. A missing root menu falls back to the title menu. |
| `menu KIND TITLE SECONDS` | Plays title `TITLE` (1–99), places it at `SECONDS` of presentation time on the title timeline, then calls the menu. An authored resume continues from there. `SECONDS` has up to six integer and nine fractional digits. |
| `ended TITLE` | The viewer reached the end of the title the runtime reported last. The runtime sends a `navigate` with reason `ended`, places its navigation at the title's last VOBU and runs the post commands. |
| `stop` | Ends the runtime, as does the end of input. |

Any other line is answered with `ignored`, as is a call to a menu the disc lacks
and an `ended` that names a title other than the one reported last.

Standard output carries version 1 of the protocol as one JSON object per line.
A message with a `bytes` field is followed by exactly that many payload bytes.
An `overlay` is followed by `bytes` and then `actionBytes` more.

| Message | Meaning |
| --- | --- |
| `ready` | Navigation opened the disc. |
| `cell` | Program stream packs of one numbered navigation cell, in chunks of at most 1 MiB. |
| `presentation` | Complete cells that play `once`, `loop` or end in a `still`, with domain, coded size and display aspect. `stillSeconds` is the authored still time of a finite still and `null` otherwise. |
| `overlay` | Two RGBA PNGs of at most 2 MiB each: the composed subpicture with the selected button in its select colours, then with that button in its action colours. `actionBytes` is 0 when both colour sets draw the same image. The message also carries the button rectangles and the presentation they belong to. |
| `navigate` | The navigation moved, for the `reason` given: `activate` for an activation, `menu` for a menu call, `ended` for an `ended` command, `still` when a finite still's time has passed. Later presentations replace the earlier ones. |
| `title` | Navigation entered a title longer than 60 seconds that is not interactive. It reports the title key, chapter, title time in `seconds`, active audio and subtitle streams and their languages. |
| `ignored`, `error`, `stopped` | A refused command, a fatal failure, or the end of navigation. |

A presentation ends at a program chain change, at a cell the presentation
already contains, or at a still. The cells before a repeated cell play once, and
the repeated cells loop. When navigation returns to the presentation that last
waited after other cells played, those cells play once and the runtime captures
the returning presentation again, so that it follows them. Cells keep their own
timestamps, so a consumer transcodes each cell separately and joins the results.
Short titles, such as warnings and authored transitions, play inline as
presentations. An interactive program chain does too, whatever its length: one in
which a cell before the last holds a still until input or carries a command that
leads anywhere but to the next cell, or whose last cell links back into the chain.
Discs build quizzes and galleries this way. FFmpeg's DVD demuxer would end such a
title at its first jump back, and a player would not show its buttons. The runtime
reads the chains from the title set's IFO file, because libdvdnav does not expose
them. A chain in which more than 96 MiB of cells play in a row is reported as a
title, because the viewer would wait for the encode of all of them. A presentation
holds at most 256 MiB; the runtime fails at one that is larger.
[Program chain rules](src/dvd_chain.h)

The runtime waits for input during a loop or a still. A loop can start with a
cell that has no buttons, such as a short lead-in; the runtime then reads on
through the loop, without sending it again, and takes the buttons of the first
cell that has some. A finite still also ends when its authored time has passed.
The runtime starts that timer when its navigation reaches the still, which is
usually before the viewer sees it, then sends a `navigate` with reason `still`
and continues. Cell and program chain still times add up; a sum of 255 seconds
or more lasts until input. A disc can leave the button register pointing beyond
the current menu's buttons; the runtime then selects the first button, because
libdvdnav refuses direction keys and activation from that state. The runtime
reads the buttons of the disc's first button group, and each button's colour
group supplies its select and action colours. Each navigation reads at most
160,000 blocks before it must settle, and the search of a loop for its buttons
as many again.

Times in the protocol are presentation times: positions on the timeline of the
title's presentation timestamps. libdvdnav adds up the authored hh:mm:ss:ff cell
times with NTSC frames of 1/30 second, while an NTSC frame lasts 1001/30000
second. The runtime therefore multiplies NTSC navigation times by 1.001 for
`seconds` and divides `SECONDS` by 1.001 before seeking; PAL times need no
conversion. It takes the frame rate from the title set's video standard, which
all cells of a program chain share. On Harry Potter Disc 1, chapter 17 starts at
3,819.666667 seconds of navigation time and is reported at 3,823.486333
seconds.

The `seconds` of a `title` message is the time of the first VOBU the navigation
entered. At a chapter start it is the chapter's start. After a resume, it is
the time of the VOBU the navigation resumed at. The position form seeks with
libdvdnav's time map, which fails past the last cell and can step beyond a cell
in its last VOBUs, so the runtime holds the requested time at least one second
before the program chain's end. On Disc 1, resumes landed 0.1 to 0.7 seconds
after the requested time, and a request past the end resumed about 1.4 seconds
before the end.

The position seek and `ended` act on the program chain the title starts in,
which is the whole title when the title has one program chain. When the post
commands enter a further program chain of the same title, `ended` skips that
chain to its end as well. After the `navigate` with reason `ended`, the runtime
emits whatever the post commands lead to: presentations, a `title`, or
`stopped`.
[Menu runtime](src/menu.cpp) ·
[Command parsing](src/menu_protocol.h) · [Subpicture decoding](src/spu.h) ·
[Overlay composition](src/overlay.h) · [Menu checks](tests/menu_test.cpp)

# Blu-ray menu runtime

The same `baander-disc-menu` binary runs the authored HDMV or BD-J navigation of
one Blu-ray backup with libbluray when its first argument is `bluray`. The backup
is an ISO, a disc folder or its `BDMV` directory, given in the scoped form. The
fourth argument is an absolute session scratch directory. It must belong to the
runtime's user and grant no access to group or others. The runtime creates
`cache`, `persistent` and `tmp` in it, which only BD-J uses; the caller removes
the scratch after the runtime exits. Building the binary also needs
`libbluray-dev`.

```sh
"$scratch/baander-disc-menu" bluray /absolute/library/root 'Film/Disc 1.iso' /absolute/session/scratch
```

The runtime speaks version 1 of the DVD protocol, with these differences:

| Message or command | Blu-ray behaviour |
| --- | --- |
| `ready` | `format` is `bluray`, with the `libbluray` version and `bdj`, whether the backup has BD-J titles. |
| `cell` | One play item of a playlist as BDAV transport stream packets of 192 bytes. FFmpeg reads a presentation with the concat demuxer and the `concat,mpegts` format whitelist. |
| `presentation` | `container` is `mpegts`. `stillSeconds` is the authored still time of a timed still and `null` otherwise. |
| `overlay` | HDMV sends the interactive graphics plane as an indexed PNG. Its buttons are the graphics objects drawn on the current page, numbered in drawing order. BD-J sends its ARGB plane as an RGBA PNG without buttons. `button` is 0 because libbluray does not expose the selected button; the image shows it. `actionBytes` is 0: HDMV draws the activated button when it is pressed, and the runtime sends that frame as an overlay before `navigate`. |
| `title` | `titleKey` is the metadata reader's playlist identity, for example `bluray:playlist:00002`, and `title` is the playlist number. `seconds` and `chapter` are on the playlist timeline. `audio` and `subtitle` index the playlist's stream table from 0, and their languages are ISO 639-2 codes such as `eng`. |
| `menu root\|title` | Calls the top menu. Blu-ray has no chapter, audio or subtitle menus, so those are ignored. The position form seeks the reported title first, so an authored resume button resumes there. |
| `ended TITLE` | Continues after the end of the reported playlist, where the disc's program runs its next commands, after a `navigate` with reason `ended`. |
| `popup TITLE SECONDS` | Opens the HDMV pop-up menu of the reported title at the viewer's position, or closes the open one. |

The runtime reports a playlist of at least 60 seconds as a title, except in the
HDMV top menu. In an HDMV movie title it reports the playlist at once. Interactive
HDMV titles and BD-J titles can play either a menu or a title, so the runtime
holds back the playlist's first 16 MiB. An always-on HDMV page makes the playlist
a menu; a pop-up menu, or reaching 16 MiB, makes it a title. A BD-J playlist is a
title when the title's Java code hides its graphics within 300 ms of starting it.
A playlist that ends within the held bytes is a menu, unless BD-J hid its
graphics for it. libbluray starts reading at the entry point before an authored
mark, so a title starts at the first playlist mark or play item within the
following 1.1 seconds.

A play item that repeats within a presentation makes the rest of it loop. HDMV
closes its menu graphics at the loop point, so the runtime reads on, without
capturing, until the next pass draws the page. Infinite stills wait for input.
The runtime times a finite still, then sends a `navigate` with reason `still` and
continues, as the DVD runtime does. While a BD-J title waits for
input, the runtime polls libbluray every 20 ms and sends the plane 60 ms after
its last flush. Without a playlist, a BD-J overlay belongs to presentation 0.

A pop-up opens over a title the runtime reported, so a `popup` that arrives before
the runtime reports one is answered with `ignored`. The runtime seeks the title to
the given position and reads ahead, at most 64 MiB, until libbluray accepts the
pop-up key; a libbluray call that returns no data, as on a still, counts as 6,144
bytes toward those 64 MiB. The read-ahead also stops two 6,144-byte units before
the playlist's end, because reading the end would run the title's next commands.
When it reaches either limit, the runtime answers the `popup` with `ignored` and
goes on reading commands. Pop-up overlays belong to presentation 0 and carry
`popup: true`; a closing overlay carries `popup: false`. Keys, pointer and
activation then go to the pop-up. A command that jumps within the title reports
the title again at its new position. A command that leaves the title navigates as
from a menu.

Each navigation reads at most 1 GiB before it must settle, and a presentation is
at most 256 MiB. A libbluray call that returns only an event, or nothing, counts
as 6,144 bytes toward the 1 GiB, so a disc program that jumps between titles
without playing fails the navigation with the same error as one that reads too
much. Backups that still need AACS or BD+ decryption are refused.

Confinement uses two Landlock layers and the shared syscall filter. The first
layer grants reads within the backup and within the runtime files a BD-J title
loads after confinement: the Java 21 runtime at `/opt/baander/java`,
libbluray's Java archives, the multiarch library directory, the dynamic linker
cache and the fontconfig files and fonts. The worker image links that runtime
from the modules libbluray's classes need, and it holds its own configuration.
The first layer grants read-write access within the
scratch. A backup without BD-J titles then stacks a second layer that grants
reads within the backup only. Both layers request Landlock signal scoping where
the kernel offers it. Before confinement, the runtime caps each file it writes at
256 MiB with `RLIMIT_FSIZE` and its private writable memory at 2 GiB with
`RLIMIT_DATA`, soft and hard, which bounds the JVM's heap, thread stacks,
direct buffers and `malloc` and not the address space a JVM only reserves. It
also raises its own niceness to the native execution daemon's media niceness of
10 before the filter is applied, because the filter refuses `setpriority`; the
value holds for threads the runtime creates afterwards. It ignores `SIGXFSZ`,
so a larger write fails with `EFBIG`. The caps apply to each file and to the
whole runtime, BD-J or not. The worker bounds the scratch as a whole:
it measures the scratch every 2 seconds, counting each entry as at least one 4 KiB
block, and ends the session once the total passes 1 GiB. Between two checks the
runtime can write past that bound. The JVM
runs inside the runtime's process with `JAVA_TOOL_OPTIONS` that disable its
performance data file, select the serial collector, cap its heap at 256 MiB,
bound its code cache and metaspace, allow libbluray's own security manager and
move its temporary directory and home into the scratch. On Java 21 that manager
governs the disc's Java code: it refuses loading native libraries, replacing
the manager and file access outside the disc and its storage. The
operating-system confinement stays the boundary and holds without the manager.
The JVM cannot read `/proc/self/maps`; it warns that it cannot
locate the primordial thread's stack and continues.
[Blu-ray runtime](src/bluray_menu.cpp) · [Graphics planes](src/bluray_overlay.h) ·
[Blu-ray confinement](src/bluray_confinement.h) ·
[libbluray API](https://videolan.videolan.me/libbluray/bluray_8h.html)

`make check` adds the plane, PNG and layered confinement checks. It also checks
signals under both layers, including one to a thread of the confined process,
the filter probes under the first layer and after the narrowing layer, a write
past the file-size cap, that the decoder refuses an object without width, and how
the read budgets of a navigation and a pop-up charge each libbluray call.
With `BLURAY_FIXTURES` set to a directory that holds the generated `hdmv`,
`popup/ORIGINAL_POPUP`, `bdj` and `bdj-probe` folders and their images, it also
builds a runtime that reports titles from 11 seconds and
drives it through the folder and image of each fixture. The HDMV and BD-J drives
read the runtime's file-size limit, data-size limit and niceness from `/proc`, and
the BD-J drive sends `popup` before any playlist starts and expects `ignored`. The
HDMV drive also checks that
navigation runs on one thread, because the narrowing layer covers only the thread
that applies it; the probe drive checks that the JVM reports the 256 MiB heap
under libbluray's security manager. That
check needs Python 3 and the Java runtime at `/opt/baander/java`, which only the
worker image holds. It stays in Python as a named exception of the repository's
Python boundary test, which accepts this Makefile's `bluray-fixture-check` rule as
its only caller. Outside that image, set `BLURAY_JAVA_HOME` to a runtime
linked the way the image's `builder-java-runtime` stage links it; a Debian JRE
keeps its configuration under `/etc`, which confinement no longer grants. The
HDMV menu clip is larger than 1 MiB, and the check requires it to arrive in
several `cell` chunks. When FFmpeg is installed, the check also decodes the first
HDMV menu presentation.

The probe drive reads the probe disc's `BAANDER_PROBE` lines from the runtime's
error output, wherever in the line the marker appears: with the security
manager in force the Xlet's write to the raw standard-error descriptor is
refused, so libbluray's logger prints its lines with a reporting-source prefix,
while without the manager they arrive on the descriptor directly. It checks
that disc Java code is refused reading `/etc/passwd`,
running a program and opening a socket, that libbluray's security manager
governs it with the heap the JVM reports, and that the manager refuses the
probe's `/etc/shadow` check, its protocol write, its `System.load`, its
`jsound` load and its attempt to clear the manager. When the disc's native
library loads, it checks that the filter refuses each of its calls on the
runtime's parent, its shared and `memfd` memory, its directory watch, its
`fallocate`, its `fork` and its attempt to change the parent-death signal; with
the manager in force the probe cannot even write the library into the scratch,
so those `native` lines do not appear and the drive expects their absence. It
checks that the thread key raises the runtime's thread count by about 300, and
accepts the probe's forged `error` message only when the probe reports writing
it. It prints without checking what other decisions own: the bytes the file key
wrote. The BD-J and probe drives also report the runtime's peak data size and
threads from `/proc`.
[Blu-ray checks](tests/bluray_menu_test.cpp) ·
[Fixture check](tests/bluray_fixture_check.py) ·
[Fixtures](../../tests/Fixtures/DiscMenus/bluray/README.md)

```sh
make -C packages/baander-disc-runtime OUTPUT="$scratch/baander-disc-probe" \
  BLURAY_FIXTURES=/absolute/scratch/new-disc-fixtures check
```

# Confined media commands

The worker runs every FFmpeg and ffprobe command on a disc title through the
`confine` mode of `baander-disc-menu`. FFmpeg's DVD demuxer and Blu-ray protocol
open the backup's members by name and follow symbolic links. The library scan
refuses a backup whose members resolve outside it, but a member replaced by a link
after that check would still open. The mode closes that window: the command runs in
a Landlock domain that reads only beneath the backup and the system paths below.

```sh
baander-disc-menu confine --read /library/Film/VIDEO_TS --write /cache/job -- \
  /usr/bin/ffmpeg -f dvdvideo -title 1 -i /library/Film/VIDEO_TS … /cache/job/manifest.mpd
```

Each `--read` names the input path FFmpeg opens: an ISO image, a `VIDEO_TS`
folder, or the folder that holds a Blu-ray `BDMV`. libbluray also lists that
folder and looks for its `AACS` entries, so the whole folder is readable. Each
`--write` names a directory the command writes into. Paths are absolute, with at
least one `--read` and at most eight of each option. The program is
`/usr/bin/ffmpeg`, `/usr/bin/ffprobe` or one of the
[programs for documents](#confined-programs-for-documents). Invalid arguments return
status 2.

The mode closes inherited descriptors above standard error. It opens each read path
with `openat2` and `RESOLVE_NO_SYMLINKS`: the caller passes the canonical path the
library resolved, so a path with a component that has since become a link is
refused. One Landlock ruleset handles every filesystem right of ABI 3 and grants
FFmpeg and ffprobe:

| Path | Access |
| --- | --- |
| Each read path | Read files; list it when it is a folder |
| Each write directory | Read, list, write, truncate, create and remove regular files |
| `/usr` | Read, list and execute |
| `/etc`, `/proc`, `/sys` | Read and list |
| `/dev/null`, `/dev/zero`, `/dev/full`, `/dev/random`, `/dev/urandom`, `/dev/dri`, `/dev/nvidia*` | Read and write; list `/dev/dri` and `/dev/nvidia-caps` |

The system paths cover what FFmpeg, its libraries and the VA-API driver opened in
the worker image: the linker cache, time zone, name service and driver
configuration in `/etc`, GPU topology in `/sys`, and the overcommit setting and
mount table in `/proc`. The worker container recipe refuses media mounts beneath
any of them. A
process in a Landlock domain cannot ptrace-access a process outside it, so `/proc`
exposes no other process's environment, memory or descriptors. The rest of `/dev`
stays closed, `/dev/shm` included. Device ioctls stay unhandled, because VA-API
needs them on the render node. Where the kernel offers them, the ruleset also
refuses TCP binds and connections (ABI 4) and scopes signals and abstract Unix
sockets to the domain (ABI 6). The mode then sets `PR_SET_NO_NEW_PRIVS`, enters the
domain and executes the program in place. The native execution daemon's process
group, CPU accounting and signals therefore reach FFmpeg itself.

Landlock checks every open against the inode a name resolves to. A member linked
outside the read path is refused with `EACCES`, as is a read path swapped for
another folder after the mode pinned it, and an output outside the write
directories. Without Landlock ABI 3 the mode exits with status 1 before the program
runs, as the metadata reader and the menu runtime refuse to open a disc. Any other
confinement failure also returns 1.
[Command confinement](src/command_confinement.h) ·
[Landlock](https://docs.kernel.org/userspace-api/landlock.html)

## Confined programs for documents

Poppler's `/usr/bin/pdfinfo`, `/usr/bin/pdftotext` and `/usr/bin/pdftoppm` parse a PDF
that anyone may have written, and `/usr/bin/tesseract` reads the picture of one of its
pages. `/usr/bin/baander-comic` opens a [comic](#comics) or a book. They run through the
same mode under tighter rules:

```sh
baander-disc-menu confine --read "/library/Sample Weekly 52.pdf" --write /tmp/scratch -- \
  /usr/bin/pdftoppm -jpeg -f 1 -l 8 "/library/Sample Weekly 52.pdf" /tmp/scratch/page
```

With `--document` as the first option, FFmpeg and ffprobe run under these rules too: for
the picture of a page, which the comic decides, instead of a disc.

```sh
baander-disc-menu confine --document --read /tmp/scratch/7 --write /tmp/scratch -- \
  /usr/bin/ffmpeg -f jpeg_pipe -i /tmp/scratch/7 … /tmp/scratch/page-7.jpg
```

`/usr/local/bin/php` reads what `baander-comic` unpacked of an EPUB book into the write
directory. It runs a script of the application, so its read paths are the code: files, or
a folder with classes. In all else it is held to the same rules. The launcher does not look
at the script; the native execution daemon admits PHP for the reader of books alone.

```sh
baander-disc-menu confine --read /var/www/html/bin/book-reader.php \
  --read /var/www/html/src/Transcode/Infrastructure/Book --write /tmp/scratch -- \
  /usr/local/bin/php -n … /var/www/html/bin/book-reader.php facts /tmp/scratch
```

For the other programs the read path must be a regular file, the document or the picture; a
folder is refused. The ruleset grants:

| Path | Access |
| --- | --- |
| The document or the picture, or the code of a script | Read; list a folder |
| The write directory | Read, list, write, truncate, create and remove regular files |
| `/usr` | Read, list and execute |
| `/etc/ld.so.cache`, `/etc/fonts`, `/var/cache/fontconfig` | Read and list |
| `/dev/null` | Read and write |

The system paths are those that Debian's programs opened in the CI image. Inside the
domain the mode sets two limits that the program cannot raise: 512 MiB of private memory
(`RLIMIT_DATA`) and 16 MiB for each file it writes (`RLIMIT_FSIZE`), or 64 MiB for the
comic reader, whose pages can be large PNG files, and for PHP, which writes the text of a
whole book. It then installs the
[syscall filter](src/confinement.h) of the disc runtimes, which refuses sockets of every
family, connections and new processes. Landlock alone leaves pathname Unix sockets, UDP
and new processes open, and before ABI 4 TCP as well. The mode sets no time limit; the
caller ends a run that takes too long. Nobody waits for Tesseract, so the mode starts it
at niceness 19, the lowest CPU priority.

The exit status alone does not show that a run reached the memory limit. When `pdftoppm`
gets no memory for a page, it writes a picture of one pixel, prints `Out of memory` and
exits with 0.

## Comics

A comic is a ZIP, RAR, 7-Zip or TAR archive with a picture for each page. `baander-comic`
reads it with [libarchive](https://libarchive.org/), whose development files the build
needs (`libarchive-dev` in Debian).

```sh
baander-comic list ARCHIVE FILE
baander-comic extract ARCHIVE DIRECTORY BYTES RANGES
```

`list` writes a line for each file of the archive: its number among all entries, its size
or `-1` where the archive does not say it, and its name in hexadecimal digits. `extract`
writes the entries of the given numbers, such as `3,7-12`, as files that are named by
their number, each with its first `BYTES` bytes or, for `0`, whole. A name from the archive
never becomes a path, an argument or a line of the output, so an entry named
`../../etc/passwd` is a page like any other. Links and folders are left out. A name in a
known encoding is printed as UTF-8, and any other one as its bytes.

A damaged entry keeps the bytes that came before the fault, and the next one is read when
libarchive can go on. A cut archive lists what stands before the cut.

| Exit status | Meaning |
| --- | --- |
| 0 | Done |
| 1 | The archive cannot be read, or not to the last wanted entry |
| 2 | Invalid arguments |
| 3 | The archive needs a password |
| 4 | It has more than 100,000 entries |
| 5 | A file could not be written |

[Comic reader](src/comic.c) · [Comic checks](tests/comic_test.c)

## Checks

The command checks run the mode in child processes, with a shell and `cat` in
place of FFmpeg. They read inside a folder and an image. They refuse a linked
member, a sibling of an image, a linked read path or ancestor, writes outside the
write directory, new directories and links, files in `/dev/shm`, execution outside
`/usr` and an inherited descriptor. A check swaps the folder for a link after
confinement. Others test the TCP, abstract socket, signal and `/proc` boundaries,
and a seccomp filter simulates a kernel without Landlock. Given the built binary
and an installed FFmpeg, the checks also convert a raw frame under the real mode
and refuse a linked input and an output outside the write directory.

`head` stands in for the programs for documents. It reads its document and is refused a second
file, `/etc/passwd` and its own `/proc` entries; a link and a folder are refused as the
document. A confined process then tries a socket of every family in four types, a
connection to a listening Unix socket in its own write directory and a new process. All
are refused, under the kernel's Landlock version and under ABI 3, which has no network
rules. Another process exceeds the memory limit and the file size limit, and `truncate`
the larger one of a program that has its own. `cat` reads `/etc/passwd` as a program for
discs and is refused it with `--document`. `tail` stands in for a script: it reads two files of
its folder and nothing beside it, and passes the same socket and process checks. The built
binary runs PHP itself, which reads its folder and is refused another file, a connection and
a second process. This package builds before Poppler and Tesseract are installed, so
application tests run them, and FFmpeg on the pages of comics, under the mode.
[PDF test](../../tests/Integration/Transcode/PopplerDocumentTest.php) ·
[Comic test](../../tests/Integration/Transcode/ComicArchiveTest.php) ·
[Book test](../../tests/Integration/Transcode/BookArchiveTest.php) ·
[Command checks](tests/command_confinement_test.c)
