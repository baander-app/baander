---
title: Preset Ladder and Fresh Requirements - Plan
type: fix
date: 2026-12-05
topic: preset-ladder-and-requirements
artifact_contract: ce-unified-plan/v1
product_contract_source: owner-decisions-2026-12-05
execution: code
---

# Preset Ladder and Fresh Requirements - Plan

## Goal Capsule

- **Objective:** The deploy presets span the whole operator range: seven
  doubling sizes from a 1 GB Raspberry Pi 3 B+ bare minimum to a 64 GB
  many-core host, with example files at every step and qualification
  claims at the anchors. The system requirements page carries measured
  values from the current image and the current code: encode costs on
  the project's own FFmpeg 8.1 build, an idle-footprint section the
  page has never had (worker pair CPU, SSD write rate, the 500 MB log
  tier budget on 8 GiB+ hosts, per-request security latency), and
  pooler-era household memory replacing the pre-pooler table.
- **Means:** Six units. The idle-footprint section lands from December's
  verified numbers (U1); eight new example presets join the six, with
  per-size Redis memory and the docs and site tables (U2); the PHP heap
  becomes a size-derived knob instead of a hard-coded 256 MB (U3); the
  encode cost tables re-run on FFmpeg 8.1 through the qualification cost
  harness (U4); pooler-era household memory re-measures at the anchor
  sizes (U5); the anchor qualification claims run, including the owed
  4 GB remux claim and the slot-count drill above the defaults (U6).
- **Product authority:** The owner chose on 2026-12-05: seven steps with
  anchors qualified (1, 4, 16, 64 GB); the 1 GB claim is remux - one
  original-file playback plus one stream copy, swap off - with a
  1 GB transcode preset marked offline/queue-only; the ARM64 build
  matrix runs as its own follow-up plan, with the 1 GB size claim
  qualified earlier on a 1 GiB x86 VM; the re-capture covers all three
  measurement blocks.
- **Execution profile:** Units land as local commits on `master`, pushed
  to both remotes. Gates per unit: the preset suites
  (`PresetDeploymentTest`, `WorkerLifecycleTest`), the website
  `ReferencePagesTest`, the deployment-profile unit suites for the heap
  knob, PHPStan (both configurations) and `composer check:imports`, the
  tooling fixer on package files, and `prose-fix` on documentation.
  Measurement units run the qualification harness on the reference
  host and record their raw numbers in `ROADMAP.md`.
- **Stop conditions:**
  - Stop and ask if a size cannot hold its claim on real hardware; its
    values get lowered, not its claim softened.
  - Stop and ask before introducing any container CPU, memory or PID
    limit - capacity stays bounded by job slots (standing decision).
  - Stop and ask before scaling the 500 MB log-tier rule; the owner set
    it flat for 8 GiB+ hosts and this plan budgets it, not changes it.
  - A qualification anchor without its hardware stays guidance, exactly
    as the 8 and 16 GB points are today; never mark it qualified.
- **Open blockers:** The Pi 3 B+ claim needs the ARM64 image workstream
  (separate plan) and the physical board. The 64 GB anchor runs on the
  reference host's 62.7 GiB, which the claim must state. Slot counts
  above the 8+12 defaults need the control-pool drill before any top-end
  claim.

---

## Product Contract

### Summary

The requirements page's measured figures date to 3-4 November 2026, and
its software encode table predates even the current image: it was
measured on FFmpeg 5.1 in Debian 12, the images have since moved to
Debian 13 with FFmpeg 7.1 and then to the project's own FFmpeg 8.1
build, and the page itself notes neither cost table has been measured
on it. Its household memory table predates the connection pooler, the
removal of container limits and capability/size itself. It has no
idle or steady-state figures at all, while December's work transformed
them: the log agent's idle SSD writes fell from about 34 KB/s to about
0.17 KB/s, with 8 GiB+ hosts holding the index in a 500 MB in-memory
tier; the worker pair fell from about five percent of a core to about
0.05 with its IPC store on tmpfs; and the security layer was measured
at 4.3 ms per median API request. The preset ladder stops at the same
range it started with: three sizes (4, 8, 16 GB) whose bounds in code
already span 1 web worker at 32 MiB shared buffers to 16 workers at
16 GiB, so the ladder is configuration, docs and qualification - the
two code gaps are the hard-coded 256 MB PHP heap and the flat 192 MiB
Redis default.

### Problem Frame

Operators at both ends have no starting point: a Pi 3 B+ owner has
nothing to copy and no claim to trust, and a 64 GB host owner is told
to start from a 16 GB example and guess upward past unproven slot
counts. The November numbers were captured once and then left behind
by three image moves and a month of performance work; nothing in the
process regenerates them, so the page's authority decays by default.
The fix is a ladder with qualified anchors at honest claims, and a
re-capture that brings the page to the current image and code - plus
an idle-footprint section so the December work's numbers have a home.

### Decisions

1. **Seven doubling steps, anchors qualified.** Sizes 1, 2, 4, 8, 16,
   32 and 64 GB, each with `remux` and `transcode` example files
   (fourteen total, up from six). Qualification claims at 1, 4, 16 and
   64 GB; the 2, 8 and 32 GB points stay unqualified guidance exactly
   as 8 and 16 are today.
2. **The 1 GB floor claims remux.** One original-file playback plus one
   stream copy on 1 GiB with swap off - the claim shape mirrors the
   pending 4 GB remux claim. A 1 GB `transcode` example exists with
   zero video slots and two audio slots, marked offline/queue-only:
   audio rendition is cheap (about 55 MiB and 0.008 CPU-seconds per
   output second measured), video conversion is not, and zero video
   slots already mean "queue nothing" by the existing slot semantics.
   Withdrawn by the owner on 2026-12-11: the 1 GB leg did not finish
   `start`, and the levers examined could not plausibly carry it. The
   1 and 2 GB points stay unqualified examples, and the Raspberry Pi
   3 B+ claim lapses with the floor. The record is in
   `git show 9b382b06b:docs/plans/2026-12-08-1727-fix-one-gigabyte-worker-footprint-plan.md`
   (owner decisions of about 20:50).
3. **ARM64 as its own plan.** The Pi needs multi-arch builds of the
   app, worker (own FFmpeg 8.1 aarch64 compile), operator, database
   and log-agent images; that workstream follows this plan. The 1 GB
   size claim can be qualified before it on a 1 GiB x86 VM; the Pi
   claim waits for the board.
4. **One measurement campaign, three blocks.** Encode costs on
   FFmpeg 8.1 (software and hardware paths), a new idle-footprint
   section, and pooler-era household memory at the anchors - one
   harness campaign covering all three.
5. **Per-size knobs that exist today get used.** Redis memory scales
   with the size (32 MiB at 1 GB up to 192 and beyond at the top); the
   log agent's tier follows its own 8 GiB rule (off at 1, 2 and 4 GB,
   500 MB reserved above) and the memory budgets state it. The
   smallest size keeps the pooler: about 25 MiB for uniform behavior,
   within the 1 GB sketch's room.
6. **The PHP heap becomes size-derived** (U3): 128 MiB at the two
   smallest sizes, 256 as today through 16 GB, 512 at 32 and 64 GB -
   a ceiling, not a reservation, matching how the profile already
   carries every other size value.

### Guarantees

- **The kill order stands.** Nothing in the ladder adds container
  limits; the OOM scores keep protecting state services at every size.
- **Slot semantics stand.** Zero disables a kind; capacity stays
  bounded by slots; pooler-derived slot maximums keep rejecting
  oversized values at render and build time.
- **Claims stay honest.** Every table and claim on the requirements
  page names its host, its image and its date; an anchor without its
  qualification run stays guidance.
- **The existing examples keep their values.** The 4, 8 and 16 GB
  starting points do not move; the ladder extends, it does not
  re-grade what operators already run.

### Non-Goals

- No ARM64 build work in this plan (its own plan follows).
- No change to the log-tier sizing rule, the pooler architecture or
  the worker pair's shape.
- No re-grading of the 4, 8 and 16 GB values.
- No live settings: changing size replaces the deployment, as today.

---

## Units

### U1 - Idle-footprint section on the requirements page

A new section between Memory and CPU stating the December measurements
with their hosts and dates: the worker pair at about 0.05 percent of a
core and its IPC store on a 16 MB tmpfs volume; the log agent's idle
writes at about 0.17 KB/s with the tier off and its 500 MB reservation
with the tier on (a line the Memory section's estimate must now
include for 8 GiB+ hosts); the media worker's database asks on their
250 ms cadence; and the security layer's measured 4.3 ms median
request with 2.6 ms of security work in it. Sources: this session's
live probes and the roadmap's 2026-12-03 security entry.

### U2 - Eight new example presets and the ladder tables

`example-1gb-remux.json`, `example-1gb-transcode.json`, the 2 GB pair,
the 32 GB pair and the 64 GB pair, with per-size Redis memory in each
file's `resources`. The size values follow the ladder sketch: 1 GB at
1 web worker, 2 database slots, 1 consumer, 32 MiB shared buffers and
2 MiB work memory (remux 1 copy slot; transcode 0 video, 2 audio); 2
GB at 1/3/1 with 64 MiB; 32 GB at 8/12/4 with 512 MiB and 32 MiB; 64
GB at 12/16/4 with 1024 MiB and 64 MiB, top-end slots 12 video with 16
audio at 32 GB and 16 with 24 at 64 GB, remux copy slots 1, 1, 8 and 8.
Docs move with them: the starting-point table in
`deployment-profiles.md`, the preset README's comparison table and
six-example wording, and the site's Deploy preset page
(`ui/site/reference/deploy.php`), whose `ReferencePagesTest` pins the
six-file universe and uses `example-32gb-remux.json` as its negative
case - the pin moves with the ladder. `PresetDeploymentTest`'s glob
picks up every new file automatically.

### U3 - The PHP heap becomes a size-derived knob

`DeploymentProfile` gains a heap value derived from the size (128 MiB
at 1 and 2 GB, 256 through 16, 512 at 32 and 64) with its bounds stated
in the profile and the docs; the preset renderer passes it; the
worker manifests and `--memory-limit` arguments follow it as they
follow the other size values today. The default stays 256 for an unset
profile so development instances do not move.

### U4 - Encode costs re-measured on FFmpeg 8.1

The qualification cost harness re-runs the software table (alone and
at eight at once, the same synthetic 1080p30 H.264/AAC source) and the
hardware table (`h264_vaapi` and `hevc_vaapi` at the same concurrency
steps) on the current own-build image, on the same reference host. The
requirements page's two cost tables and the pooler-note paragraph move
to the new numbers with their date; the November tables are removed,
not kept alongside.

### U5 - Pooler-era household memory at the anchors

The household qualification scenario (two players, library scan,
metadata updates, cold import) re-runs at 1 GB on a 1 GiB x86 VM with
swap off, at 4 and 16 GB on the reference host, and at the top end on
the reference host's 62.7 GiB stated as such. The pre-pooler table and
its caveats are replaced; the per-component peaks keep their
reclaimable-cache caveat.

### U6 - Anchor qualification claims

The claims, in order of cost: 1 GB remux on the 1 GiB x86 VM; the owed
4 GB remux claim; 16 GB on the reference host; the top-end anchor
with the control-pool drill at slots above 8 video and 12 audio (the
pooler control pool's one-second wait is the unproven note to close).
Each claim lands in the requirements page's qualification wording and
the roadmap. The Pi 3 B+ claim itself moves to the ARM64 plan.

---

## Measurement and Falsification

The ladder is falsified if a starting point's values contradict its
claim on real hardware: a 1 GB deployment that cannot hold one
playback plus one copy with swap off gets smaller values, not a softer
claim. The campaign is falsified if the new numbers cannot be
reproduced by a second harness run on the same host and image; each
table names the image digest it measured. The existing gates police
the rest: `PresetDeploymentTest` validates every example file's bounds,
`ReferencePagesTest` pins the site table, and the profile bounds reject
values outside the pooler-derived maximums at render and build time.

## Deliverables

- One commit per unit on `master`, pushed to both remotes.
- Fourteen example presets; three docs tables in step; a size-derived
  heap knob; requirements-page tables measured on the current image.
- `ROADMAP.md` records each qualification claim with its raw numbers.
- The ARM64 build plan as its own follow-up document.
