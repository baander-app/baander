# TV Box

This page sets up a living-room TV box that boots straight into Bånder's
10-foot client, runs the arrival checks that decide whether the box's HDR10
output and decoding are usable on the TV, and explains how to read and recover
from the qualification tool's results. The box is an x86-64 mini PC running
openSUSE Tumbleweed, connected to the TV and, when used, a receiver through
HDMI, with a USB HDMI-CEC adapter for the TV remote.

The [client README](../../../ui/qt/README.md) describes the build and its
library layout. The [Install](../getting-started/installation.md) chapter
covers the Bånder server that the box signs in to.

## Before you start

Have these ready before installing the box:

- The x86-64 mini PC with an Intel N150-class graphics processor (or the
  selected AMD box), its power supply and network connection.
- An HDR10-capable TV and HDMI cable; a receiver between the box and TV if
  surround audio goes through one.
- A USB HDMI-CEC adapter, such as a Pulse-Eight adapter, plugged into a USB
  port on the box and the TV's CEC-capable HDMI input.
- The Bånder server's base URL, for example `https://baander.app`.
- The TV package, `baander-tv`, for the client revision you are installing. No
  release carries it yet, so build it from a checkout with
  `ui/qt/packaging/build-rpm.sh`, as the
  [client README](../../../ui/qt/README.md#tv-box-session-and-rpm-package)
  describes. The package carries the client, `kwin_wayland` session files, the
  LGPL FFmpeg and libmpv libraries, and the HDMI-CEC udev and systemd files.

## Install the box session

Install the TV package on openSUSE Tumbleweed with `zypper`. The package creates
the `baander` user, adds it to the `tss` group that owns `/dev/tpmrm0`, installs
the Wayland session file that runs `kwin_wayland` with the client as its only
application, and installs the SDDM autologin drop-in. The session starts no
`plasmashell`; the client fills the screen.

The HDMI-CEC setup attaches the USB adapter with `inputattach`, sets the CEC
logical addresses with `cec-ctl` from a systemd unit, and installs a udev rule
that lets the `baander` user open `/dev/cec0`. Check that the adapter appears
and is readable by the app user:

```sh
ls -l /dev/cec*
sudo -u baander test -r /dev/cec0 -a -w /dev/cec0
```

The client sends `<Image View On>` followed by an `<Active Source>` message
through `/dev/cec0` when a send plays or a send prompt opens, so the TV wakes
and switches to the box. If the adapter is absent, the qualification tool
skips the CEC checks with a reason instead of failing them.

## Configure the server address

The box reads `$XDG_CONFIG_HOME/baander/box.conf`, which is
`~/.config/baander/box.conf` for a regular user and
`/var/lib/baander/.config/baander/box.conf` for the packaged box user. Set
`BAANDER_BOX_CONFIG` to use another file. It is a plain `key=value` file with
`#` comments. Set `server_url` to the Bånder server's base URL, with no path,
query or fragment, and optionally name the device:

```ini
# Bånder TV box
server_url=https://baander.app
device_name="Living room TV"
refresh_rate_matching=on
```

`server_url` is the origin the client sends requests and live-socket
connections to. If the file omits `server_url` or holds an invalid one, the
client opens a server setup screen on the TV instead of failing sign-in: choose
a server that it found in the network, or enter the server's http/https origin
with the on-screen keyboard and select **Connect**. The client writes
`server_url` back to `box.conf` atomically, keeping the other keys and
comments, and begins sign-in without a restart. **Settings** > **Server** on
the TV opens the same screen later. `device_name` is the name shown
when a member approves the box from a phone or the web app. Set
`refresh_rate_matching=off` to stop the client from matching the TV's refresh
rate to a video's frame rate; it defaults to on. Restart the session after
changing the file by hand.

**Settings** > **Size of text and pictures** on the TV changes between Small,
Normal and Large. A smaller size shows more on a page. A TV box starts with
Large, which can be read from across the room.

Members sign in on the TV by scanning the QR code or opening the address with
the short code and approving the box from the web app or a phone. Each member
gets their own entry on the box. A member's DPoP key stays in the box's TPM
when the TPM probe signs 40 proofs within 500 ms; otherwise the client stores
it in a `0600` file under the app's data directory. **Settings** >
**Technical details** on the TV shows which storage is in use. A member who
has forgotten their PIN removes it by approving the box again. In the web app,
a member can see and revoke the box's sign-ins from device management.

An administrator sees every library on the TV, as in the web app, but administers nothing
there. Whoever uses the TV can then open all of them, unless the administrator protects
their entry with a PIN. Another member sees the libraries that they were granted.

## Run the arrival check on the day the box arrives

Test HDR10 output before the shop's return window closes. On Tumbleweed with
Plasma on Wayland, enable HDR on the TV output with `kscreen-doctor` (or the
desktop's display settings), then play an HDR10 HEVC 10-bit clip and an AV1
clip with the pinned standalone mpv build. Use the prototype's clips or
another HDR10 HEVC 10-bit clip and AV1 clip:

```sh
/path/to/lgpl-media/bin/mpv --no-config --vo=gpu-next --gpu-api=vulkan \
    --hwdec=auto --target-colorspace-hint=yes --fullscreen --osd-level=0 \
    --keep-open=yes /path/to/hdr10-hevc10.mkv

/path/to/lgpl-media/bin/mpv --no-config --vo=gpu-next --gpu-api=vulkan \
    --hwdec=auto --target-colorspace-hint=yes --fullscreen --osd-level=0 \
    --keep-open=yes /path/to/av1.mkv
```

Check the TV's input information shows HDR10, check hardware decoding is
active in mpv's statistics, and confirm the dropped-frame count stays steady.
Repeat after suspending and resuming the box. A cold boot and a resume that
show HDR10, hardware decoding and no growing dropped-frame count are the
arrival bar. If HDR10 output fails at cold boot or after resume within the
return window, stop the box setup and switch to the AMD mini PC the owner
chose as the fallback, rather than settling for SDR.

## Run the qualification tool

Run the installed `baander-qualify` command on the box, or from a source
checkout after building the client with the LGPL media prefix as
[the client README](../../../ui/qt/README.md#build-and-test) describes:

```sh
ui/qt/build/tools/qualify/baander-qualify
```

The tool runs its checks and shows the result full screen on the TV. Each
line has a PASS, FAIL or SKIP badge and word, the check name and the observed
detail. Use Up and Down (and Page Up or Page Down) to scroll; Back or Escape
closes the window. The exit status is 0 when no check failed, 1 when any check
failed, and 2 for a usage error or an unreadable fixture. A SKIP is not a
failure; on a desktop without CEC or TPM, those checks skip while the others
run.

The decode checks play short embedded HEVC 10-bit and AV1 clips for 60 seconds
each by default so they can measure hardware decoding and dropped frames. Use
`--window-seconds 20` for a shorter run or a larger value for a longer one.
The HDR refresh-rate check briefly switches the output to 23.976 Hz and
restores the previous mode, so leave the TV on and do not run it while someone
is watching.

Useful invocations:

```sh
# Show the full-screen screen, the default
baander-qualify

# Print human-readable PASS/FAIL/SKIP lines without a window
baander-qualify --no-window

# Print JSON for a record or support report
baander-qualify --json > qualification.json

# Format a recorded result on the TV again, or preview the built-in sample
baander-qualify --fixture qualification.json
baander-qualify --sample
```

The JSON output has `tool` (`baander-qualify`), `schemaVersion` (1), `status`
(`pass` or `fail`), a `summary` object with `pass`, `fail`, `skip` and `total`
counts, and a `checks` array. Each check has `id`, `name`, `status` (PASS,
FAIL or SKIP), `detail` and optional `metrics`. The `--fixture` and `--sample`
modes use the same formatter as live checks and open no hardware probes.

## What the checks cover

| Check | PASS when | SKIP or FAIL when |
| --- | --- | --- |
| HDR10 output at cold boot, after resume, and across a 23.976 Hz to 60 Hz switch | KWin Wayland reports compositor colour management, Vulkan is available, HDR10 is active, and the switch restores the 60 Hz mode | Skips without a KWin Wayland display session. A failure names the observed KWin output state from `kscreen-doctor -o` |
| HEVC 10-bit and AV1 hardware decoding | The decoder is present, mpv reports hardware decoding active, and dropped frames rise by at most one per 30 seconds over the window | Skips when libmpv, FFmpeg, a display, a GPU render node or a VAAPI/Vulkan driver is absent |
| AC-3, E-AC-3, DTS-HD and TrueHD passthrough | mpv accepts the passthrough codec on an HDMI or DisplayPort audio device | Skips without an audio output device. The receiver or TV must show the bitstream format while playing; that confirmation is physical |
| Bit-perfect output at 44.1 and 96 kHz | `MusicEngine` reports bit-perfect output while the output format matches the source rate | Skips without an audio output device or libmpv |
| HDMI-CEC remote keys and TV wake | The input layer's CEC probe reports keys arriving and the wake message sent | Skips when `/dev/cec*` is absent, or when the input-layer CEC probe is not attached |
| Gamepad | SDL3 reports a connected gamepad | Skips when no gamepad or SDL3 probe is present |
| TPM 2.0 key storage | The TPM is present, opens as the `baander` user, and signs 40 proofs within 500 ms | Skips when no TPM device exists. Fails when a present TPM cannot be opened or signs too slowly; the client then uses `0600` files |
| Kiosk boot session | The box is booted in a Bånder kiosk session with Wayland, `kwin_wayland` running and no `plasmashell` | Skips when not booted in the kiosk session; fails when the session is not Wayland, KWin is absent or `plasmashell` is running |

For a box qualification, every required check must show PASS; a SKIP on the
box hardware means the expected device or probe is missing and should be
investigated before relying on that capability.

## Reading and keeping results

On the TV, the PASS or FAIL badge at the top shows the overall result and the
line beneath it counts passed, failed and skipped checks. Each row's badge
shows PASS, FAIL or SKIP in text and colour, and its detail line names the
observed state so a failure explains what the probe saw. For example, a failed
HDR check names the KWin output state such as `HDMI-A-1 3840x2160@60.000 Hz;
HDR disabled`, and a failed TPM check gives the opening error or signing
time.

Keep the JSON output when you are assessing a box or changing firmware. You
can show it on the TV again with `--fixture`, or read the `summary` and each
check's `detail`. The sample report uses a passing box result with one skipped
gamepad check.

## Recovery and troubleshooting

- **The TV shows a desktop or a panel is visible.** The box is not in its
  single-app kiosk session. Check the kiosk session marker in the environment
  (`XDG_SESSION_DESKTOP` or `DESKTOP_SESSION` naming the Bånder session), make
  sure `kwin_wayland` runs without `plasmashell`, and restart the session.
  `baander-qualify` reports the detected session, Wayland, KWin and
  `plasmashell` state in the Kiosk boot session line.
- **The server cannot be reached or sign-in fails.** Check `server_url` in
  `/var/lib/baander/.config/baander/box.conf` (or the `BAANDER_BOX_CONFIG`
  file) for the server origin and confirm the box can reach
  it; if the address is missing or invalid, enter it on the TV server setup
  screen with the remote's on-screen keyboard. The sign-in screen shows the
  configured address and retries automatically. If a member's entry is marked for approval again, approve it
  from the phone or web app; if a different account approved the code, add
  that account as a new member.
- **HDR is missing after resume or a refresh-rate switch.** Run
  `kscreen-doctor -o` to see the KWin output state, then rerun
  `baander-qualify --no-window` and keep its output. The HDR checks name the
  output state they observed and fail if compositor colour management, Vulkan
  or HDR10 is missing. If the output mode was left at another rate, restore
  the 60 Hz mode with `kscreen-doctor` and verify it again. If HDR10 cannot
  be restored on the box within the return window, use the agreed AMD fallback.
- **The TV remote does not work over CEC.** Check that the USB adapter is
  attached, `/dev/cec*` exists and the `baander` user can open it, and that the
  package's systemd and udev files are installed. The CEC checks skip when no
  adapter is present and name the input-layer probe's result when one is
  present.
- **TPM checks fail or keys use files.** Confirm `/dev/tpmrm0` exists, is
  owned by `root:tss` with mode `0660`, and `baander` is in the `tss` group.
  A TPM that is absent makes the check skip; one that cannot be opened or
  signs 40 proofs over 500 ms fails and the client stores member keys in
  `0600` files instead. **Settings** > **Technical details** on the TV shows
  which backend new keys use.
- **Audio passthrough or bit-perfect checks fail.** Check the HDMI or
  DisplayPort audio device in `/proc/asound/pcm` and the receiver's input. A
  missing audio device skips both families; a present analog device or a
  resampled output fails the relevant check. For passthrough, confirm the
  receiver or TV displays the bitstream format during playback.
- **Reset a confused session.** Stop the client, restart the box session, and
  capture `baander-qualify --json > /tmp/qualification.json` before changing
  hardware or settings. Do not change media library permissions or delete
  library files while diagnosing playback.

## Verification status

The qualification tool and its offscreen tests cover the pass, fail and skip
outcomes with injected probes, recorded-result formatting and the TV screen
layout. Physical checks of HDR10 on KWin, hardware decoding, passthrough on a
receiver, bit-perfect output, the HDMI-CEC adapter, a gamepad, TPM signing
speed on the box and the RPM kiosk boot have not been run in the repository's
automated checks; record their results on the actual box with the TV and
receiver attached.
