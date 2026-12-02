# Disc menu browser regression checks

These checks send keys from Chromium and read the compositor's frames. The title
case selects the colour-bars extra. The pop-up case moves from the red first scene
to the blue third scene, then checks the reported chapter and time. The four seconds
of green video between those scenes distinguish the seek from ordinary playback.
[Browser assertions](verify.cjs) · [Fixture generator](../bluray/README.md)

The DVD chapter case renders the original authored DVD menu, moves its highlight
through the title buttons, and activates BLUE SCENE 2. It verifies the green
second-chapter marker in decoded video and the runtime's title and chapter.
[DVD fixture](../dvd/README.md)

Build the proof image from a local Debian trixie Baander release-worker image.
Without `BAANDER_PROOF_BASE` the build uses `baander-worker:local`. The probe runs on
the worker's PHP and needs its FFI and GD extensions. Install the Web workspace
dependencies and Playwright's Chromium on the host; the host runner needs PHP 8.5
with the pcntl extension. Run the commands from the repository root with
`release_worker_image` set to the local image tag and `disc_fixtures` set to the
generated Blu-ray fixture directory.

```bash
docker build --build-arg BAANDER_PROOF_BASE="$release_worker_image" \
  -t baander-disc-menu-proof:local tests/Fixtures/DiscMenus/browser

results=$(mktemp -d)
runner=tests/Fixtures/DiscMenus/browser/run.php
image=baander-disc-menu-proof:local
php "$runner" "$image" hdmv "$disc_fixtures/hdmv" "$results/hdmv-folder"
php "$runner" "$image" hdmv "$disc_fixtures/hdmv.iso" "$results/hdmv-iso"
php "$runner" "$image" popup "$disc_fixtures/popup/ORIGINAL_POPUP" "$results/popup-folder"
php "$runner" "$image" popup "$disc_fixtures/popup.iso" "$results/popup-iso"
```

After generating the DVD fixture, run its folder and ISO cases with `dvd_fixtures`
set to that fixture directory.

```bash
php "$runner" "$image" dvd-chapter "$dvd_fixtures/folder" "$results/dvd-folder"
php "$runner" "$image" dvd-chapter "$dvd_fixtures/authored-dvd.iso" "$results/dvd-iso"
```

Build the `runtime` target with a different tag to reproduce the failures with
stock VLC. The patched target builds a replacement Blu-ray demux module against
the pinned VLC development package. The patch polls libbluray events after
navigation input with a zero-byte read and refreshes the chapter on a seek.
[Build definition](Dockerfile) · [Navigation patch](vlc-bluray-navigation.patch)

Each check mounts one read-only fixture in a disposable container with a bounded
scratch filesystem and external networking disabled. The host runner relays keys
and frames through loopback and writes screenshots and logs in the case directory.
[Runner](run.php) · [Probe](probe.php)
