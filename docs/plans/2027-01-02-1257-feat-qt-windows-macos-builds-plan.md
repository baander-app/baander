---
title: Qt App on Windows and macOS - Plan
type: feat
date: 2027-01-02
topic: qt-windows-macos-builds
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Qt App on Windows and macOS - Plan

## Goal Capsule

- **Objective:** People with a Windows PC or a Mac can install Bånder's desktop app and use it, and a change to the app no longer breaks those systems unnoticed.
- **Means:** GitHub's Windows and Mac machines build and test the app on every change to it, and each run offers unsigned packages to try (KTD1).
- **Product authority:** The owner decided the scope on 2 January 2027. Signing and a public release are not active scope.
- **Authority:** Requirements win over technical decisions, and those win over unit texts. A change of scope goes to the owner.
- **Stop conditions:** Stop and ask when a target can pass only by taking a capability out of the app, when something would cost money, or when a secret or an Apple account is needed.
- **Execution profile:** The units land on `master` in verified checkpoints, as `AGENTS.md` says, without a pull request. Runs on Windows and macOS happen on GitHub only.
- **Who finishes:** The implementing session lands U1 to U9 and reports the runs. The owner does the trial in U10.
- **Open blockers:** None for the start. U10 waits until the owner has put macOS 15 on the 2015 MacBook Pro (R12).

---

## Product Contract

### Summary

GitHub compiles and tests the Qt app for Windows, for Macs with an Apple chip and for Macs with an Intel chip on every change to it. Each run starts the packaged app once and offers the packages for download. The owner then tries them on a Windows PC and a MacBook.

### Problem Frame

The Qt app has code of its own for Windows and macOS: storage for its keys, media controls, display modes, a tray and menus. Scripts for a DMG, a Windows ZIP and an installer exist too, with a release workflow that calls them. None of it has met either system. CI compiles the app on Linux only. The release workflow has never run, and its jobs for Windows and macOS would not run the Qt tests.

Two parts are known to work there. The client core is built and tested on both systems, and the media libraries (FFmpeg and libmpv) are built and checked on both.

Everything between those parts and a running app is unknown, and it drifts further with each change. The books feature, for one, changed the packaging scripts of both systems without a build.

### Key Decisions

- **Builds, tests and trial packages, without a public release** (session-settled: user-directed — chosen over a first public release and over a compile-only check: a release needs signing and accounts first, and a compile-only check leaves nobody able to run the app). Governs R1, R2, R5.
- **Intel Macs get a package beside Apple-chip Macs** (session-settled: user-directed — chosen over an Apple-chip package proven in CI alone and over Windows only: both Macs that the owner has are Intel ones). Governs R1, R5, R14.
- **The Mac trial runs on a 2015 MacBook Pro that is patched to macOS 15** (session-settled: user-approved — chosen over the 2013 Mac Pro: its processor lacks AVX2, which puts it in a harder group for OpenCore Legacy Patcher). Governs R12.
- **The app stays on Qt 6.12 on every system.** Qt 6.9 still reaches macOS 12, where both of the owner's Macs stop without a patch. The whole app is written for 6.12, and macOS 12 no longer gets security updates.
- **macOS 15 is the minimum for the Mac packages** (session-settled: user-approved — chosen over the macOS 13 that the app claims today: Qt 6.12 needs 14.4, and the Mac libraries come from GitHub's macOS 15 machines). Governs R8.
- **Gamepads work in the packages** (session-settled: user-approved — chosen over today's build steps, which leave the gamepad library out on both systems). Governs R7, R10.

### Requirements

**Builds and tests**

- R1. Every change to the Qt app, the client core or the media libraries is compiled for three targets: Windows on 64-bit Intel and AMD, macOS on Apple chips, and macOS on Intel chips.
- R2. The app's test suite runs on all three targets. A test may leave a target out only when something that it tests or needs does not exist there, and the build file names that reason.
- R3. A defect that keeps the app from compiling, passing its tests or starting on a target is fixed at its cause as part of this work.
- R4. Each target reports its own result, and a failure on one does not stop or hide the others.

**Packages**

- R5. A run on `master` offers the packages of every target that passed: an installer and a ZIP for Windows, and one DMG for each kind of Mac.
- R6. A package is offered only after the packaged app has started on the machine that built it and reached its first screen.
- R7. A package holds everything the app needs, the media libraries, the view for books and the gamepad library included. The person who tries it installs nothing else.
- R8. The Mac packages declare macOS 15 as their minimum. The Windows packages are for Windows 10 and 11.

**What works there**

- R9. On Windows and macOS the app does what it does on Linux. The exceptions are the parts that belong to the TV box (HDMI-CEC, the kiosk session and keys in a TPM) and films in HDR, which need a Linux desktop with LayerShellQt.
- R10. A gamepad moves through the TV mode on all three targets.

**Trial by the owner**

- R11. The developer guide says where to download a package and how to get past the warning that each system shows for an unsigned app.
- R12. The owner tries the packages on a Windows PC and on the patched 2015 MacBook Pro. The trial covers the steps of F2.
- R13. What the trial finds is fixed, or stands in `ROADMAP.md` as an open item that names the system. The roadmap's entry about untried macOS and Windows packages shrinks to what is still open.

**End of Intel Macs**

- R14. The Intel target can be taken out without a change to the other two, because GitHub retires its Intel machine with macOS 15 on 29 November 2027.

**GitHub's storage**

- R15. All workflows together stay within GitHub's 10 GB of cache, and no run pushes out the caches that another job needs.

### Key Flows

- F1. A change lands
  - **Trigger:** A commit on `master` touches the Qt app, the client core or the media libraries.
  - **Steps:** Each target compiles the app and runs its tests. It makes its packages and starts the packaged app. A target that got through all of it offers its packages on the run's page.
  - **Outcome:** The run shows one result for each target, and whoever landed the change sees which system it broke.
  - **Covered by:** R1, R2, R4, R5, R6
- F2. The owner tries a package
  - **Trigger:** A run offers packages that the owner wants to try.
  - **Steps:** Download and install the package, and allow the app once in spite of the warning. Connect to the server and sign in. Play a song and use the media keys. Play a film, in full screen too. Open a book. Use the tray or the menu bar. Switch to the TV mode and steer it with a gamepad. Quit, start again and still be signed in.
  - **Outcome:** Each step has worked, or what failed is recorded per system.
  - **Covered by:** R7, R9, R10, R11, R12, R13

### Acceptance Examples

- AE1. One target fails
  - **Covers R4, R5.**
  - **Given:** A change that does not compile on Windows.
  - **When:** The run ends.
  - **Then:** Windows counts as failed and offers nothing. Both Macs show their own results and offer their DMGs.
- AE2. A library is missing from the package
  - **Covers R6, R7.**
  - **Given:** All tests passed in the build folder, and the DMG lacks one media library.
  - **When:** The packaged app is started.
  - **Then:** It fails to reach its first screen, the target counts as failed and the DMG is not offered.
- AE3. A Mac that is too old
  - **Covers R8.**
  - **Given:** A Mac with macOS 14.
  - **When:** Someone opens the app.
  - **Then:** macOS says that the app needs a later version, instead of the app crashing on a missing function.
- AE4. A test for something that one system lacks
  - **Covers R2.**
  - **Given:** The test of the media controls over D-Bus, which the app uses on Linux only.
  - **When:** The suite runs on Windows.
  - **Then:** This test is left out there with that reason, and every other test runs.
- AE5. GitHub retires the Intel machine
  - **Covers R14.**
  - **Given:** The Intel target has been taken out.
  - **When:** The next change lands.
  - **Then:** Windows and the Apple-chip Mac build, test and offer their packages as before.

### Success Criteria

- One run on `master` passes on all three targets and offers all of their packages.
- The owner has gone through F2 on the Windows PC and on the MacBook Pro.

### Scope Boundaries

**Deferred for later**

- Signing for Windows, and signing and notarization for macOS.
- The first public release, its version tag and downloads on baander.app.
- Automatic updates of an installed app.
- Windows on ARM, and a single DMG for both kinds of Mac.
- HDR for films on Windows and macOS.

**Not part of this work**

- Builds on Forgejo, which has no Windows or Mac machine.
- The planned Apple TV app, which is a Swift app on the client core.
- Support for macOS 14 and earlier, and for Qt versions before 6.12.

### Dependencies / Assumptions

- The owner installs macOS 15 on the 2015 MacBook Pro with OpenCore Legacy Patcher. Neither Apple nor Qt supports such a Mac, so a fault that shows only there may come from the patch.
- GitHub retires all machines with macOS 15 on 29 November 2027 and interrupts them for hours at a time from 1 November. The Apple-chip target then moves to a newer machine. GitHub also has an Intel machine with macOS 26, whose end is not announced and whose jobs are reported to hang.
- Homebrew makes no ready-made packages for Intel Macs any more and stops running on them in or after September 2027. MacPorts still makes them.
- Downloads of a run do not count towards the 10 GB of cache. On 2 January 2027 the repository held about 97 GB of them.
- macOS probably asks for the login password after each new package before the app can read its saved key, because an unsigned app counts as a new one with each build. No way around it without an Apple account was found. Nobody has tried this with Bånder.
- A download from a GitHub run needs a GitHub account, and GitHub deletes it after some time.

### Outstanding Questions

**Deferred to Implementation**

- Which tests fail on Windows or macOS today? The first run of U6 shows it.
- How long does a run take on each machine, without and with its caches? The Linux job takes about 35 minutes without a compiler cache.
- Does OpenGL work on GitHub's Intel Mac? The first run of U6 shows it.

### Sources / Research

- `ui/qt/README.md`, sections "FFmpeg and libmpv" and "Desktop packaging and release": how the media libraries and the packages are built.
- `.github/workflows/qt-release.yaml`: the release workflow with its macOS and Windows jobs. Neither job installs SDL3 for gamepads, or `libass`, which the media libraries need. Without cached media libraries both jobs would probably fail.
- `.github/workflows/qt-media-cross.yaml`: builds the media libraries for Apple-chip Macs and Windows. It passed on both on 31 December 2026 (run 53034369554).
- `.github/workflows/client-core.yml`: builds and tests the client core on macOS and Windows.
- `ui/qt/packaging/build-macos.sh`, `ui/qt/packaging/build-windows.ps1` and `docker/ffmpeg/build-qt-media-native.py`, which already takes an Intel Mac as its target.
- `ui/qt/tests/CMakeLists.txt`: the tests, and which of them are limited to Linux today.
- `ROADMAP.md`, "Native Qt client": the open items for both systems.
- [Qt 6.12 for macOS](https://doc.qt.io/Qt-6.12/macos.html): macOS 14.4 or later, on Intel and Apple chips.
- [Platforms of Qt 6.9](https://doc.qt.io/qt-6.9/supported-platforms.html): macOS 12 or later.
- [GitHub's plan for its macOS 15 machines](https://github.com/actions/runner-images/issues/15456): the end on 29 November 2027, and the interruptions before it.
- [Limits of GitHub's cache](https://docs.github.com/en/actions/reference/workflows-and-actions/dependency-caching): 10 GB for a repository, and seven days without use.
- GitHub's cache on 2 January 2027: 8.75 GB, of which three copies of the CI image layers took 4.4 GB and the registry cache 3.6 GB. The Linux Qt job of run 53293559248 failed because its media libraries had been pushed out.
- [MacPorts](https://ports.macports.org/): ready-made Intel builds for macOS 15.
- [Source of `macdeployqt`](https://github.com/qt/qtbase/tree/v6.12.1/src/tools/macdeployqt) and [MSYS2's change to `windeployqt`](https://github.com/msys2/MINGW-packages/blob/master/mingw-w64-qt6-base/011-qt6-windeployqt-fixes.patch): which libraries they copy.
- [Qt's offscreen platform](https://github.com/qt/qtbase/blob/v6.12.1/src/plugins/platforms/offscreen/CMakeLists.txt): OpenGL with X11 only.
- [Apple on apps from unknown developers](https://support.apple.com/en-us/102445) and [Microsoft on SmartScreen](https://learn.microsoft.com/en-us/windows/apps/package-and-deploy/smartscreen-reputation): the warnings for an unsigned app.
- [Homebrew 5.0.0](https://brew.sh/2025/11/12/homebrew-5.0.0): the end of Intel support.
- [macOS Monterey](https://en.wikipedia.org/wiki/MacOS_Monterey): the last macOS for the 2015 MacBook Pro and the 2013 Mac Pro.
- [OpenCore Legacy Patcher](https://github.com/dortania/Opencore-Legacy-Patcher), and a [user thread on macOS 15 on unsupported Macs](https://forums.macrumors.com/threads/2428654) for the two groups of Macs.

---

## Planning Contract

**Product Contract preservation:** changed: R15 is new, because the owner asked on 2 January 2027 to plan with GitHub's 10 GB cache limit. The dates and the source of the Intel libraries under Dependencies / Assumptions are now exact. The questions that planning has answered are gone from Outstanding Questions. Nothing else changed.

### Key Technical Decisions

- KTD1. **One workflow builds trial and release packages.** `qt-release.yaml` becomes `qt-packages.yaml`. Its macOS and Windows jobs become one matrix of three targets that runs on changes as well as on version tags. The Linux RPM and the publishing job still run for a version tag only. A release then packages the app with the steps that every change has already tested. The matrix also builds the media libraries, so `qt-media-cross.yaml` goes as soon as the new workflow runs on changes (U9). A reusable workflow was the alternative; it would be the first one here, and `PublicationWorkflowTest` reads steps from each job.
- KTD2. **GitHub's cache keeps one copy of what saves real time** (session-settled: user-directed — chosen over keeping the 3.6 GB registry cache as well: it saves one job about 5 minutes and passes 10 GB while it is renewed). The table under "Cache budget" lists what stays. A small workflow of its own deletes the older entries on `master` after the workflows that save caches have ended, cancelled runs included. It alone may delete caches, and it runs no code of the repository or of others: GitHub gives this permission to a whole job, never to one step.
- KTD3. **Intel Macs take their third-party libraries from MacPorts.** Homebrew has no ready-made Intel build of 35 of the packages that the media libraries and SDL3 need. MacPorts still builds for Intel with macOS 15. Apple-chip Macs stay with Homebrew.
- KTD4. **The app checks its own start.** `baander --check-start FILE` opens the desktop window with a data folder of its own, waits for the first drawn frame, creates libmpv, loads the view for books and asks for the gamepad support. It writes one line for each part to `FILE` and ends with 0 or 1. An outside check would only see that a process is alive, and the view for books loads with the first book.
- KTD5. **The start check runs where the build tools cannot help.** CI unpacks the finished package into an empty folder. On Windows the search path holds only Windows' own folders. On both systems the packaging script first lists every library in the package and fails on a reference to a file that neither the package nor the system has. The static list finds what the build machine would supply by accident; the start finds what loads at run time. A machine without OpenGL needs a stand-in for drawing: on Windows, Mesa lies beside the copy under test, and on a Mac the check draws with `QT_QUICK_BACKEND=software`. Films are then unproven on that Mac until the owner's trial.
- KTD6. **Private files on Windows carry an access list for one user.** `writePrivateFile` sets the current user as owner and as the only one with access. `readPrivateFile` refuses a link, another owner or access for anyone else. This is the rule of mode 0600 in Windows' terms and needs no new file format.
- KTD7. **macOS 15.0 is set in one place for everything that is compiled.** The workflow sets the deployment target for the media libraries and the app, and `Info.plist` takes its minimum from CMake. Without it, the compiler probably takes the version of its SDK, 15.5, and the app would refuse macOS 15.0.
- KTD8. **A trial package is called `0.1.0-trial.<run number>.g<commit>`.** The name is in the file name and in `baander --version`, so a finding names its build. Both packaging scripts already accept it.
- KTD9. **Tests that draw with OpenGL use the real window system.** Qt's offscreen platform has no OpenGL on Windows and macOS, and there `tst_mpv_video_surface` would skip itself and count as passed. On Windows, Mesa's software renderer lies beside the test programs and never in a package. It is unpacked into a folder outside of `/ucrt64`, because the media build and `windeployqt` would copy it from there as one of the toolchain's libraries.
- KTD10. **The workflow starts by hand until it passes.** Apart from version tags, it lands with `workflow_dispatch` alone, so that runs on a short-lived branch can find the first compile errors. The triggers for changes come with U9, when all three targets pass. `master` stays green meanwhile.
- KTD11. **A version tag brings the signing secrets and no caches.** The secrets belong to a GitHub environment that only runs for a `v*` tag may use, as `android-release` does, so other runs never have them on the machine. A tag builds the three targets without the compiler cache and the cached media libraries, because earlier runs wrote those.

### High-Level Technical Design

```mermaid
flowchart TB
  A[Change on master, pull request or version tag] --> B{Each target on its own}
  B --> W[Windows x64]
  B --> M[macOS, Apple chip]
  B --> I[macOS, Intel]
  W --> C[Media libraries: from the cache, or built]
  M --> C
  I --> C
  C --> D[Compile app and tests]
  D --> E[Run the tests]
  E --> F[Package]
  F --> G[List the libraries of the package]
  G --> H[Start check in an empty folder]
  H --> J{What started the run?}
  J -->|pull request| K[Result only]
  J -->|master, or by hand| L[Trial package, 7 days]
  J -->|version tag| N[Release with the Linux RPMs]
```

| Target | Machine | Compiler and Qt | Third-party libraries | Packages |
|---|---|---|---|---|
| Windows x64 | `windows-latest` | GCC and Qt from MSYS2 UCRT64 | MSYS2 | installer, ZIP |
| macOS, Apple chip | `macos-15` | Apple Clang, Qt's own build | Homebrew | DMG `arm64` |
| macOS, Intel | `macos-15-intel` | Apple Clang, Qt's own build | MacPorts | DMG `x86_64` |

**Cache budget** (R15). Sizes marked "est." are not measured.

| Cache | Copies | Size |
|---|---|---|
| CI image layers | 1 | 1.48 GB |
| Yarn | 1 | 0.34 GB |
| Gradle, emulator and checks | 1 each | 0.24 GB and 0.24 GB (est.) |
| Linux Qt: media libraries and compiler cache | 1 each | 0.06 GB and 0.13 GB |
| Windows and macOS: media libraries | 1 each | 0.03, 0.02 and 0.03 GB (est.) |
| Windows and macOS: compiler cache | 1 each | 0.4 GB together (est.) |
| **Total** | | **about 3 GB** |

A new copy lies beside the old one until the next clean-up. One run of everything adds about 2.4 GB: the CI image layers, Yarn and the four compiler caches. The peak is then about 5.4 GB. The small caches of the audio core and the coverage baselines stay and are not in the table; the sizes of the audio core's caches are not measured.

### Assumptions

- Apple Clang 17 compiles the app's C++26. The client core compiles there as C++23. No report about Qt 6.12 speaks for or against it, so the first run shows it.
- OpenGL works in the window session of GitHub's Mac machines through Apple's software renderer. For Apple chips there are reports; for Intel the evidence is weak.
- MacPorts serves ready-made Intel builds of all libraries in KTD3. Those of libass, shaderc and OpenSSL answered on 2 January 2027; the one of SDL3 was not checked.

### Sequencing

U1, U2, U3 and U7 do not depend on each other and can be built at the same time. U4 gives the first runs on all targets. U5, U6 and U8 then repeat: run, read the failures, fix them at their cause. U9 turns the workflow on for every change. U10 waits for the owner.

Before U1 and U4 land, the sessions that list `.github/workflows/` in their entries get a message, because those files are a shared hot spot.

---

## Implementation Units

| Unit | Title | Main files | Depends on |
|---|---|---|---|
| U1 | The cache budget on GitHub | `.github/workflows/ci.yaml`, `.github/workflows/prune-caches.yaml` | none |
| U2 | Private files on Windows | `ui/qt/src/core/secure_file*.cpp` | none |
| U3 | Media libraries for three targets | `docker/ffmpeg/build-qt-media-native.py` | none |
| U4 | One workflow for three targets | `.github/workflows/qt-packages.yaml` | U1, U3 |
| U5 | The app and its tests compile everywhere | `ui/qt/CMakeLists.txt`, `ui/qt/tests/` | U2, U4 |
| U6 | The test suite passes everywhere | `ui/qt/tests/` | U5 |
| U7 | The start check | `ui/qt/src/app/start_check.cpp` | none |
| U8 | Packages that are complete | `ui/qt/packaging/` | U5, U7 |
| U9 | Every change, and packages to download | `.github/workflows/qt-packages.yaml`, guides | U6, U8 |
| U10 | The owner's trial | `ROADMAP.md` | U9 |

### U1. The cache budget on GitHub

- **Goal:** GitHub's cache holds one copy of what the budget lists, so the small caches of the Qt jobs stay.
- **Requirements:** R15, KTD2
- **Dependencies:** none
- **Files:** `.github/workflows/ci.yaml`, `.github/workflows/prune-caches.yaml` (new), `packages/baander-dev-registry/src/ContainerQualification.php`, `docs-book/part-2-developer-guide/contributing/continuous-integration.md`, `ROADMAP.md`; tests `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`, `packages/baander-dev-registry/tests/RegistryContainerWorkflowTest.php`
- **Approach:**
  1. Take the restore, replace and save steps of the registry cache out of `registry-backup-quality`, and with them the two settings in `ContainerQualification` that only they use.
  2. Add a workflow that starts when one of the workflows that save caches has ended. It lists the entries of `master` and keeps the newest one of each name in the budget.
  3. Name the caches in full there, so that `qt-media-` never matches `qt-media-ffmpeg-`. The workflow checks out nothing, and its one job alone asks for `actions: write`.
  4. Renew the cache table and the eviction paragraph in the CI guide.
- **Patterns to follow:** the save steps and their conditions in `ci.yaml`; the request with `curl` in "Wait for a media prefix that is being built on GitHub", for asking GitHub about caches and runs.
- **Test scenarios:**
  - With three entries of the CI image cache on `master`, the newest one stays and two go.
  - Entries of pull requests and entries whose name is not in the budget stay.
  - After a cancelled run the clean-up starts too.
  - No other job in any workflow asks for `actions: write`.
  - On Forgejo the job is skipped.
  - `registry-backup-quality` has no cache step, and its check still builds all four images.
- **Verification:** After a few pushes to `master`, GitHub lists one entry for each name once the clean-up has run, and about 3 GB in all. The registry job's time without any cache is recorded in the commit message of the next landing, because the 5 minutes were measured with an older cache in place.

### U2. Private files on Windows

- **Goal:** Files with sign-in secrets can be written and read on Windows, and nobody else on the computer can read them.
- **Requirements:** R3, R9, KTD6
- **Dependencies:** none
- **Files:** `ui/qt/src/core/secure_file.cpp`, `ui/qt/src/core/secure_file_win.cpp` (new), `ui/qt/src/core/secure_file.h`, `ui/qt/src/core/box_config.cpp`, `ui/qt/src/core/CMakeLists.txt`; tests `ui/qt/tests/core/tst_secure_file.cpp` (new), `ui/qt/tests/core/tst_box_config.cpp`
- **Approach:** The POSIX code stays as it is for Linux and macOS. Windows gets a file of its own behind the same two functions, and replaces the target in one step. `box_config.cpp` uses POSIX calls too, but its file holds no secret: on Windows it needs only the replacement in one step.
- **Execution note:** Write the test for the two functions first. They have none of their own today; `tst_member_store` and `tst_key_storage` cover them from outside.
- **Patterns to follow:** `wincred_key_storage.cpp` for Windows calls and their error texts; `display_mode_controller_win.cpp` for a source file per system.
- **Test scenarios:**
  - A written file is read back with the same bytes, an empty one included.
  - Writing without permission to replace refuses an existing file and leaves its content.
  - Replacing leaves either the old or the new content, and no temporary file.
  - A link in the place of the file is refused.
  - A file that another user or group may read is refused, on POSIX by mode 0644 and on Windows by an added access entry.
  - On Windows, a user from the group of administrators writes a file that they own themselves and can read again.
- **Verification:** The new test passes on Linux now and on all three targets with U6.

### U3. Media libraries for three targets

- **Goal:** The media libraries build for Intel Macs, and both Mac builds run on macOS 15.0.
- **Requirements:** R1, R7, R8, KTD3, KTD7
- **Dependencies:** none
- **Files:** `docker/ffmpeg/build-qt-media-native.py`, `docker/ffmpeg/qt-media-check.py`, `ui/qt/README.md`
- **Approach:**
  1. Let the build script find the libraries under MacPorts' folder as well as under Homebrew's, and copy them into the prefix in the same way.
  2. Pass the deployment target to all parts: the audio core, libplacebo, FFmpeg and libmpv.
  3. Let the check script read the minimum system of every library and fail above 15.0.
  4. Record where the third-party libraries came from in `provenance.txt`.
- **Execution note:** This is build configuration. Prove it with a run on the Intel and the Apple-chip machine rather than with unit tests.
- **Patterns to follow:** `host_env` and `bundle_macos_dependencies` in the build script; `check_macos_linkage` in the check script.
- **Test scenarios:**
  - On the Intel machine the prefix builds, and the check passes with `x86_64` in the provenance.
  - On the Apple-chip machine the prefix still builds from Homebrew.
  - The check fails for a library whose minimum is 15.5.
  - No library in the prefix refers to `/opt/local`, `/opt/homebrew` or `/usr/local`.
- **Verification:** `qt-media-check.py` passes on all three machines, and `tst_mpv_link` and `tst_qt_media_link` pass against the prefix.

### U4. One workflow for three targets

- **Goal:** One workflow compiles, tests and packages the app on the three targets, started by hand or by a version tag at first.
- **Requirements:** R1, R4, R14, R15, KTD1, KTD2, KTD10, KTD11
- **Dependencies:** U1, U3
- **Files:** `.github/workflows/qt-packages.yaml` (from `qt-release.yaml`), `.github/workflows/prune-caches.yaml`, `ui/qt/packaging/tests/check-packaging.sh`, `ui/qt/README.md`; tests `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`, `packages/baander-dev-ci/tests/Architecture/PythonBoundaryTest.php`
- **Approach:**
  1. Turn the two jobs into a matrix in which each target is one entry and a failure does not stop the others. Everything that only Intel needs hangs on its entry.
  2. Install `libass` and SDL3 on every target. Today's release jobs install neither.
  3. Turn off the caches of the Qt and MSYS2 actions. Restore and save the media libraries and a compiler cache for each target, save both before the tests, and add their names to the clean-up of U1. No name may begin with the name of another cache: the Linux job takes the newest entry that begins with `qt-compiler-cache-`. The key of the Windows media libraries also covers the installed versions of the MSYS2 packages whose libraries the build copies, or old copies would win over those that Qt was built with.
  4. Build everything, not only the app, and run the tests before packaging.
  5. Keep the signing steps for version tags, in the environment of KTD11. A run without a tag gets the version of KTD8. When signing becomes part of the work, it moves into a job of its own, as the Android release has it.
  6. Let the first runs print which OpenGL renderer each machine has, so that the answer is known before U6 and U8.
- **Patterns to follow:** `qt-client-quality` in `ci.yaml` for the compiler cache; `audio-core.yml` for the Intel machine; the rules in `docs/solutions/developer-experience/one-workflow-tree-for-forgejo-and-github.md`.
- **Test scenarios:**
  - Covers AE5. Without the Intel entry, the other two entries and the publishing job stay valid.
  - Covers AE1. The matrix does not stop the other targets when one fails.
  - On Forgejo every job of the workflow is skipped and resolves to `docker-cli`.
  - A run on `master`, on a branch or for a pull request resolves to no environment, and reaches neither the signing step nor the publishing job.
  - A run for a version tag restores no cache for the three targets.
  - The publishing job waits for all three targets and the RPM.
  - No step names a secret outside of the signing step.
- **Verification:** A run started by hand reaches the compile step on all three machines with the media libraries in place.

### U5. The app and its tests compile everywhere

- **Goal:** The app, the view for books and every test program compile and link on the three targets.
- **Requirements:** R1, R3, R8, R10, KTD7
- **Dependencies:** U2, U4
- **Files:** `ui/qt/CMakeLists.txt`, `ui/qt/src/app/CMakeLists.txt`, `ui/qt/src/app/Info.plist.in`, `ui/qt/src/books/CMakeLists.txt`, `ui/qt/tests/CMakeLists.txt`, `ui/qt/tests/private_file.h` (new); tests under `ui/qt/tests/core/`, `ui/qt/tests/desktop/`, `ui/qt/tests/app/`, `ui/qt/tests/playback/`, `ui/qt/tests/downloads/`, `ui/qt/tests/preview/`, and whatever else the compilers refuse
- **Approach:**
  1. Put the view for books beside the app on Windows. Today the app lands in `bin` and the view in `src/app`, so neither the app nor the packaging script finds it.
  2. Take the minimum macOS in `Info.plist` from the deployment target.
  3. Give the tests one helper that says whether a file is private, for POSIX modes and Windows access lists. Twelve test files ask for the mode themselves today or include POSIX headers.
  4. Make SDL3 required in the workflow's builds, so that a missing library stops the build instead of turning gamepads off.
  5. Fix what the compilers then report. Code that Apple Clang 17 does not know yet is written in another way for all systems.
- **Execution note:** Work in runs started by hand on a short-lived branch. Build with the option to keep going, so that one run shows as many errors as possible.
- **Test scenarios:**
  - A Windows build has `baander.exe` and `baander-book-view.dll` in one folder.
  - The bundle's `Info.plist` names 15.0 when the deployment target is 15.0.
  - Configuring without SDL3 fails when the workflow's option is set, and only reports it otherwise.
- **Verification:** The build step passes on all three targets, and `qt-client-quality` still passes on Linux.

### U6. The test suite passes everywhere

- **Goal:** The Qt tests pass on the three targets, and a test that is left out says why.
- **Requirements:** R2, R3, R10, KTD9
- **Dependencies:** U5
- **Files:** `ui/qt/tests/CMakeLists.txt`, `ui/qt/tests/platform/tst_single_instance.cpp`, `ui/qt/tests/books/tst_book_view_loader.cpp`, the tests and sources that fail, `.github/workflows/qt-packages.yaml`
- **Approach:**
  1. Run `tst_book_view_loader` on all systems. Run `tst_single_instance` there too, apart from the two cases that start the real program: those need a runtime folder that only Linux takes from the environment. The other cases hand over between instances inside the test and run everywhere.
  2. Run the OpenGL tests with the real window system and, on Windows, with Mesa (KTD9). Let the run fail when one of them skips itself for want of OpenGL.
  3. Keep the tests that need D-Bus on Linux, with the reason beside the condition.
  4. Fix a failure at its cause. A difference in text width is fixed with the app's own fonts, one in sound values with exact arithmetic, and a slow machine by waiting for the state instead of for a time.
- **Patterns to follow:** `docs/solutions/best-practices/codec-output-that-must-be-identical-everywhere-needs-exact-arithmetic-and-ordered-sums.md` for sound values.
- **Test scenarios:**
  - Covers AE4. On Windows, `tst_mpris_controls` is not registered, its reason is in the build file, and the rest of the suite runs.
  - On Windows and macOS a second instance hands over to the first one, and a crashed one does not block the next start.
  - `tst_mpv_video_surface` draws frames on Windows and on Apple chips. On Intel it does so too, or it is left out with the finding of the first run as its reason.
  - `tst_key_storage` makes the round trip through the real Keychain and the real Credential Manager.
  - `tst_sdl3_gamepad` runs and does not skip.
- **Verification:** The test step passes on all three targets in two runs in a row, without a raised time limit that only hides a slow wait.

### U7. The start check

- **Goal:** The app can prove that it starts with all of its parts.
- **Requirements:** R6, R7, R10, KTD4
- **Dependencies:** none
- **Files:** `ui/qt/src/app/start_check.cpp` and `ui/qt/src/app/start_check.h` (new), `ui/qt/src/app/main.cpp`, `ui/qt/src/app/CMakeLists.txt`, `ui/qt/README.md`; tests `ui/qt/tests/app/tst_start_check.cpp` (new), `ui/qt/tests/CMakeLists.txt`
- **Approach:** The option runs the same start as always, with a temporary data folder and with keys in files, so that it touches neither the user's settings nor their key store. It does not hand over to an app that is already running. After 60 seconds it gives up and names the part that is missing.
- **Patterns to follow:** `handleInformationalOption` in `main.cpp` for an option; `bookViewModule()` in `book_view_loader.cpp` for loading the view.
- **Test scenarios:**
  - On a complete build the check ends with 0, and the report names the window, libmpv, the view for books and the gamepads.
  - Without the library of the view for books it ends with 1, and the report names that part.
  - The settings and the member files of the user are unchanged afterwards.
  - It runs while another instance of the app is open.
- **Verification:** The test passes on Linux, where `qt-client-quality` runs it with every change.

### U8. Packages that are complete

- **Goal:** The DMGs, the ZIP and the installer hold everything the app needs, and a package that lacks something is not offered.
- **Requirements:** R6, R7, R8, KTD5, KTD8
- **Dependencies:** U5, U7
- **Files:** `ui/qt/packaging/build-macos.sh`, `ui/qt/packaging/build-windows.ps1`, `ui/qt/packaging/windows/installer.iss.in`, `ui/qt/packaging/tests/check-packaging.sh`, `.github/workflows/qt-packages.yaml`
- **Approach:**
  1. Windows: collect the libraries of every program, library and plugin in the package, also those that the media libraries and SDL3 bring, until nothing but Windows' own is missing.
  2. macOS: check every program and library in the bundle the same way, and its minimum system with it. Today the script checks the main program alone. Keep one copy of each media library in the bundle: `macdeployqt` already collects them, and by the sources of both tools the script then adds a second set.
  3. Add SDL3's licence, and those of the libraries that MacPorts and MSYS2 supply, to the licences in the package.
  4. Start the packages as KTD5 says: the app from the DMG, the one from the ZIP, and the one that the installer put in place. The stand-ins for OpenGL belong to the copy under test, never to the package.
  5. Use the Inno Setup that the Windows machine already has.
- **Execution note:** Prefer the start of the real package over tests of the scripts' text.
- **Test scenarios:**
  - Covers AE2. With one media library taken out of a finished package, the script names the library and fails, and nothing is uploaded.
  - Covers AE3. Every program and library in a DMG names 15.0 or less as its minimum.
  - The installer runs without questions for one user, and the installed app passes the start check.
  - The view for books is in all packages and loads.
  - No Mesa library is in a package, and each DMG holds each media library once.
  - `codesign --verify --deep --strict` passes on the app in the DMG.
- **Verification:** A run started by hand offers four packages, and each has passed the start check.

### U9. Every change, and packages to download

- **Goal:** Each change is checked on all three targets, and anyone who reads the guide can download and open a trial package.
- **Requirements:** R1, R4, R5, R11, R15, F1, KTD8, KTD10
- **Dependencies:** U6, U8
- **Files:** `.github/workflows/qt-packages.yaml`, `.github/workflows/qt-media-cross.yaml` (removed), `.github/workflows/ffmpeg.yaml` (a comment names the old file), `docs-book/part-2-developer-guide/development/native-client.md`, `docs-book/part-2-developer-guide/contributing/continuous-integration.md`, `ui/qt/README.md`, `CONCEPTS.md`, `ROADMAP.md`; tests `tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php`, `packages/baander-dev-ci/tests/Architecture/PythonBoundaryTest.php`
- **Approach:**
  1. Add the triggers for pushes to `master` and for pull requests, with the paths that `qt-client-quality` claims and `docker/ffmpeg/**`. Pushes in quick succession share the run of the newest one. Remove `qt-media-cross.yaml` in the same commit, so that the media libraries are checked without a gap.
  2. Upload each package on its own for 7 days, from `master` and from runs started by hand.
  3. Describe the download and the first start: "Open Anyway" under Privacy & Security on macOS, "More info" and "Run anyway" on Windows, and the password question of the Keychain after each new package. Say that a GitHub account is needed.
  4. Add "Trial package" to `CONCEPTS.md`: an unsigned package that a run on `master` offers for a few days, and no release.
  5. Narrow the roadmap's entries, and add the retirement of GitHub's macOS 15 machines on 29 November 2027, which `audio-core.yml` uses too.
- **Test scenarios:**
  - Covers AE1. With a compile error for Windows alone, both DMGs are offered and the run names Windows as failed.
  - A pull request builds and tests and uploads no package.
  - A change to the backend alone, under the repository's `src/`, does not start the workflow. One under `ui/qt/src/` or `packages/baander-client-core/` does.
  - The list of workflows that run on pull requests in `PublicationWorkflowTest` names the new file and no longer the old one.
- **Verification:** A push to `master` passes on all three targets and offers an installer, a ZIP and two DMGs. GitHub's cache list stays within R15 afterwards.

### U10. The owner's trial

- **Goal:** The app has been used on a real Windows PC and a real Mac, and what failed is fixed or written down.
- **Requirements:** R9, R10, R12, R13, F2
- **Dependencies:** U9, and macOS 15 on the 2015 MacBook Pro
- **Files:** `ROADMAP.md`, this plan, and the sources of what the trial finds
- **Approach:** The owner goes through F2 on each computer. A fault on the Mac is compared with the run on GitHub's Intel machine first, because it may come from the patched system. The commit that closes the trial removes this plan and the roadmap's entry, or narrows the entry to what stays open.
- **Test scenarios:** Test expectation: none -- the trial is done by a person. A defect that it finds gets a test with its fix.
- **Verification:** Each step of F2 has a result for both computers.

---

## Verification Contract

| Check | Command or place | Units |
|---|---|---|
| Workflow rules | `php scripts/test.php run unit tests/Unit/Shared/Infrastructure/Ci/PublicationWorkflowTest.php` | U1, U4, U9 |
| Python boundary and registry tooling | `composer test:tooling` | U1, U4, U9 |
| PHP gates | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'` and `composer check:imports` | U1, U4, U9 |
| Qt tests on Linux | `ctest --test-dir ui/qt/build --output-on-failure` | U2, U5, U6, U7 |
| Packaging check | `bash ui/qt/packaging/tests/check-packaging.sh` | U4, U8 |
| Qt tests, packages and start check on Windows and macOS | runs of `qt-packages.yaml` on GitHub | U3 to U9 |
| Cache budget | GitHub's list of caches, before and after | U1, U4, U9 |

Windows and macOS can be checked on GitHub only. A commit message names the run that it relies on, and says so when no run has seen the change yet.

---

## Definition of Done

- R1 to R15 hold. R12 and R13 may stay open on a roadmap entry of their own while the trial waits for the owner.
- One run on `master` has passed on all three targets and has offered an installer, a ZIP and two DMGs.
- GitHub's cache holds one copy of each entry in the budget, and `qt-client-quality` finds its media libraries.
- `qt-client-quality` passes on Linux, and nothing was taken from the app to make another system pass.
- `ce-code-review` has run on the finished feature, and its justified findings are in.
- Tests that are left out on a system name their reason in the build file.
- Trial code, debug steps and switched-off checks from the first runs are gone from the diff, and so is the short-lived branch.
