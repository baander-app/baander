---
title: Trimmed Java Runtime for Blu-ray Menus - Plan
type: build
date: 2026-12-02
topic: trimmed-bdj-java-runtime
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# Trimmed Java Runtime for Blu-ray Menus - Plan

## Goal Capsule

- **Objective:** The worker image takes about 190 MB less disk, and every Blu-ray menu that works today still works.
- **Means:** The worker ships a Java 21 runtime that Baander links itself from seven modules, in place of Debian's JRE and the desktop packages it pulls in (KTD1, KTD2).
- **Product authority:** The Product Contract below. Its Key Decisions record what the user chose on 2026-12-02. Planning Contract KTDs decide mechanism within those constraints.
- **Execution profile:** One delivery, built with `ce-work` as local commits and landed under the checkpoint rule in `AGENTS.md`. U2 is one commit, because the runtime's compiled-in Java home and the image that provides it must change together.
- **Stop conditions:**
  - Stop and ask if the BD-J fixture needs a class removed from a kept module, a Debian Java package, or a change to libbluray to pass.
  - Stop and ask if the first BD-J overlay is more than 200 ms slower than on Debian's runtime (R7), because the fix trades size for start-up time.
  - Stop and ask if the worker stage's layers cannot stay under 65 MiB with whole modules (R4).
- **Open blockers:** None.

---

## Product Contract

### Summary

The worker image stops installing Debian's Java runtime. A build stage links a Java 21 runtime that holds only the modules libbluray's BD-J support needs, and the worker copies it to a Baander-owned path together with libbluray's two Java archives. The build fails when that runtime lacks something libbluray needs, and a BD-J session that ends without showing anything leaves its error output in the worker log.

### Problem Frame

The worker stage adds one layer of 257 MB for BD-J menus. Measured on the worker image built from `a987fe915`, that layer installs 47 packages:

| Part | Size | Used by BD-J |
|---|---|---|
| `openjdk-21-jre-headless` | 195 MiB on disk | Partly |
| of which 69 modules in `lib/modules` | 135 MiB | 7 modules |
| of which the JVM library | 26 MiB | Yes |
| of which two class-data archives | 29 MiB | No (KTD3) |
| GTK 3, icon themes, keyboard data, GL, Wayland and 40 other packages | about 77 MiB | Four small libraries |

libbluray's two Java archives reference four JRE modules: `java.base`, `java.desktop`, `java.rmi` and `java.xml`. The desktop packages arrive as dependencies of `openjdk-21-jre`, which the image installs only because the headless package lacks the X11 AWT library. That library links five X client libraries and nothing from GTK.

The owner decided on 2026-12-02 to ship the full runtime first and trim it later (`ROADMAP.md`, "Disc menu checkpoint"). This plan is that trim.

Two facts make the trim risky. A past replacement of a Debian package by a project build dropped two components the application used while the image built and its smoke test passed (`docs/solutions/best-practices/static-ffmpeg-build-silently-drops-components-the-application-uses.md`). And the BD-J evidence is one synthetic fixture: no real BD-J disc has run, and BD-J runs in no image build or CI job.

### Key Decisions

- **Java 21.** Governs R1. (session-settled: user-directed — chosen over Java 25 and Java 27: Debian's libbluray 1.3.4 lacks upstream's Java 25 file-access fix, the JDK removed the Security Manager call libbluray's start-up needs from Java 24 on, and `tests/Fixtures/DiscMenus/bluray/README.md` records Java 25 failing that start-up.)
- **Whole modules only.** Governs R1, R2. (session-settled: user-directed — chosen over stripping classes inside modules and over a Baander-built JVM: one synthetic test disc cannot show which classes real discs load, and an own JDK build moves its security updates from Debian to Baander.)

### Requirements

**Runtime content**

- R1. The worker image runs BD-J menus on a Java 21 runtime that holds whole modules only: the modules libbluray's BD-J classes reference, and the modules those require.
- R2. Every shared library in that runtime resolves in the worker image, so no class in a kept module fails for a missing system library.

**Image content**

- R3. No deployed image installs a Debian Java package, the `libbluray-bdj` package, or the desktop packages they pull in. A JDK reaches build stages only.
- R4. The layers the worker stage adds to `production` total at most 65 MiB uncompressed, as the image history reports them.

**Build-time proof**

- R5. The image build fails when any of these holds:
  - libbluray's Java archives reference a module the runtime lacks;
  - a runtime library has an unresolved dependency in the worker image;
  - the archives' version differs from the installed libbluray;
  - the JVM cannot start with the module options libbluray passes.

**Behaviour**

- R6. The BD-J fixture drive passes inside the built worker image, with no other Java runtime present.
- R7. The time from runtime start to the first BD-J overlay on the fixture is at most 200 ms slower than on Debian's runtime, by the median of five runs each.
- R8. A BD-J session that ends without having shown a menu or a title leaves the runtime's captured error output in the worker log.

**Notices**

- R9. The worker image carries the licence notices of the linked OpenJDK runtime and of libbluray's Java archives, and `THIRD_PARTY.md` names their paths.

### Acceptance Examples

- AE1. **Covers R5.** Given a libbluray update whose Java archives reference `java.naming`, when the image builds, then the build stops and names `java.naming`.
- AE2. **Covers R5.** Given the link stage's package index is newer than the layer that installed `libbluray2`, so the archives are a different version, when the worker stage builds, then the build stops and names both versions.
- AE3. **Covers R8.** Given a BD-J title whose Java code fails before it draws or starts a playlist, when its session ends, then the worker log holds one warning with the runtime's error output, and the member sees the same message as today.
- AE4. **Covers R3, R6.** Given an image that still holds `/usr/lib/jvm`, when the production worker qualification runs, then it fails.

### Scope Boundaries

Considered and not built:

- **Removing unused libraries from kept modules.** Dropping `libjsound.so` and `libsplashscreen.so` would save two packages of about 1.4 MiB and would break R2's rule that kept modules stay whole.
- **A stand-in package that satisfies `libbluray-bdj`'s Java dependency.** It would keep the archives under dpkg, and it would tell apt a Java runtime is installed that is not. Reconsider if Debian splits the dependency.
- **A smaller JVM variant.** libbluray looks for the JVM library only under `lib/server` and `lib/client` of its Java home, and a minimal VM needs a Baander-built JDK, which the user declined.
- **The roadmap's subtitle-choice defect and the CI runner image's JDK.** Neither touches the worker's Java runtime.

#### Deferred to Follow-Up Work

- **An automated BD-J fixture run in CI.** The fixtures are untracked and need a host toolchain (`tests/Fixtures/DiscMenus/bluray/README.md`). Until that exists, R6 is a recorded manual run, as the first BD-J check was.
- **A first-frame deadline for a disc menu session that never presents.** `ROADMAP.md` already lists "a progress deadline for a stalled runtime message" under Sessions. R8 makes such a session diagnosable; the deadline ends it.
- **Build evidence for the linked runtime.** The disc binaries and the project FFmpeg carry none either (KTD8). One follow-up should bind all three through a worker-only evidence step.
- **A newer libbluray.** The image has 1.3.4 from December 2022, and upstream has since fixed memory-safety defects in its disc parsers. It is separate work with its own qualification, and it is the precondition for any later Java version.
- **Declaring the font packages BD-J text falls back on.** They reach `production` as undeclared dependencies of other packages. This plan does not change them.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **Link the runtime with `jlink` from Debian's OpenJDK 21 in a build stage `FROM base`.** `openjdk-21-jdk-headless` in trixie carries the module files and `jlink` at the JRE's own version (`21.0.13.1+2-1~deb13u1`). Building from `base` keeps the linked libraries on the release whose system libraries they must match, and a rebuild picks up Debian's security updates. Governs R1. (Inherits the Java 21 decision.)
- KTD2. **Name the four root modules explicitly: `java.base`, `java.desktop`, `java.rmi`, `java.xml`.** The linker adds `java.datatransfer`, `java.prefs` and `java.logging`, which those require. The list comes from the classes libbluray 1.3.4's two archives reference and from the `--patch-module` and `--add-reads` options in its `bdj.c`. The module gate in R5 keeps the list true when libbluray changes. Governs R1, R5.
- KTD3. **Ship no class-data archive.** HotSpot switches class-data sharing off when `java.base` is patched (`src/hotspot/share/runtime/arguments.cpp` at `jdk-21-ga`: "CDS is disabled when java.base module is patched"), and libbluray always passes `--patch-module=java.base=`. The 29 MiB of archives in Debian's runtime are never mapped for BD-J.
- KTD4. **The runtime lives at `/opt/baander/java`, with its `conf` directory inside it.** The compiled-in default in `bluray_menu.cpp` moves there. The `/etc/java-21-openjdk` read grant and the Debian architecture suffix go away, because a linked runtime holds its configuration as regular files and has no architecture in its path.
- KTD5. **Copy libbluray's two Java archives from the link stage; do not install the package.** `libbluray-bdj` depends on `default-jre-headless | java2-runtime-headless`, so apt would put Debian's 195 MiB runtime back. The archives keep their path under `/usr/share/java`, which libbluray searches and the Landlock read list scans. The version gate in R5 replaces the package's version lock on `libbluray2`.
- KTD6. **Install the four system packages the linked libraries need and `production` lacks: `libxi6`, `libxtst6`, `libasound2t64`, `libgif7`.** Measured with `ldd` over the runtime's 23 shared objects: they need 27 system libraries from 25 packages, and only these four are missing. Governs R2.
- KTD7. **Compress the module image at `zip-9`.** A trial link measured 54.3 MiB against 83 MiB uncompressed. Debian's runtime stores modules uncompressed, so R7 measures what the compression costs at start-up. A registry compresses layers again, and a module image already at `zip-9` gains little from that, so the saving on a pull is smaller than the saving on disk. U4 records both.
- KTD8. **Add no build evidence for the linked runtime now.** The evidence manifest is finalized once in a stage that will not hold the runtime, so binding it needs a worker-only finalize step. The inventory will class the runtime's files as unowned and record review gaps, as it does for `baander-disc-menu` and the project FFmpeg. The licence notices ship regardless (R9).
- KTD9. **Link with the Java launcher, run the start gate, then delete `bin`.** libbluray starts the JVM through `libjvm.so` and never runs `bin/java`. The launcher exists only so the link stage can prove the JVM starts with libbluray's module options.
- KTD10. **Report a silent BD-J session from the PHP side.** The runtime has no code that observes Java exceptions, and PHP already keeps the runtime's last 64 KiB of error output per session. Logging that tail when a BD-J session ends without output closes the gap with no change to the runtime's protocol. Governs R8.

### High-Level Technical Design

```mermaid
flowchart TB
  base[base: Debian trixie, PHP] --> link[builder-java-runtime]
  link -->|jlink, four root modules, zip-9| home["/opt/baander/java"]
  link -->|from libbluray-bdj| jars[two libbluray Java archives]
  link --> g1{{module gate: archives reference only linked modules}}
  link --> g2{{start gate: JVM starts with libbluray's module options}}
  production[production] --> worker[worker]
  home --> worker
  jars --> worker
  worker --> g3{{library gate: every runtime library resolves}}
  worker --> g4{{version gate: archives match installed libbluray}}
  worker --> menu[baander-disc-menu]
  menu -->|BLURAY_PLAYER_JAVA_HOME| libbluray[libbluray 1.3.4]
  libbluray -->|lib/server/libjvm.so, in-process| jvm[JVM with patched java.base and java.desktop]
```

### Measurements

All on 2026-12-02, in throwaway containers without network.

| Measurement | Value | How |
|---|---|---|
| Worker stage's Java layer | 257 MB | Image history of the worker image built from `a987fe915` |
| Packages that layer adds | 47, 271.5 MiB installed | Package lists of the `production` and `worker` images compared |
| Debian JRE directory | 195 MiB | Disk usage inside that worker image |
| Linked runtime, `zip-9` | 54.3 MiB (modules 24.2, JVM library 25.9) | `jlink` with KTD2's modules in the CI runner image, same JDK version |
| Linked runtime, uncompressed | 83.1 MiB | Same, without compression |
| Class-data archive, if generated | 25.7 MiB for both | Same, with `--generate-cds-archive` |
| System packages the runtime's libraries need beyond `production` | `libxi6`, `libxtst6`, `libasound2t64`, `libgif7` | `ldd` on the same 23 libraries in the worker image, mapped to packages |
| Links leaving the runtime home | None; `lib/security/cacerts` is a regular file | File listing of the linked runtime |

Not measured: a BD-J menu on the linked runtime. U4 runs it.

### Sequencing

U1, then U2, then U4. U3 is independent and lands before U4, so U4's negative control can observe its log line.

### Risks and Dependencies

| Risk | Mitigation |
|---|---|
| libbluray loads a class by name from a module outside the four. The module list rests on static references in its archives. | The fixture drive in U4, the start gate, and R8's log line for what the fixture does not reach. |
| A real disc calls an API the fixture's one Xlet does not. | Whole modules stay whole (R1, R2); R8 makes a failure diagnosable. |
| The link stage's package index is newer than the layer that installed `libbluray2`. | The version gate (R5, AE2). |
| `zip-9` slows class loading at menu start. | R7 and its stop condition. |
| The worker build in CI reads the build cache and does not write it, so the link stage may rebuild on every run. This is read from `.github/workflows/ci.yaml`, not observed. | U4 records the added build time. |
| Another session is changing disc menu code under `src/Transcode`. | U3 rebases on current `master` before it starts and touches two files. |

---

## Implementation Units

### U1. Link stage for the Java runtime

- **Goal:** A build stage produces the linked runtime, libbluray's two Java archives and their notices, and fails when the runtime cannot serve libbluray.
- **Requirements:** R1, R3, R5, R9.
- **Dependencies:** None.
- **Files:**
  - `Dockerfile`
  - `scripts/java-runtime-gate.sh` (new)
  - `packages/baander-images/tests/ApplicationBuildContractTest.php`
- **Approach:**
  1. Add `builder-java-runtime` `FROM base`, shaped like `builder-disc-probe`: one apt layer for `openjdk-21-jdk-headless` and `libbluray-bdj`, output under `/opt/baander/`.
  2. Find Debian's JDK directory with `dpkg --print-architecture`, so the stage adds no second amd64 assumption.
  3. Link per KTD2, KTD3 and KTD7, without debug information, manual pages or header files.
  4. Run the module gate and the start gate from the gate script, then delete `bin` (KTD9).
  5. Refuse a symbolic link that leaves the runtime home. Confinement grants reads inside the home only, and no automated run exercises BD-J under confinement, so such a link would fail only when a member opens a BD-J disc.
  6. Stage the two archives and the copyright files of `libbluray-bdj` and `openjdk-21-jre-headless` for U2 to copy.
- **Execution note:** Prove each gate fails once before relying on it: link without `java.rmi` and confirm the module gate names it.
- **Patterns to follow:** `builder-disc-probe` in `Dockerfile`; `scripts/ffmpeg-capability-gate.sh` for a gate that names each needed part; the apt idiom of the recent stages.
- **Test scenarios:**
  - The Dockerfile's deployed targets (`production`, `worker`) contain no install of an `openjdk`, `default-jre` or `libbluray-bdj` package; the contract test fails if one is added.
  - `builder-java-runtime` is not a stage parent of any deployed target.
  - `BuildInputsTest` still passes: the new stage adds apt packages only, and no unpinned download.
  - Covers AE1. With `java.rmi` removed from the module list, the build stops at the module gate and names `java.rmi`.
  - With a module list that links but an archive path that does not exist, the start gate fails and the build stops.
- **Verification:** The stage builds, both gates pass on current inputs, each gate has failed once on a deliberately broken input, and the linked home matches the measured size within a few MiB.

### U2. Worker image and runtime paths

- **Goal:** The worker image holds the linked runtime and no Debian Java, and `baander-disc-menu` uses it.
- **Requirements:** R1, R2, R3, R4, R5, R9.
- **Dependencies:** U1.
- **Files:**
  - `Dockerfile`
  - `packages/baander-disc-runtime/src/bluray_menu.cpp`
  - `packages/baander-disc-runtime/README.md`
  - `scripts/java-runtime-gate.sh`
  - `packages/baander-dev-qualification/src/Fixtures/Worker/Production.php`
  - `packages/baander-images/tests/ApplicationBuildContractTest.php`
- **Approach:**
  1. In `worker`, replace the install of `libbluray-bdj openjdk-21-jre` with KTD6's four packages.
  2. Copy the runtime home to `/opt/baander/java`, the archives to `/usr/share/java`, and the notices to `/usr/share/doc/libbluray-bdj/copyright` and a path beside the runtime's own `legal` directory.
  3. Run the library gate and the version gate in the worker stage, as the last build step that needs root.
  4. In `bluray_menu.cpp`, move the Java home default (KTD4), delete the configuration macro and its read-list entry, and delete the Debian architecture macro, which loses its only use.
  5. Keep the lines `FROM runtime AS production` and `FROM production AS worker` unchanged: the contract test cuts the Dockerfile on them.
  6. Add file tests to the production worker probe: the JVM library and both archives exist and are readable by the worker's user, and `/usr/lib/jvm` does not exist.
  7. Update the README's confinement paragraph and the fixture-check note to say where the runtime lives and that only the worker image holds it.
- **Execution note:** The binary and the image change in one commit. The same binary ships in every image, and images other than `worker` keep refusing BD-J discs with "BD-J titles need the Java runtime", as they do today.
- **Patterns to follow:** The in-image probe in `Production.php`, which tests files and runs no commands; the Dockerfile comment rule in `AGENTS.md` (name the mechanism, cite no plan).
- **Test scenarios:**
  - Covers AE4. The qualification probe fails on an image that holds `/usr/lib/jvm` and passes on the new worker image.
  - The probe fails when `/opt/baander/java/lib/server/libjvm.so` is absent.
  - Covers AE2. With an archive renamed to another version, the version gate stops the build and names both versions.
  - With `libxi6` left out of the worker stage, the library gate stops the build and names `libXi.so.6`.
  - `make check` in `builder-disc-probe` passes with the changed source under `-Wall -Wextra -Werror`.
  - An HDMV disc and a DVD still open in an image without the runtime: a missing read-list path grants nothing and does not fail confinement.
- **Verification:** The worker image builds with all four gates passing, its package list holds none of the old layer's 47 packages other than KTD6's four and their dependencies, and the worker stage's layers total at most 65 MiB.

### U3. Log a BD-J session that ends without output

- **Goal:** A BD-J session that shows nothing before it ends leaves the runtime's error output in the worker log.
- **Requirements:** R8.
- **Dependencies:** None.
- **Files:**
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php`
  - `src/Transcode/Infrastructure/DiscMenu/DiscMenuExecutor.php`
  - `tests/Unit/Transcode/Infrastructure/DiscMenu/DiscMenuExecutorTest.php`
- **Approach:** Per KTD10. When a run ends on a path that does not already log the error tail, and its `ready` message carried `bdj: true`, and no presentation, overlay or title was relayed, log one warning with the tail. The member-facing message stays as it is; `DiscMenuFailure` carries no process output by design.
- **Patterns to follow:** The existing warning in `DiscMenuExecutor::fail()`; `.agents/rules/architecture-rules.md` for the Transcode context.
- **Test scenarios:**
  - Covers AE3. A BD-J runtime sends `ready`, then `stopped`, with error text on standard error and no presentation: one warning holds that text.
  - A BD-J session whose player stops reading before anything was shown: the same warning is logged once.
  - A BD-J session that relayed an overlay and then closed: no such warning.
  - An HDMV session that ends without a presentation: no such warning.
  - A session that fails through the existing `error` message path: the tail is logged once, not twice.
- **Verification:** The DiscMenu unit tests pass, and PHPStan and the import check pass on the two changed source files.

### U4. Qualify in the built image and record

- **Goal:** The trimmed runtime is proven on the built worker image, and the roadmap and notices say what ships.
- **Requirements:** R4, R6, R7, R9.
- **Dependencies:** U2, U3.
- **Files:**
  - `THIRD_PARTY.md`
  - `ROADMAP.md`
- **Approach:**
  1. Build the worker image from the commit and run the BD-J, HDMV and pop-up fixture drives inside it as the worker's user, read-only, without network, with the fixtures and the fixture binary mounted.
  2. Run the negative control: a throwaway image whose runtime is linked without `java.rmi`. Record how the failure surfaces and that U3's warning appears if the session is silent.
  3. Time runtime start to first BD-J overlay, five runs each, on the last image with Debian's runtime and on the new image (R7).
  4. Record the worker stage's layer sizes from the image history (R4), their compressed sizes before and after, the compressed size with an uncompressed module image for comparison, and the added build time of the link stage.
  5. Run the packaged inventory on the worker image and record the gaps it reports under `/opt/baander/java` (KTD8).
  6. Rewrite the BD-J bullet in `THIRD_PARTY.md`: what is linked from which Debian package, the licence identifiers, and the notice paths inside the image.
  7. Record the delivery in `ROADMAP.md` in its checkpoint form, remove "Trim the 257 MB Java layer", and correct the stale statement that the PHP adapter does not start the Blu-ray runtime (wired by `3c5d70d40`).
- **Execution note:** This unit is qualification and records. Every figure it writes comes from a command run in this unit, per the verified-commit-claims skill.
- **Test scenarios:** Test expectation: none -- the unit runs existing checks against the built image and writes records.
- **Verification:** The fixture drives pass in the built image, the negative control fails visibly, R4 and R7 hold with their numbers recorded, and `prose-fix` has run on the changed prose.

---

## Verification Contract

| Check | Proves | Applies to |
|---|---|---|
| `php scripts/build-application.php --target worker --tag <tag>` | The four build gates pass (R5) and the image builds | U1, U2 |
| Tooling PHPUnit suite (`phpunit-tooling.xml.dist`) | `ApplicationBuildContractTest`, `BuildInputsTest`, `PythonBoundaryTest` | U1, U2 |
| `composer check:tooling-format`, `composer check:tooling-architecture`, PHPStan with `phpstan-tooling.neon` | Changed tooling PHP | U2 |
| `bash scripts/test-worker-production-container.sh` with `BAANDER_TEST_IMAGE` set to the built image | The production worker qualification, including the new file tests (R3) | U2 |
| PHPUnit on `tests/Unit/Transcode/Infrastructure/DiscMenu` | R8 | U3 |
| `make phpstan PHPSTAN_OPTIONS='--no-progress <changed paths>'` and `composer check:imports` | Changed application PHP | U3 |
| `python3 packages/baander-disc-runtime/tests/bluray_fixture_check.py <fixture binary> <fixtures directory>` inside the built worker image. The fixture binary is built beforehand from the changed source by the Makefile's `bluray-fixture-check` rule, in a container with the disc build packages, and mounted with the fixtures | R6 | U4 |
| `bash scripts/collect-packaged-inventory.sh --image <image> --target worker` | Inventory integrity; the gap count for KTD8 | U4 |
| `make ci` | The static and unit gates before landing | All |

The BD-J fixture drive has no automated caller. R6 is met by the recorded run in U4.

---

## Definition of Done

- R1 to R9 hold, each with the check that shows it recorded in `ROADMAP.md`.
- The worker image built from the final commit passes all four build gates, the production worker qualification and the fixture drives.
- `ROADMAP.md` carries the layer size before and after, the start-up timings, the negative control's outcome and the inventory gap count, each from a command run in U4.
- `THIRD_PARTY.md` and the runtime README match what the image ships.
- `ce-code-review` has run on the change and its justified findings are applied.
- No throwaway stage, negative-control image definition or abandoned gate variant remains in the diff.

---

## Sources

- libbluray 1.3.4, `src/libbluray/bdj/bdj.c`: the Java home search, the JVM library directories, and the module options (`https://code.videolan.org/videolan/libbluray`, tag `1.3.4`).
- libbluray `ChangeLog` on `master`: 1.4.1 "BD-J: Fix filesystem hooking in Java 25"; 1.5.1 parser fixes.
- OpenJDK `jdk-21-ga`, `src/hotspot/share/runtime/arguments.cpp`: class-data sharing is disabled when `java.base` is patched. `src/java.base/share/classes/java/lang/System.java` at `jdk-21-ga`, `jdk-25-ga` and `jdk-27-ga`: the private method libbluray's Security Manager workaround calls exists only at 21.
- `tests/Fixtures/DiscMenus/bluray/README.md`: the fixture toolchain and the recorded Java 25 failure.
- `docs/solutions/best-practices/static-ffmpeg-build-silently-drops-components-the-application-uses.md`: name each needed part, derive library needs with `ldd`, gate in the build stage and again in the final image.
- `packages/baander-disc-runtime/src/bluray_menu.cpp`: the compiled-in Java home, the Landlock read list and the JVM options.
- `src/Transcode/Infrastructure/DiscMenu/DiscMenuSessionRun.php`, `DiscMenuExecutor.php`, `DiscMenuRuntimeProcess.php`: where the error tail is kept and when it is logged.
- `packages/baander-images/tests/ApplicationBuildContractTest.php`, `packages/baander-dev-qualification/src/Fixtures/Worker/Production.php`: the two patterns for asserting image content.
