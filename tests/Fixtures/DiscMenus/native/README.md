# Native disc menu checks

## HDMV

[`qualify.c`](qualify.c) checks libbluray navigation against the authored disc menu
fixtures. It accepts a Blu-ray folder or ISO and returns a failing exit status when
an expected event, rendered selection or command is missing. The authored button
selects the playlist through `bd_play`, `bd_read_ext` and `bd_user_input`.

Build it with a C11 compiler, libbluray development headers and the libbluray shared
library. ISO reads also need the runtime's UDF support. [`qualify.sh`](qualify.sh)
builds the driver in scratch, runs all four cases, compares the selected title
bytes and decodes a video frame with FFmpeg. Run it from the repository root:

```sh
php scripts/test.php run disc-menu-runtime \
  /absolute/path/to/hdmv /absolute/path/to/hdmv.iso \
  /absolute/path/to/ORIGINAL_POPUP /absolute/path/to/popup.iso
```

You can also build the driver in scratch and run individual cases.

```sh
scratch=$(mktemp -d)
cc -std=c11 -O2 -Wall -Wextra -Werror \
  $(pkg-config --cflags libbluray) \
  tests/Fixtures/DiscMenus/native/qualify.c \
  $(pkg-config --libs libbluray) -o "$scratch/qualify"

"$scratch/qualify" hdmv /absolute/path/to/hdmv
"$scratch/qualify" hdmv /absolute/path/to/hdmv.iso
"$scratch/qualify" popup /absolute/path/to/ORIGINAL_POPUP
"$scratch/qualify" popup /absolute/path/to/popup.iso
```

The `hdmv` mode expects the menu fixture whose first-play opens playlist 0. It checks
that Down changes the rendered selection, Up restores it, and Down followed by Enter
executes the authored button for title 2 and playlist 2. A top-menu call must restore
the original menu graphics.

The `popup` mode expects the pop-up fixture whose first-play starts feature playlist
5. It checks the explicit POPUP key, selection changes, the chapter picker, and the
command that selects the second chapter. It then reopens and hides the pop-up and
requires feature packets and logical playback time to advance without a playlist
stop or title change. These expectations are encoded in `qualify_hdmv` and
`qualify_popup`; this driver is specific to those authored fixtures.

The optional capture-directory argument points to an existing directory. Each overlay FLUSH
writes a PPM image decoded from the original callback RLE bitmap and palette.
Transparent pixels appear black. In `hdmv` mode the driver also writes
the first 40 nonempty blocks of playlist 2 to `selected.m2ts`. Capture filenames
repeat, so use a separate directory for each invocation.

```sh
mkdir "$scratch/folder" "$scratch/iso"
"$scratch/qualify" hdmv /absolute/path/to/hdmv "$scratch/folder"
"$scratch/qualify" hdmv /absolute/path/to/hdmv.iso "$scratch/iso"
cmp "$scratch/folder/selected.m2ts" "$scratch/iso/selected.m2ts"
ffmpeg -v error -i "$scratch/iso/selected.m2ts" \
  -frames:v 1 -f framemd5 "$scratch/selected.framemd5"
```

Exit status is 0 for passed assertions, 1 for failed qualification or capture I/O,
and 2 for invalid arguments. Standard output records the library version, events,
input results, graphics hashes and assertions. Each navigation wait has a bounded
read budget.

## DVD-Video

Build and run the [DVD fixture](../dvd/README.md) with a C++17 compiler,
`pkg-config` and the libdvdnav development headers. Give the check a new
capture directory with an existing parent.

```sh
bash tests/Fixtures/DiscMenus/native/test-dvd.sh \
  /absolute/scratch/dvd/folder /absolute/scratch/dvd/authored-dvd.iso \
  /absolute/scratch/dvd-native-capture
```

The check records the original menu video, subpicture packets, palette and
highlight rectangles. Two Down inputs and activation enter the authored
selection at title 2, chapter 2. Compare the menu, palette and selected chapter
bytes from the folder and ISO. [DVD navigation check](qualify-dvd.cpp)

## BD-J

Build and run the [BD-J fixture](../bluray/README.md) with a C++17 compiler,
`pkg-config`, the libbluray headers and the BD-J runtime. The Debian proof used
libbluray 1.3.4, `libbluray-bdj`, OpenJDK 21 and Xvfb. Set `JAVA_HOME` to that
JRE. Give the check an existing capture directory with room for its two output
subdirectories.

```sh
xvfb-run -a bash tests/Fixtures/DiscMenus/native/test-bdj.sh \
  /absolute/scratch/new-disc-fixtures/bdj \
  /absolute/scratch/new-disc-fixtures/bdj.iso \
  /absolute/scratch/bdj-native-capture
```

The check records the authored interactive graphics plane before and after
Right. Enter selects playlist 2. The check compares both captured planes and the
selected transport stream bytes between the folder and ISO.
[BD-J navigation check](qualify-bdj.cpp)

Developer visual review uses the Baander browser preview to check the composed
background, artwork, highlights and transitions. These fixture commands capture
the native graphics and navigation events for that work.
