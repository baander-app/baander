---
title: Equalizer profiles and output assignments - Plan
date: 2026-11-29
type: feat
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Equalizer profiles and output assignments - Plan

## Goal Capsule

- **Objective.** A listener can take a headphone correction to another signed-in device and hear the right settings again when they return to their headphones or speakers.
- **Product authority.** The requester confirmed the scope and first-load recovery behavior on 2026-11-29.
- **Open blockers.** None for implementation planning.
- **Execution.** Use `feat/equalizer-profiles-and-output-assignments` in an isolated worktree. Land one local commit per unit. The lead owns API generation, integration and roadmap evidence. A physical output check needs a browser that exposes two distinguishable outputs.

## Product Contract

### Summary

Extend Bånder’s account profiles so each playback device can remember the profile for each of its outputs. A saved edit reaches sessions listening through that profile. Listeners can also exchange complete Bånder profiles and import or export common parametric headphone corrections.

### Current behavior

Named profiles already belong to the user in PostgreSQL. The web selector lists them from the account API. Creating one saves its name and icon with an empty payload. A separate Save captures the current chain. The resource exposes a record version and update time, while OpenAPI describes the processing payload as a generic object. [Profile entity](../../src/UserPreference/Infrastructure/Doctrine/Entity/EqDeviceProfileEntity.php) · [Controller](../../src/UserPreference/Interface/Controller/EqDeviceProfileController.php) · [Resource](../../src/UserPreference/Interface/Resource/EqDeviceProfileResource.php) · [Web selector](../../ui/web/src/features/equalizer/components/ProfileSelector.tsx)

Activating a profile applies its payload in the browser and the server returns its ID. A later list refresh updates the selector. The selected ID and offline named-profile fallback live in memory. The browser persists its working bands and processing settings separately, and account audio preferences also synchronize that working chain. [Profile adapter](../../src/UserPreference/Infrastructure/EqDeviceProfileAdapter.php) · [Profile store](../../ui/web/src/features/equalizer/stores/eq-profiles-store.ts) · [Bands](../../ui/web/src/features/equalizer/stores/eq-bands-store.ts) · [Processing](../../ui/web/src/features/equalizer/stores/eq-processing-store.ts) · [Account audio preferences](../../ui/web/src/features/settings/hooks/use-audio-preferences.ts)

The parametric editor keeps dragged frequencies in component state. Its shared band settings contain gain and Q. An AutoEq correction can specify a different center frequency and filter type for each band, so reproducing one requires those values at playback as well as in the saved profile. [Parametric editor](../../ui/web/src/features/equalizer/components/PEQPanel.tsx) · [Audio processor](../../ui/web/src/features/player/services/audio-processor.ts) · [AutoEq example](https://github.com/jaakkopasanen/AutoEq/blob/master/results/oratory1990/over-ear/HIFIMAN%20Edition%20XS/HIFIMAN%20Edition%20XS%20ParametricEQ.txt)

### Key decisions

- **Recover unnamed settings by invitation.** Governs R9. (session-settled: user-directed — chosen over automatic account import: the browser snapshot has no recorded owner.)
- **Support manually named outputs.** Governs R5. The listener can identify the headphones even when the browser exposes only its default destination. Browser permission and identifier rotation can also affect recognition. [Audio Output Devices API](https://www.w3.org/TR/audio-output/)

### Requirements

**Profiles and outputs**

- R1. Creating a named EQ profile captures the current processing chain and makes it selectable with identical parameters on other devices signed in to the account.
- R2. The profile has an explicit payload schema version independent of its edit revision. It preserves graphic and parametric bands, filter type, frequency, gain, Q, preamp, compression, stereo processing, crossfeed, and existing chain settings including normalization, loudness contour, stage order and enable states. [Current settings snapshot](../../ui/web/src/features/equalizer/stores/eq-settings.ts)
- R3. An output assignment associates one output of one playback device with one account profile. Multiple outputs can use the same profile, and the listener can view their assignments from another signed-in device.
- R4. Selecting a recognized output restores its assignment across output switches and new sessions on that device.
- R5. When Bånder cannot identify the physical output, the listener can select a named output manually and restore its assignment.

**Account API and live playback**

- R6. The authenticated API supports creating, listing, reading, updating and deleting profiles and assignments owned by the account. The checked-in [OpenAPI contract](../../openapi.json) describes their identities, payload versions, fields and responses for first-party clients.
- R7. Concurrent edits to a profile use the last save accepted by the server. The editor surfaces the winning update time and tells the listener when another save supersedes theirs.
- R8. A saved profile change updates audio in every active session using that profile without a reload. Sessions using another profile retain their own processing, including during account audio-preference refreshes.

**Recovery and exchange**

- R9. On first signed-in load, offer to save distinct unnamed browser settings as a new account profile. Preserve the local snapshot through deferral or failed upload and acknowledge recovery only after the user decides and any requested save succeeds.
- R10. Preserve existing account profiles and their saved parameters. Repeated recovery attempts must leave a single recovered profile for each accepted snapshot.
- R11. Bånder import and export round-trip a complete named profile with its payload schema version. Output assignments stay with the playback device.
- R12. AutoEq and Equalizer APO parametric text import and export preserve the represented preamp and supported filters, including peaking and low and high shelves. Before importing, identify unsupported instructions so the listener can correct the file without changing an existing profile.

### Key flows

- F1. A listener creates “HD 600” on a desktop, selects it on a second device, and assigns it to that device’s headphones. Reconnecting those headphones restores the assignment. Covers R1–R5.
- F2. The listener edits “HD 600” on the desktop and saves. The headphone session applies the saved revision while the living-room session continues using “Speakers.” Covers R7–R8.
- F3. On first login after upgrade, the listener sees a recovery offer before account restoration can overwrite a distinct local snapshot. They can return to the offer and complete it after a failed save. Covers R9–R10.

```mermaid
flowchart LR
    Laptop["Laptop / headphones"] --> HD["Account profile / HD 600"]
    Tablet["Tablet / named headphone output"] --> HD
    Speakers["Laptop / speakers"] --> Room["Account profile / Speakers"]
```

### Acceptance examples

| ID | Observation | Covers |
| --- | --- | --- |
| AE1 | Create a desktop profile with a shelf, a peaking filter at a nonstandard frequency, preamp, compression, stereo width and crossfeed. After login, a second device can select it and apply every parameter without a second Save on the desktop. | R1, R2 |
| AE2 | Assign headphones and speakers on one device, switch between them, then sign in again. Each recognized output restores its own profile. On another device both assignments are visible and neither changes that device’s selection. | R3, R4 |
| AE3 | With only a default audio destination exposed, selecting the manually named “Living room speakers” restores its assigned profile. | R5 |
| AE4 | With the EQ panel closed on a second session using “HD 600,” save a change from the first. The second session’s audio changes during playback and a third session using “Speakers” keeps its settings. Two overlapping saves converge on the last accepted one and the earlier editor sees that save’s time. | R7, R8 |
| AE5 | On a shared browser, a local chain differs from the signed-in account. Defer recovery, reload, accept, interrupt the save and retry. The chain remains recoverable throughout, the account gains one named copy, and existing named profiles retain their settings. | R9, R10 |
| AE6 | Export a complete Bånder profile and reimport it on another device. All chain parameters survive. Import a parametric text correction and export it again. Compare the preamp and each filter’s type, frequency, gain and Q, and verify those values reach the player. A file with an unsupported instruction identifies the offending line before changing a profile. | R2, R11, R12 |
| AE7 | A first-party client using the OpenAPI description can manage a profile and two assignments, enumerate them on another signed-in device, and remove an assignment without deleting the shared profile. Another account cannot read or change those resources. | R3, R6 |

### Scope boundaries

This feature covers first-party web playback and the account API for future native clients. Native app implementation, third-party Subsonic playback and server-side DSP in the transcoder are separate work. The parametric text exchange covers headphone corrections. Bånder’s versioned format carries the full processing chain.

## Planning Contract

### Key technical decisions

- KTD1. Use one versioned processing snapshot across named profiles, account audio preferences, A/B comparison, editor preview, file exchange and graph restoration. Keep the existing preference history, rollback and conflict semantics. Give graphic mode its established ten centers and endpoint shelves. Parametric mode carries an ordered list of enabled or bypassed filters with explicit type, frequency in Hz, gain in dB and Q. A distinct input preamp in dB precedes the reorderable stages. Preserve master gain, all six stage identities, enabled flags, preset, visualizer mode and every field of the current snapshot. Payload schema version describes decoding. Record revision orders accepted writes. [Snapshot](../../ui/web/src/features/equalizer/stores/eq-settings.ts) · [Preference validator](../../ui/web/src/features/settings/audio-preference-payload.ts)
- KTD2. Keep the profile resource and add a separate assignment resource. Each assignment has a public ID, the registered device’s public ID, a stable output key and label, and the profile’s public ID. Generate the output key locally and retain browser sink identifiers only in the installation’s account-scoped binding. This lets the listener rebind a rotated identifier or create a manually named output. Use the Session application contract to resolve an owned device. The registration endpoint returns a message today. Resolve the current device by matching the installation token in its account’s device list. [Device adapter](../../src/Session/Infrastructure/DeviceAdapter.php) · [Device registration](../../src/Session/Interface/Controller/DeviceController.php)
- KTD3. Preserve existing profile IDs, names, output tokens and stored JSON during migration. Explicit binding creates an assignment on the selected device. The old token never establishes installation ownership, even when the account lists only one device. (session-settled: user-approved — chosen over inferring a playback device: historical profiles record no installation for the token.) Covers R3, R4, R10. Decode historical snapshots by their actual saved fields. Keep absent settings absent until a listener explicitly saves a complete chain. Preserve unknown legacy values for retrieval and export, identify unsupported content before applying it, and never backfill an empty profile with another session’s settings.
- KTD4. Serialize profile writes against a fresh, owned row inside one transaction. Return the persisted revision and update instant from that write. Use revision for ordering, including two saves in the same clock interval, and authoritative server time for display. Profile metadata and payload changes both advance revision. The updated editor supplies its baseline revision for supersession feedback. A stale baseline does not reject the save. A partial metadata update preserves fields absent from its request.
- KTD5. Move profile and assignment reads into the authenticated playback lifecycle. Keep the account working chain separately from draft edits and the named profile currently feeding the graph. Preserve the existing account preference reader, retries and history for unassigned playback. While a named profile owns the graph, account preference reads only refresh the fallback and named-profile changes never enter the account auto-save path. Invalidate or fence pending reads, debounce and retry callbacks by account and selection generation at transitions. A list refresh alone cannot select or activate an unrelated profile. [Preference bootstrap](../../ui/web/src/features/settings/hooks/use-preference-bootstrap.tsx) · [Live update ownership](../../docs-book/part-2-developer-guide/architecture/live-updates.md)
- KTD6. Preserve one immutable browser recovery candidate before account bootstrap can replace either local settings key. Persist its operation identity once across tabs. After acceptance, the server records the account, operation identity, normalized request fingerprint and outcome in the same transaction as profile creation. (session-settled: user-directed — chosen over automatic account import: the browser snapshot has no recorded owner.) Governs R9, R10. A repeated request with the same body returns the prior outcome even when the name or quota would now prevent a new create. Preserve the outcome if the recovered profile is subsequently deleted.
- KTD7. Use the existing Web Audio processing graph. Native peaking filters accept Q. For parametric low and high shelves use coefficient-defined IIR filters at the actual context sample rate. Built-in Web Audio shelves ignore Q. Keep the historical graphic shelf response when interpreting old graphic settings. Use the same frequency-response model in the editor, and verify playback against independent reference values. The analysis worklet and BAC metering remain independent of audible EQ. [Web Audio filters](https://www.w3.org/TR/webaudio-1.0/#enumdef-biquadfiltertype) · [Equalizer APO filter semantics](https://sourceforge.net/p/equalizerapo/wiki/Configuration%20reference/) · [Audio processor](../../ui/web/src/features/player/services/audio-processor.ts)

### High-level technical design

These sketches describe ownership and sequencing. Unit files below identify the implementation boundaries.

| Boundary | Contract |
| --- | --- |
| Profile collection and item | Extend existing create to accept a complete versioned payload. Preserve name-only creation and existing item, activate and default-profile behavior. Document the actual list, create and activate envelopes. Validate versioned writes before any mutation. Keep legacy payload reads distinct. |
| Assignment collection and item | Add authenticated list/create and get/update/delete under `/api/user/eq-output-assignments/`. Give an output at most one assignment per account and device. Renaming its label keeps the output key. Deleting an assignment retains the shared profile. |
| Persistence | Store assignment UUID, public ID, owner UUID, internal device and profile UUIDs, output key, label and timestamps. Enforce uniqueness on owner/device/output key and same-owner device/profile references. Forgetting a device or deleting a deletable profile clears its assignments under the same database commit. Reuse statement-level user-scoped preferences capture. |
| Accepted save | Editor baseline → lock fresh profile → apply submitted fields → advance revision and stamp → commit → publish preferences invalidation → refetch. An old response cannot replace a newer acknowledged revision. |
| Playback | Two deck sources → shared input preamp → configured stage order → normalization → listening volume → active sink. Use a stable EQ stage inlet and outlet so zero active filters, bypass, and a filter-bank replacement all keep one signal path. |
| Recovery | Unexamined local settings → frozen candidate → compare with account → offer if distinct → deferred, declined or accepted → durable save outcome. Unknown account state and failed writes keep the candidate pending. |

| Output or session condition | Selection and restoration |
| --- | --- |
| Recognized, permitted sink | Confirm the actual selected sink and current device, then resolve its assignment. Persist a rotated identifier only after the browser or listener confirms the same output. |
| Default-only, denied permission, disconnected or ambiguous | Show manual output selection. Route audio through the browser default when needed. Never infer headphones from a label or apply the previous physical output’s correction to an unknown sink. |
| Named profile selected without an assignment | Apply it for this listening session. Persist an output assignment only on the listener’s assignment action. |
| Assignment/profile disappears | Clear the affected binding and resume the account working chain. Use neutral defaults if that account has no saved working chain. Another output using an available profile continues playing. A failed read is not evidence of deletion. |
| Remote save while editor has a draft | Apply the winning revision to active playback. Retain the draft and its baseline in the editor, show the winning time, and let an explicit Save submit the draft as a new revision. |

### Delivery order

The numbered units below are the delivery order. U2 and U3 can be developed independently after U1. U4 owns preference synchronization, U5 owns output selection, and U6 owns recovery. Integrate each family of changes before running shared-state checks.

## Implementation Units

### U1. Define the processing snapshot and historical decoding

**Requirements.** R1, R2, R10–R12. KTD1, KTD3.

**Files.** `src/UserPreference/Interface/Request/`, `src/UserPreference/Application/`, `ui/web/src/features/settings/audio-preference-payload.ts`, `settings-actions.ts` in the same feature, and `ui/web/src/features/equalizer/stores/`.

Define matching transport and runtime validators for the new version. Use it for capture, validation and application. Keep unnamed audio preferences and their historical representations readable and writable through their supported endpoints. Inventory formats accepted by current PHP and web callers and retained history before changing their readers. Map saved ten-band gain/Q values to historical centers/types, retaining original gain and Q. Use neutral input preamp for chains that predate it. An empty profile leaves current audio untouched. Apply a known historical partial using the same merge semantics as the current selector. Unreadable data remains available intact. Preserve existing byte and account limits. Document finite numeric domains and supported filter count in the schema, including the editor’s advertised fifteen parametric filters and broad Q values found in AutoEq corrections.

**Verify.** Run shared fixtures through PHP and TypeScript covering old empty, partial, complete and opaque payloads, an old numeric local band array, full graphic and parametric snapshots, disabled bands, future versions and invalid numbers. An invalid chain leaves both stores and the graph untouched. Verify account preference history/rollback and comparison restoration on both supported representations.

### U2. Apply the snapshot to the player and parametric editor

**Requirements.** R1, R2, R8, R12. KTD1, KTD7. Depends on U1.

**Files.** `ui/web/src/features/player/services/audio-processor.ts`, `audio-service.ts` beside it, `ui/web/src/features/equalizer/components/PEQPanel.tsx`, `EqualizerPanel.tsx`, `ProcessingPanel.tsx` and the EQ stores.

Wire frequency, type, enabled, gain, Q and preamp through the shared snapshot to actual playback. Store a frequency edit on drag commit and keyboard input. Draw the response of the active filter bank. Replace the current approximation, which can produce a nonfinite curve at legal low Q. Preserve ten-band presets, the fifteen-band parametric editor, A/B comparison, two-deck crossfade and graph reapply after connect/resume. Change filter-bank topology without interrupting playback or leaving two gain paths connected. Passive playback retains pending settings and reports that the graph is unavailable.

**Verify.** Edit a nonstandard center frequency, remount the editor, reconnect the processor and measure the same response. Render known peaking and shelf impulses at 44.1 and 48 kHz, with Q below 0.5 and two distinct shelf Q values. Compare the measured response with independent reference coefficients and a declared numerical tolerance. Verify bypass, preamp before compression, movable master gain, volume and the audio path when the analysis worklet is unavailable.

### U3. Persist assignments and expose versioned profile writes

**Requirements.** R1–R4, R6, R7, R9, R10. KTD2–KTD4, KTD6. Depends on U1.

**Files.** `src/UserPreference/{Domain,Application,Infrastructure,Interface}/`, the Session application port for owned-device lookup, `migrations/`, live capture inventory and schema declarations, `openapi.json` and `ui/web/src/shared/api-client/gen/`.

Extend the existing profile resource and implement assignment CRUD through a UserPreference application port. Retain existing collection, item, partial update and activation behavior. Use a forward migration without resetting local data. Add named unique constraints and owner-consistent foreign keys, indexes on referencing keys, UUID identities, JSONB where appropriate and timezone-aware instants. Use the schema listener for cross-context constraints where Doctrine metadata cannot express them. Preserve the 50-profile quota and 16,384 compact-JSON byte limit. Correct the reply/row timestamp discrepancy and concurrent reuse of revisions. Add the recovery operation as an optional idempotent profile create path. Resolve replay before quota/name checks, return a documented conflict for a different fingerprint, and preserve a completed/deleted outcome. Use the current profile-create lock for quota and name decisions. Export the actual OpenAPI responses and regenerate Orval bindings. [Database naming](../../docs-book/part-2-developer-guide/development/database-naming.md) · [Profile limits](../../src/UserPreference/Application/UserPreferenceLimits.php)

**Verify.** On disposable PostgreSQL, exercise fresh install and upgrade with old IDs, settings and ambiguous tokens. Use independent connections to commit two overlapping saves, including a partial metadata write. Check strictly increasing revisions, winning content and exact persisted update time. Exercise foreign-account reads and writes, duplicate assignments, default-profile protection, device forget, assignment deletion and profile deletion. Lose the recovery response after commit, retry at quota, replay after deletion and change the fingerprint. Confirm one profile at most, no partial receipt on rollback, and only owner-scoped live invalidations. Compare the generated contract and responses for AE7.

### U4. Reconcile saved profiles during playback

**Requirements.** R1, R7, R8. KTD4, KTD5. Depends on U2, U3.

**Files.** `ui/web/src/shared/live/provider.tsx`, `ui/web/src/features/settings/hooks/use-{audio-preferences,preference-bootstrap,preference-sync}.*`, EQ profile/processing stores, `ProfileSelector.tsx`, feature live-coverage declarations and `docs-book/part-2-developer-guide/architecture/live-updates.md`.

Register authoritative profile/assignment reads at authenticated app lifetime, including initial load, reconnect and visibility recovery. Replace the selector’s first-load default highlight with the actual applied selection. Use verified account ownership, selected profile ID and revision before applying. Keep a separately editable draft and the persisted baseline. Guard both inbound and outbound account preference sync during profile activation, draft audition, remote apply and assignment switches. Restore an unassigned chain from that account’s own working preference. Remove misleading success feedback for a transport failure: keep an explicit unsaved draft and offer retry. Treat server refusals as errors, including delete and activation. Preserve user-entered data through a retry and clear account-owned state on logout.

**Verify.** Mount the player without the EQ panel. An invalidation for its selected profile updates the graph exactly once. An unrelated profile, a late account-preference read, a delayed save from the earlier principal and stale pre-switch responses cannot change the active graph or enqueue another account save. Check rollback/history for unassigned playback, winning-time feedback and a surviving dirty draft after concurrent edits.

### U5. Bind and restore outputs

**Requirements.** R3–R6, R8, R10. KTD2, KTD3, KTD5. Depends on U3, U4.

**Files.** `ui/web/src/features/session/utils/device-id.ts`, EQ assignment UI beside `ProfileSelector.tsx`, authenticated playback reconciliation and `ui/web/src/features/player/services/audio-processor.ts`.

Resolve the account’s registered device public ID. Present that device’s outputs and account-wide assignments, with device and output labels together. Put browser permission requests behind a user gesture. Feature-detect output selection and routing on the active AudioContext, including sink changes and context replacement. A picker result alone does not prove audio is routed there. Fall back to a manually named output if identification or routing is unavailable. Do not guess from matching labels. Explicitly bind legacy tokens. Guard completion by account, device and output generation so a late permission or routing result cannot apply the previous selection. [Audio Output Devices API](https://www.w3.org/TR/audio-output/) · [AudioContext sink selection](https://developer.mozilla.org/en-US/docs/Web/API/AudioContext/setSinkId)

**Verify.** Cover return to a recognized output, rotated identifiers, identical labels on two installations, permission denied, unsupported API, unplug during playback, stale permission result, forgotten device and the two named outputs in AE2–AE3. Manual output selection changes the correction on the default audio route. A remote assignment listing cannot switch the local sink. Include keyboard navigation, focus after binding, and explicit status after routing failure.

### U6. Recover the browser’s unnamed settings

**Requirements.** R9, R10. KTD6. Depends on U1, U3, U4.

**Files.** EQ store persistence and hydration, authenticated preference bootstrap, the first-load recovery UI and profile-create client.

Read the two legacy local keys before hydration/default writes or account restoration can destroy evidence. Freeze the original bytes and a validated projection in one local transaction, using a singleton candidate for the installation. Read existing version envelopes, keep unavailable/invalid source data intact and distinguish an absent key from an explicitly saved default. Compare normalized settings with the signed-in account only after an authoritative read, including confirmed absence. A network failure leaves comparison pending. New account-scoped working state must not become another legacy candidate. Store an acceptance and operation ID for its intended account before submitting it. Coordinate duplicate tabs, retries, defer, explicit decline and account switches. If durable capture fails, keep the original keys intact and suppress their overwrite until recovery can proceed.

**Verify.** AE5 with two tabs and rapidly switched accounts, interrupted capture, failed upload, same-content account settings, absent account preference, unavailable storage, and account restore racing the offer. A lost success response is recoverable, deferral survives reload, and a new user never uploads another account’s accepted recovery operation.

### U7. Import and export profiles and corrections

**Requirements.** R2, R10–R12. KTD1, KTD7. Depends on U1–U4.

**Files.** New exchange parser/serializer and controls under `ui/web/src/features/equalizer/`, shared payload validation, profile-create client and fixtures.

Use a versioned Bånder document containing profile name, presentation metadata and complete settings. Omit account identities, sink bindings, assignments and server revisions. Imported names use normal create/name-conflict handling. For text, parse the file as data. Accept blank lines, comments, preamp in dB and supported ON/OFF peaking and shelf commands with Hz, gain and Q. Specify exact accepted aliases in the manual against the APO reference. Keep center-frequency shelf syntax distinct from corner-frequency/slope variants. Flag unimplemented syntax with line numbers before any mutation. Preserve numeric values and filter order through export. Label text export with the fields it carries. Use the whole-chain format for the remaining processing stages. Start a text import from neutral processing outside the correction.

**Verify.** Round-trip a complete Bånder document and a real AutoEq correction with PK, LSC and HSC. Test CRLF, disabled bands, signed decimals, labels with Unicode, malformed numbers, unknown schema versions, unsupported commands, file/parameter limits and name collisions. Reject an entire ambiguous file before writing. Compare the imported response on the actual graph with the source correction in AE6.

### U8. Qualify the signed-in flows and publish the client contract

**Requirements.** R1–R12, F1–F3, AE1–AE7. Depends on U1–U7.

**Files.** `ui/web/tests/e2e/{equalizer,audio-graph,live-updates}/`, `tests/Functional/Controller/`, `tests/Integration/`, developer API and audio testing guides, `ui/site/features/equalizer.php` where listener instructions change, and `ROADMAP.md`.

Exercise two independent signed-in installations and a third listening session, with distinct profile assignments and the receiving EQ panel closed. Observe applied revision and graph response before advancing the test. Include first-load recovery, reload, reconnect and two competing saves. Run a physical output switch with headphones and speakers on a capable browser and the manual path on a default-only browser. Record browser/OS, actual route, assigned output and observed restoration. Keep automated routing simulations and physical qualification separately identified. [Browser checkpoint guidance](../../docs/solutions/best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md)

**Verify.** AE1–AE7 pass with persisted server state, independent clients and measured audio where applicable. Document the difference between manual and recognized outputs and the supported text subset. Record physical acceptance as open if the team lacks the required hardware.

## Verification Contract

1. Run targeted PHP unit, functional and integration tests in the CI image. Start from `tests/Functional/Controller/EqDeviceProfileControllerTest.php` and `tests/Unit/UserPreference/Infrastructure/EqDeviceProfileAdapterTest.php`. Use `bash scripts/test-functional-container.sh <test-file>` for individual functional/integration files and `make phpstan PHPSTAN_OPTIONS="<affected PHP paths>"`. Serialize database concurrency and migration runs. Compare Doctrine mappings with the migrated catalog and verify live capture coverage. [Testing guide](../../docs-book/part-2-developer-guide/testing/README.md)
2. Export with `composer openapi`. Run `yarn --cwd ui/web generate`, typecheck and review the generated diff against the controller envelopes. Once expected changes are committed, run `yarn --cwd ui/web generate:check` and verify a repeat OpenAPI export is clean. Exercise a generated-client round trip and authorization failure.
3. Run `yarn --cwd ui/web test` with the affected equalizer, settings, player and live suites, then `yarn --cwd ui/web typecheck`, `yarn --cwd ui/web lint` and `yarn --cwd ui/web test:audio-graph`. Verify coefficient response on rendered samples independently of UI and telemetry.
4. Refresh the isolated preview with `make preview-up`. Run `E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless tests/e2e/equalizer tests/e2e/live-updates` with the new profile, recovery and assignment cases. Use disposable test accounts, isolated browser storage and local audio fixtures. [Browser testing](../../docs-book/part-2-developer-guide/testing/frontend-and-browser.md)
5. Treat U1–U3, U4–U7 and U8 as phase boundaries. Run `ce-simplify-code` and `make ci` at each boundary. Record the checked revision, suite counts, static gates and remaining equipment checks in the roadmap. Run `ce-code-review` before shipping and apply justified findings.

## Definition of Done

- Each unit has its local commit, targeted proof and roadmap checkpoint. All seven acceptance examples have observable results, including the physical restoration check.
- Existing profile identities, saved parameters, ambiguous output tokens, account preference history and local recovery candidates survive the tested upgrade. No user-data reset is required.
- The generated client and API description agree with actual responses. Default-only browsers can restore a manually identified output, and a remote save only affects sessions using the edited profile.
- Full gates pass in the project environment, verified review findings are addressed and abandoned implementation attempts are removed. Implementation and shipping remain separate from this plan review.

