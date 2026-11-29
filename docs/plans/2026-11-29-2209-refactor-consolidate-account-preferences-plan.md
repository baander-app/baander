---
title: Consolidate Account Preferences - Plan
type: refactor
date: 2026-11-29
topic: consolidate-account-preferences
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Consolidate Account Preferences - Plan

## Goal Capsule

- **Objective.** Give Baander developers one persistence path for account-wide appearance and versioned preferences while preserving what users can save, retrieve, and restore.
- **Means.** Register theme mood, accent color, player, audio, and layout in the existing user settings framework.
- **Product authority.** The Product Contract below governs this work.
- **Execution.** Complete the three units on one local branch.
- **Open blockers.** None.

## Product Contract

### Summary

Move five account-wide preferences to the shared user settings store. Theme mood and accent color are individual choices. Player, audio, and layout each retain a structured value with a revision history.

### Problem Frame

Each preference has a dedicated entity and table. Audio, player, and layout also maintain history in a common table. The existing user settings store accepts scalar values and uses last-write-wins, so it cannot carry the same save and rollback behavior today. [UserPreference context guide](../../docs-book/part-2-developer-guide/contexts/user-preference.md#moving-preferences-onto-user-settings), [versioned writer](../../src/UserPreference/Infrastructure/Doctrine/VersionedPreferencesWriter.php), [user setting repository](../../src/UserPreference/Infrastructure/Doctrine/UserSettingRepository.php).

### Key Decisions

- **Include versioned preferences when the shared store supports their full behavior.** (session-settled: user-directed — chosen over scalar-only consolidation: player, audio, and layout belong in the consolidation when users can keep their current save and restore behavior.) Governs R4, R5, R6, R7.

### Requirements

**Shared storage and appearance**

- R1. Store all five preferences through user-scoped `SettingDefinition` entries and retire each dedicated persistence stack after its data and behavior are verified.
- R2. Theme mood accepts `dark`, `warm`, `cool`, and `balanced`, with `dark` as the default. [Theme mood request](../../src/UserPreference/Interface/Request/UpdateThemeMoodRequest.php), [theme mood adapter](../../src/UserPreference/Infrastructure/ThemeMoodAdapter.php).
- R3. Accent color accepts a nonblank string of up to 32 characters and defaults to `violet`. [Accent color request](../../src/UserPreference/Interface/Request/UpdateAccentColorRequest.php), [accent color adapter](../../src/UserPreference/Infrastructure/AccentColorAdapter.php).

**Versioned preferences**

- R4. Each of player, audio, and layout stores its validated payload as one per-user value, with its own revision sequence and existing absent-state behavior.
- R5. Saving a versioned preference checks its expected revision and reports the current revision on conflict, including when two clients attempt the first save. [Preference writer contract](../../src/UserPreference/Application/Port/PreferenceWriterPortInterface.php), [player preferences API](../../src/UserPreference/Interface/Controller/PlayerPreferencesController.php).
- R6. A successful save records the new value and its history entry together. [Versioned writer](../../src/UserPreference/Infrastructure/Doctrine/VersionedPreferencesWriter.php).
- R7. Rollback restores a historical payload as a new revision in that preference's history. [Player preferences adapter](../../src/UserPreference/Infrastructure/PlayerPreferencesAdapter.php).

```mermaid
flowchart TB
  Appearance[Theme mood and accent color] --> Settings[User settings]
  Groups[Player, audio, and layout payloads] --> Settings
  Settings -->|Accepted versioned save| History[Preference history]
  History -->|Restore a prior payload| Settings
```

**Data and access**

- R8. Carry forward local users' saved choices, current versions, and available history when upgrading.
- R9. Apply each preference's existing access rules across user, admin, and console entry points. The generic admin settings flow currently lists registered user settings and allows a super admin to change them, so the new definitions need an explicit access boundary. [User settings reader](../../src/UserPreference/Application/Service/UserSettingsReader.php), [admin user settings controller](../../src/Auth/Interface/Controller/AdminUserSettingsController.php).
- R10. Preserve the existing request, response, and error contracts consumed by preference clients.

### Acceptance Examples

- AE1. **Covers R2, R3, R8.** A new account sees `dark` and `violet`. A migrated account keeps its saved mood and a valid accent string outside the web palette.
- AE2. **Covers R4, R5, R6.** When two clients submit a first save for the same preference group, one saves revision 1 and the other receives a conflict reporting revision 1. History has one entry, and another group has its own revision sequence.
- AE3. **Covers R6, R7, R8, R10.** An account with current revision 4 after an upgrade can restore revision 2 through the existing rollback API. The saved payload matches revision 2 and appears in history as revision 5.
- AE4. **Covers R9, R10.** A signed-in user can use the existing endpoints for their own preference. A super admin using the generic settings tools gains no access to another user's newly registered preference.

### Scope Boundaries

- Account-wide appearance and the three versioned preference groups are the scope of the consolidation. Sidebar configurations, EQ profiles and assignments, series subtitle overrides, and notification delivery preferences belong to separate work. [UserPreference context guide](../../docs-book/part-2-developer-guide/contexts/user-preference.md#moving-preferences-onto-user-settings), [series subtitle preference mapping](../../src/UserPreference/Infrastructure/Doctrine/Entity/SeriesSubtitlePreferenceEntity.php), [notification preference mapping](../../src/Notification/Infrastructure/Doctrine/Entity/NotificationPreferenceEntity.php).

## Planning Contract

### Key Technical Decisions

- **KTD1. Declare five feature-managed settings.** Use `preferences.theme_mood` and `preferences.accent_color` for scalar choices and `preferences.audio`, `preferences.player`, and `preferences.layout` for versioned documents. Restrict document definitions to feature-managed user scope. Dedicated entry points retain their controllers, DTO validation, authorization, and response shapes. Filter feature-managed definitions at generic user settings reads and writes and at generic definition discovery. This keeps generic tooling from bypassing the dedicated rules. Governs R1–R5, R9, R10. [Registry](../../src/Shared/Application/Service/SettingDefinitionRegistry.php), [user settings controller](../../src/UserPreference/Interface/Controller/UserSettingsController.php), [admin user settings](../../src/Auth/Application/Service/AdminUserSettings.php).
- **KTD2. Use the existing settings key and history discriminator.** Add a nullable version to `user_settings`. A scalar requires a null version and a versioned payload requires a positive version. Accept JSON objects and arrays for versioned rows because valid empty objects currently encode as an empty PHP array. Use the `(user_id, key)` primary key for the compare-and-swap and keep `audio`, `player`, and `layout` as history discriminators. Governs R4–R8. [Preference request decoding](../../src/UserPreference/Interface/Request/PreferenceRequestBody.php), [versioned writer](../../src/UserPreference/Infrastructure/Doctrine/VersionedPreferencesWriter.php), [history mapping](../../src/UserPreference/Infrastructure/Doctrine/Entity/PreferenceHistoryEntity.php).
- **KTD3. Cut over in a transactional forward migration.** Lock the old and new stores with the project’s bounded lock timeout, copy the original values, revisions, and update times, and remove the five old tables in the same transaction. Keep `preference_history` and its account cascade. Preserve existing user settings rows and leave unexpected key collisions visible as a migration failure. Replace the consolidated table's capture triggers so version-only changes still invalidate the existing private `preferences` family. Governs R1, R6, R8, R10. [Capture trigger migration](../../migrations/Version20261030210000.php), [account cascade declarations](../../src/UserPreference/Infrastructure/Doctrine/UserPreferenceForeignKeys.php).

### Implementation Constraints

- Use DBAL for the conditional write, atomic history append, and fresh reads. The conditional insert and update must detect a concurrent first or later save in one statement. Generic scalar storage operations must leave versioned rows intact.
- Preserve the request validation and error mapping at each dedicated API. Missing rollback targets currently return 500 and have an explicit functional test. Correcting that response is separate contract work subject to approval. [Audio rollback contract test](../../tests/Functional/Controller/AudioPreferencesControllerTest.php).
- Run the migration against disposable databases. Apply the coordinated schema and application cutover through the normal local maintenance lifecycle.

## Implementation Units

### U1. Register feature-managed preferences

- **Goal.** Define all five settings and preserve generic settings access.
- **Requirements.** R1, R2, R3, R4, R9.
- **Files.** Shared setting definition and parser, UserPreference settings provider and generic reader/controller, Shared definition discovery, and relevant tests.
- **Approach.** Add internal definition metadata and a document value type without a scalar default. Share appearance defaults and validation limits with the dedicated request DTOs. Filter generic list and key lookup paths, including admin commands through the user settings contract and both definition discovery surfaces.
- **Test scenarios.** Five registered internal keys have proper scope and type. Generic lists omit them and generic read, set, and reset reject them. Existing public settings still work. Accept a valid arbitrary accent, including multibyte text at the limit.
- **Verification.** Run Shared settings and UserPreference unit tests plus the generic user, admin, and system settings controller suites.

### U2. Move current state and preserve revision behavior

- **Goal.** Backfill local data and serve every dedicated endpoint from `user_settings`.
- **Requirements.** R1–R10.
- **Depends on U1.**
- **Files.** Forward migration, user setting mapping and repository, versioned store port, appearance and versioned preference adapters, old persistence mappings and wiring, live-update capture inventory, and persistence tests.
- **Approach.** Retarget the existing compare-and-swap SQL and history insert to the settings store. Share snapshot, save, history, and rollback logic across the three existing port bindings. Preserve the dedicated routes and the access check implemented by their controllers. Replace old cascade declarations and retire the five persistence stacks once source and coverage confirm the cutover. Record old capture sources as historically present, with the consolidated source handling current notifications.
- **Test scenarios.** Migrate all five saved values, an empty structured payload, preexisting scalar values, and history. Race two first writes and two later writes. Force a history write to fail and check rollback and retry. Verify historical rollback and owner deletion. Check that a stale update produces no live capture and a same-payload revision increment captures only the owner.
- **Verification.** Run `UserSettingRepositoryTest`, `VersionedPreferencesWriterTest`, `PreferenceOwnershipPersistenceTest`, `CommittedCaptureTest`, the forward migration test, and all five dedicated controller suites.

### U3. Record and verify the cutover

- **Goal.** Match the context guide and roadmap to the delivered behavior.
- **Requirements.** R1, R8, R9, R10.
- **Depends on U2.**
- **Files.** `ROADMAP.md`, UserPreference context and source guides, relevant settings documentation.
- **Approach.** Describe which preferences use the store, how revisioned writes differ from scalar writes, and which entry points manage each setting. Record measured verification in the roadmap.
- **Test scenarios.** All changed documentation describes the registered scope, dedicated endpoints, history contract, and migration state evidenced by source and gates.
- **Verification.** Check links, review prose against the implementation, and run the applicable repository gates below.

## Verification Contract

- Run the repository's backend container runners for the affected unit, integration, and functional suites. [Backend verification commands](../../docs-book/part-2-developer-guide/testing/README.md).
- Validate the migrated schema against the Doctrine mappings and run PHPStan, Deptrac, and container validation against the changed backend path.
- Verify fresh installation and upgrade against the CI PostgreSQL image. Check owner cascades and user-scoped capture against the migrated schema.
- Run `git diff --check`, inspect the generated API contract for unintended changes if regenerated, and verify that repository wiring contains no bindings to the retired entities and repositories.

## Definition of Done

- The five settings use the shared store, and the superseded persistence paths have been removed.
- Existing dedicated access, request and response behavior, local choices, and revision history satisfy R1–R10 and AE1–AE4.
- Migration, concurrency, live capture, and functional checks pass. The roadmap links delivered scope to the recorded gates.
- Each implementation unit lands in a local commit on the plan branch. Local verification and review finish here.
