---
title: One Sidebar Footer for the Web App and the Qt Client - Plan
type: feat
date: 2026-12-27
topic: one-sidebar-footer
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-plan-bootstrap
execution: code
---

# One Sidebar Footer for the Web App and the Qt Client - Plan

## Goal Capsule

- **Objective:** Someone who uses Bånder in the browser and as a desktop app finds the same short menu at the bottom of the sidebar in both, and still reaches everything that menu used to hold.
- **Means:** The footer holds Settings, Admin and the bell (KTD3). Party rooms and Downloads move into a section of the stored sidebar, which the server keeps as sent (KTD1, KTD2).
- **Product authority:** The owner, through four answers on 2026-12-27 (Key Decisions) and the choice to fix all 43 findings of the critique of the same day.
- **Execution profile:** Units land as local commits on `sidebar-menu`, cut from `master` at `a3455a795`. `master` fast-forwards to the verified result and is pushed to `origin` and `baander-github`. No pull requests.
- **Stop conditions:** A change would remove a capability or change the shape of an API answer: take the option that keeps it, and name it in the report.
- **Open blockers:** None.
- **Who finishes:** Agent sessions implement, verify, land and install the desktop client.

---

## Product Contract

### Summary

The footer of the sidebar becomes one row in both apps: Settings, Admin for administrators, and the bell at the right end. Party rooms and Downloads get a section of their own at the end of the navigation. The equalizer and TV mode move to the menus of the player and the window, and to Settings.

### Problem Frame

The Qt client pins six entries at the bottom of its sidebar and the web app up to five, in another order. Most of them are needed once a month or less. They mix a page of the account, a sound tool, places, another area and a switch of the whole window at one weight.

The web app changes the row while it is in use. The equalizer is there only with music, and Party rooms arrives about 0.3 s after the page. It has no standing link to administration but the last card of Settings, about 5,000 px down, and guests have no link to their party invitations.

Neither app lets a member shorten the row. A member who customizes the sidebar also loses the change in part: the server drops the sections it is sent and guesses them again from the item IDs (`src/UserPreference/Interface/Resource/SidebarConfigResource.php`, `inferSection`). An item added to Library comes back under Discover, and an emptied section is gone.

### Key Decisions

- **Settings, Admin and the bell in one row, in the same order in both apps, Admin for administrators only.** (session-settled: user-directed — chosen over a menu behind the account's name and over keeping today's entries in one order.) Governs R1 to R4.
- **Party rooms (both apps) and Downloads (Qt client) form a small section at the end of the navigation, for every media type, which customizing can hide.** (session-settled: user-directed — chosen over a menu of the account and over Settings.) Governs R5 to R9.
- **The equalizer opens from the player's output menu and from Settings. TV mode opens from the title bar's menu below "Toggle Full Screen" and from Settings; Ctrl+Shift+M stays.** (session-settled: user-directed — chosen over keeping them in the footer.) Governs R10 to R12.
- **All 43 findings are in scope, the small ones around the menu included.** (session-settled: user-directed — chosen over the four most serious findings alone.) Governs R13 to R20.

### Requirements

**The footer**

- R1. The footer shows Settings, then Admin for administrators, then the bell at the right end, in this order in both apps, for every media type.
- R2. It takes one row and never changes after the account is known. It has no separators and no icons beside words.
- R3. The entry of the current page is filled, as in the navigation. A screen reader hears a link and which one is the current page.
- R4. The bell is at the bottom in both apps and opens its pane above itself. It is called "Notifications" at zero and "1 unread notification" at one. The name also shows as a tooltip, on hover and on keyboard focus. The count does not cover the bell.

**The section "Yours"**

- R5. The default sidebar of each media type ends with a section "Yours" with Party rooms and Downloads. It stands after the TV libraries and before the items played last.
- R6. The web app does not show Downloads, because it has no downloads of its own. It says so in the editor, and it never drops the entry on saving.
- R7. A guest sees "Party invitations" in place of "Party rooms". Everyone else always sees Party rooms; the page says why somebody may not host, and it links to the invitations.
- R8. A member who removes an entry or empties the section keeps that choice, in both apps and after signing in again.
- R9. A saved sidebar keeps its sections and the place of each item. Sidebars saved before the change get the section "Yours" once.

**The equalizer and TV mode**

- R10. The output menu of the music player has an entry "Equalizer" in both apps. The page is called "Equalizer".
- R11. "Switch to TV Mode" stands below "Toggle Full Screen" in the title bar's menu and in macOS's View menu, and in the section "Desktop app" of Settings.
- R12. The first switch to TV mode asks once, and says that the app stays in it and how to come back.

**Around the menu**

- R13. "Customize sidebar" is in a section "Sidebar" of Settings in both apps, and offers the media type as a choice. The web app shows it in the shared dialog, which holds the focus and closes with Escape. The separate band at the bottom of the web sidebar is gone.
- R14. Links of the web footer are at least 34 px high, and 44 px on a phone. They have the app's focus ring.
- R15. On a phone with the navigation closed, Settings, Admin and the bell stay within reach as icons. The button that opens the navigation says whether it is open.
- R16. The icon rail of the Qt client shows Settings, Admin and the bell and folds nothing. Its labels show on keyboard focus too.
- R17. Ctrl+comma (Cmd+comma on a Mac) opens Settings in the web app, and the list of shortcuts says so.
- R18. "Back to app" in the web administration returns to the media type that was left.
- R19. `/downloads` in a browser says that downloads are in the desktop app.
- R20. The parts of the web sidebar have names for a screen reader, and the administration card of Settings has a heading.

### Acceptance Examples

- AE1. **Covers R1, R2.** An administrator signs in and moves through music, films and series. The footer reads Settings, Admin, bell all the time and nothing in it moves.
- AE2. **Covers R8, R9.** A member removes both entries of "Yours" in the web app and saves. The Qt client shows no section "Yours" for that media type after its next start.
- AE3. **Covers R9.** A member adds an item to Library and saves. It is in Library after a reload.
- AE4. **Covers R7.** A guest opens the sidebar and goes to the party invitations with one click.
- AE5. **Covers R12.** Somebody chooses "Switch to TV Mode" for the first time, reads how to come back and goes on. The second time, the app switches at once.

### Scope Boundaries

- The admin area keeps its own navigation, except for R18.
- TV mode itself and the Android app do not change. The Android app has one account entry and does not read the stored sidebar.
- Whether the web app gets downloads of its own stays open (`ROADMAP.md`, "Web download pages").

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The server stores the sections as sent.** `user_sidebar_configs.items` becomes `sections`, a list of `{id, label, type, items}`. The answer keeps its shape and stops guessing. Without this, R8 cannot hold: an emptied section and a sidebar from before the change look the same. The migration converts saved rows with the mapping from item to section that the resource uses today, and appends "Yours" (R9). Items of one section that stood apart become one section, because both editors find a section by its ID. A saved row without items stays empty, which means the default sidebar in both apps. A rule in each client that adds a missing section would have needed no migration, but it could not tell "hidden" from "not known".
- KTD2. **"Yours" is an ordinary section with the ID `<media>-yours`**, and its items are `<media>-parties` (`/party/rooms`) and `<media>-downloads` (`/downloads`). The server's defaults, the client core's (`defaultSidebar`) and the web app's fallbacks (`schemas/*-sidebar.ts`) all have it.
- KTD3. **What is shown can differ from what is stored.** For a guest, the entry of `/party/rooms` is shown as "Party invitations" with `/party/invitations`. The editors work on the stored sections. In the client core, the action `sidebar.shown` turns sections into what the navigation shows, for a guest or not and with the member's TV libraries; the web app has the same rule in one function beside its schemas. The footer's links come from the client core too (`sidebar.pinned`, with or without Admin), so that a second client gets the same list (`.agents/rules/client-core.md`). Both answer at once from what they are given, so nothing is stale after a sign-in.
- KTD4. **The Qt rail loses its "More" menu instead of getting a smaller one.** With the bell in the footer, the rail's header is 34 px lower. Three icons take 102 px where the fold took 44, so an administrator's low rail has about 24 px less navigation than today, and nothing is hidden behind a menu. A low rail still drops the logo.
- KTD5. **The order is written once and tested in each app.** `ui/DESIGN.md` gets the table of what stands where; a test of the core and one of each app check labels and order against it.
- KTD6. **Each app's names for icons are understood by the other.** The core's defaults say `albums` or `artists`, for which the web app has no icon, so a sidebar saved in the Qt client shows discs in the browser. The web app's map gets the core's names, without offering them twice in the editor.

### Assumptions

- "Yours" is the section's label: rooms the member owns, downloads the member keeps.
- The first switch to TV mode asks in a dialog of the desktop shell. Going on is stored on the device beside the UI mode. Cancel stores nothing, so the next use asks again.
- The equalizer's entry is in the music player's menu only. The film player's menu would take the viewer out of the film.

### Sequencing

U1 (server) and U2 (core) come first, because both apps read them. U3 (web) and U4 (Qt) then run at the same time in different directories. U5 (documents) closes the work.

---

## Implementation Units

### U1. The server keeps the sections of a sidebar

- **Goal:** A saved sidebar comes back with the sections, labels and items it was saved with.
- **Requirements:** R5, R8, R9; KTD1, KTD2.
- **Files:** `src/Shared/Infrastructure/Doctrine/MemberInputBoundViolation.php`, `src/UserPreference/README.md`, `docs-book/part-2-developer-guide/architecture/context-map.md`, `tests/Fixtures/LiveUpdates/capture-sources.json`, `tests/Integration/InitialSchemaMigrationTest.php`; `src/UserPreference/Domain/Model/SidebarSection.php` (new), `SidebarConfig.php`, `SidebarConfigState.php`; `src/UserPreference/Infrastructure/SidebarConfigAdapter.php`, `Infrastructure/Doctrine/Entity/SidebarConfigEntity.php`, `Infrastructure/Doctrine/Repository/SidebarConfigDoctrineRepository.php`; `src/UserPreference/Interface/Resource/SidebarConfigResource.php`, `Interface/Request/UpdateSidebarSectionsRequest.php`; `migrations/Version20261227*.php` (new); `docs-book/part-2-developer-guide/contexts/user-preference.md`. Tests: `tests/Functional/Controller/SidebarConfigControllerTest.php`, `tests/Unit/UserPreference/Domain/Model/SidebarConfig*Test.php`, `tests/Integration/SidebarSectionsMigrationTest.php` (new), `tests/Integration/MemberInputBoundSchemaTest.php`, `tests/Integration/PreferenceOwnershipPersistenceTest.php`.
- **Approach:** Drop the three `query_capture_*` triggers, rename the column and its size constraint, convert the rows in SQL, and create the triggers again with the new column name: their arguments hold the names as text, so a save would fail otherwise. `down` does the same in reverse. The defaults become sections in the adapter. The request also checks that a section's `id`, `label` and `type` are strings where they are sent. They stay optional: a section without them gets the ID `<media>-section-<position>`, an empty label and the type `navigation`. The transaction writes one row of one table, as before.
- **Test Scenarios:**
  - An item with an ID of its own that is saved in Library is read back in Library (AE3).
  - An emptied section is read back empty, with its label.
  - Two sections in another order are read back in that order.
  - The defaults of each of the six media types end with "Yours".
  - A section whose `id` is a list is refused with 422 and nothing is stored.
  - A section with items alone is accepted and read back with an ID and the type `navigation`.
  - A sidebar saved twice is read back with the second content.
  - The migration groups a saved row by the sections of its items, gives each section once, appends "Yours" and leaves a row without items empty. The triggers name the new column. `down` gives back the flat items.
- **Verification:** the focused suites, `make phpstan` on the changed paths, `composer check:imports`, `SidebarConfigIndexPersistenceTest`, `CaptureCoverageTest`, `CommittedCaptureTest`, and an unchanged `openapi.json` apart from what the request's description needs.

### U2. The client core lists "Yours", what a guest sees, and the footer

- **Goal:** The rules of KTD2 and KTD3 for every native client.
- **Requirements:** R1, R5, R7; KTD2, KTD3, KTD5.
- **Dependencies:** none; the names follow U1.
- **Files:** `packages/baander-client-core/include/baander/client/settings/sidebar.h`, `src/settings/sidebar.cpp`, `src/app/settings_names.cpp`, `tests/settings/sidebar_test.cpp`, `tests/app/settings_names_test.cpp`; `packages/baander-client-core/README.md` (the list of names) and `ui/qt/tests/preview/tst_preview_names.cpp`.
- **Approach:** `defaultSidebar` ends with the new section. `sidebar.shown` maps the sections for a guest and puts the TV libraries before "Yours". `sidebar.pinned` answers the links of the footer, with or without Admin.
- **Test Scenarios:** defaults of each media type; what a guest and a member are shown of default and saved sections; the place of the TV libraries; an emptied "Yours" stays empty; the footer of a member and of an administrator, in order.
- **Verification:** core build with ctest, `check-includes.mjs`, `check-api-routes.mjs`.

### U3. The web app

- **Goal:** R1 to R10, R13 to R15 and R17 to R20 in `ui/web`.
- **Dependencies:** U1 for the stored sections.
- **Files:** `ui/web/src/features/layout/components/` (`Sidebar.tsx`, `SidebarPinnedFooter.tsx`, `SidebarContent.tsx`, `SidebarSection.tsx`, `SidebarEditor.tsx`), `schemas/`, `hooks/use-sidebar-config.ts`; `features/notification/components/NotificationBell.tsx`; `features/session/components/PlaybackDestinationSelector.tsx`; `features/equalizer/pages/EqualizerPage.tsx`; `features/party/pages/PartyRoomsPage.tsx`; `features/settings/pages/SettingsPage.tsx` and a new sidebar section; `features/downloads/pages/DownloadsPage.tsx`; `features/admin/components/layout/AdminSidebar.tsx`; `shared/lib/shortcut-definitions.ts`, `shared/hooks/use-keyboard-shortcuts.ts`; the texts in `shared/i18n/locales`; `features/layout/live-coverage.ts`. Tests beside each, `ui/web/tests/features/layout/`, and the browser suites that use the old names or the old footer: `ui/web/tests/e2e/fixtures.ts`, `layout/layout.spec.ts`, `live-updates/capacity-fixtures.ts`, `live-updates/capacity-observers.ts`, `live-updates/capacity.spec.ts`, `live-updates/recovery.spec.ts`, `playback-destinations/sidebar-notifications.spec.ts`, `playback-destinations/narrow-playing-panel.spec.ts`, `styling/forms-admin.spec.ts`, `styling/well-handoff.spec.ts`.
- **Approach:** Build the new places first, then the footer. The footer is a named `nav` with rows that share the style of `SidebarSection.tsx`. Below 768 px with the navigation closed, the same entries are icon buttons under each other. The editor uses the shared `Dialog` and `Select`; changing the media type there does not change the page. A media type with unsaved edits asks before it is left. The hook that reads the sections takes the media type and says whether the server's sections were read; the sidebar and the dialog share one reader per media type. The dialog shows the skeleton until then and an error with "Try again" when the read fails, and never offers the fallback sections for editing. The bell shows its count beside itself, and a dot where only icons fit.
- **Test Scenarios:**
  - Labels and order of the footer for a member and an administrator, in each media type (AE1).
  - The footer is the same before and after the user settings are read, and when that read fails.
  - `aria-current` on Settings at `/settings`, and on Admin nowhere else.
  - "Yours": Party rooms for a member without the hosting permission; Party invitations for a guest (AE4); no Downloads; no heading when nothing is left to show; before the recent items and after the TV libraries.
  - Saving in the editor keeps the Downloads entry; an emptied section stays empty (AE2); Escape closes the dialog and gives the focus back; another media type loads its own sections; a failed read of it offers "Try again" and nothing can be saved.
  - Bell names at 0, 1, 12 and 120, also as the tooltip.
  - Ctrl+comma opens Settings, and not from a text field.
  - "Back to app" after films goes to films.
  - `/downloads` without the desktop bridge explains itself.
- **Verification:** `yarn typecheck`, `yarn lint`, `yarn test`, `yarn build`; the browser suites for layout, notifications, forms-admin and well-handoff against the preview; pictures at 1440x900 and 390x844 for a member, an administrator and a guest.

### U4. The Qt client

- **Goal:** R1 to R5, R7, R8, R10 to R12 and R16 in `ui/qt`.
- **Dependencies:** U2.
- **Files:** `ui/qt/qml/desktop/shell/DesktopSidebar.qml`, `DesktopSidebarModel.qml`, `DesktopShell.qml`, `DesktopNowPlayingBar.qml`; `ui/qt/qml/desktop/components/DesktopButton.qml`, `DesktopPlaybackDestinationMenu.qml`; `ui/qt/qml/desktop/screens/settings/DesktopNotificationsPanel.qml`, `SettingsDesktopAppSection.qml`, `SettingsSidebarEditor.qml`, `SettingsSidebarSchemas.qml`; `ui/qt/src/platform/application_menu.*`, `ui/qt/src/app/ui_mode_store.*`, `Main.qml`. Tests: `tst_desktop_shell_controls.qml`, `tst_desktop_shell.qml`, `tst_desktop_root.qml`, `tst_desktop_settings_notifications.qml`, `tst_desktop_integration.cpp`, `tst_ui_mode_store.cpp`.
- **Approach:** The new places first, then the footer. The footer is a row with the bell at the right end, and a column in the rail. The admin area keeps "Back to app" with the bell. The pane opens above the bell. Navigation and footer entries tell assistive technology that they are links and which one is current. The words of the footer are as wide as their text; the minimum width of `DesktopButton` does not apply there. `DesktopSidebarModel` gives the core what the signed-in account is each time, also for the default sections. The menu's TV entry is enabled under the same condition as Settings. The first switch asks in a `DesktopDialog`; the title bar, Settings and the key share one function.
- **Test Scenarios:**
  - Labels and order for a member and an administrator, open and as a rail; one row at 800x480; nothing folded in a low rail and no logo there.
  - Party rooms and Downloads in "Yours" for each media type, after the TV libraries; Party invitations for a guest, also while the read is under way and when it fails; hidden when the saved section is empty.
  - The bell at the bottom in the open sidebar, the rail and the admin area; the pane lies inside the window above it at 800x480; the focus returns to the bell; names at 0, 1 and 12.
  - A rail label shows on keyboard focus and hides when the focus moves on.
  - "Equalizer" in the music player's output menu goes to `/equalizer`; the film player's menu has none.
  - "Switch to TV Mode" stands below "Toggle Full Screen", disabled while signed out; the first use asks; "Cancel" stays and the next use asks again; after going on, the next use switches at once (AE5).
- **Verification:** the complete Qt suite, the source checks `ui/qt/scripts/check-*.mjs`; pictures of the open sidebar, the rail, the low rail and 800x480.

### U5. Documents

- **Goal:** The rule is written down, and nothing describes the old footer.
- **Requirements:** KTD5, R1, R5, R10, R11.
- **Dependencies:** U1 to U4.
- **Files:** `ui/DESIGN.md` (a section "Sidebar footer" with the table, "Notification pane", "Window size"), `ui/ICON-GUIDE.md` (icons for Settings, Equalizer, Party, Admin, TV mode, Downloads and Customize), `ui/qt/README.md`, `docs-book/part-1-operator-guide/media/watch-parties.md`, `ui/site/features/equalizer.php` and `ui/site/scripts/capture/scenes/equalizer.mjs` (the way to the equalizer), `ROADMAP.md` (the web download pages, if narrowed); this plan is removed.
- **Test expectation:** none -- documents only.
- **Verification:** `prose-fix` on the changed text; a search for "sidebar footer", "bottom of the sidebar", "Customize" and "More" in the documents and in `ui/site` finds nothing that is out of date. The website's pictures show the old footer until they are taken again; the report says so.

---

## Verification Contract

| Gate | Command | Proves |
|---|---|---|
| Server, focused | the suites of U1 in the CI image | sections kept, migration, bounds |
| Server, complete | one complete backend run | inventories of columns, messages and schemas in other contexts |
| Static | `make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'`, `composer check:imports` | house rules |
| Core | build and ctest of `packages/baander-client-core`, `check-includes.mjs`, `check-api-routes.mjs` | U2 |
| Web | `yarn typecheck`, `yarn lint`, `yarn test`, `yarn build` in `ui/web` | U3 |
| Qt | the complete Qt suite, `ui/qt/scripts/check-*.mjs` | U4 |
| By eye | pictures of both apps against the same server, for a member, an administrator and a guest | R1 to R7, R14 to R16 |
| Review | an independent review of the whole diff | defects the tests miss |

## Definition of Done

- Every requirement holds in the app it names, and the gates above passed on the landed commit.
- Each of the 43 findings of the critique is fixed or answered by a decision in this plan.
- `master` is on both remotes, the desktop client is built from it and installed, and `make dev-status` shows its revision.
- This plan is removed by the commit that lands the last unit.
