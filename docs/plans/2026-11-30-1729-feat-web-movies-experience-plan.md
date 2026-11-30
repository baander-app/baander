---
title: Movies in Baander Web - Plan
type: feat
date: 2026-11-30
topic: web-movies-experience
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Movies in Baander Web - Plan

## Goal Capsule

- **Objective.** Members can choose what to watch from their movie library, find a particular title, and save movies into collections they can return to.
- **Product authority.** The requirements cover the Movies area of Baander Web, the movie results in shared search, and the member and catalog behavior those views require.
- **Open blockers.** None.
- **Means.** Extend the scoped movie catalog and shared web shell. Store personal collections as owned Catalog aggregates (KTD1–KTD6).
- **Execution.** Implement on one local feature branch. The lead integrates and verifies the units and records the acceptance checkpoint.
- **Stop conditions.** Preserve the Product Contract and existing member playback behavior. Resolve a material conflict before changing either contract.

---

## Product Contract

### Summary

Movies Home will feature a movie and offer discovery rows. Browse will open All Movies, with a poster grid and filters. Movie pages, search results, franchise pages, and personal movie collections will link members back to movies they can watch and act on.

### Problem Frame

Movies Home shows viewing activity, so a member with no viewing history has little to explore there. Browse already has a poster grid and list, but its sort control does not change the catalog request. Search queries music even when the scope label says Movies. Several movie sidebar links match the individual movie route instead of opening their own destinations. [Movies Home](../../ui/web/src/features/movies/pages/MoviesHomePage.tsx) · [Browse](../../ui/web/src/features/catalog/pages/MoviesBrowsePage.tsx) · [Search page](../../ui/web/src/features/catalog/pages/SearchPage.tsx) · [Search results](../../ui/web/src/features/catalog/components/SearchResults.tsx) · [Sidebar](../../ui/web/src/features/layout/schemas/movies-sidebar.ts) · [Routes](../../ui/web/src/features/layout/routes.tsx)

### Key Decisions

- **Featured Home and All Movies through Browse.** Home supports picking a film and Browse supports exploring the whole library. Governs R1, R2, R4, R5. (session-settled: user-directed — chosen over opening Home on the catalog grid: members have a discovery landing page and a direct route to the grid.)
- **Franchises and personal movie collections.** Franchise metadata connects related films. Named collections let members group films for their own purposes. Governs R12–R16. (session-settled: user-directed — chosen over franchise-only and a single personal Watchlist: members can explore franchises and create several named groups.)
- **Private personal movie collections.** Each collection belongs to one member, whose library access determines what appears in it. Governs R13, R20.
- **Movie actions at the point of browsing.** The same controls are available from right-click and More, following the existing video menu pattern. Governs R9, R10. [Video action menu](../../ui/web/src/features/catalog/components/VideoActionMenu.tsx)

### Requirements

**Movies Home and All Movies**

- R1. Movies Home features one accessible, playable movie with its artwork, title, key metadata, and a route to its detail page. If no playable movie has suitable artwork, the rest of Home remains usable without a feature.
- R2. Home offers Continue Watching and Recently Added, plus discovery rows for genres and collections that have content. Members can browse the genre or collection from its row.
- R3. Continue Watching and Recently Watched use the member's existing viewing history and retain its resume and watched behavior.
- R4. Browse opens All Movies, with a poster grid by default and a list view available.
- R5. In All Movies, members can search by title and combine genre, release year, and watched-state filters. Sorting by title, release year, or rating applies to the full set of matching movies.
- R6. Returning from a movie detail restores the originating browse or search view, including its filters, query, scroll position, and selection.

**Search and movie details**

- R7. The shared search in Movies scope finds accessible movie titles, People with accessible movie credits, franchises, and the member's own personal movie collections. The scope label describes the results shown.
- R8. Movie detail offers playback and shows the synopsis, credits, genres, franchise, extras, and version information supported by the movie's data. Members can follow the available credits, genres, and franchise links.

**Movie actions and favorites**

- R9. Movie cards and rows throughout Movies expose a right-click menu and a visible More button that offers the same actions through keyboard and touch.
- R10. Movie actions include Play or Resume when available, opening details, changing watched status, favoriting or unfavoriting, and adding to a personal movie collection. The menu also offers removal in the context of a personal movie collection.
- R11. Favorites lists the member's favorited movies and reflects changes made from movie cards and details.

**Franchises and personal movie collections**

- R12. Collections lets members browse franchises derived from movie metadata and reach a franchise from a movie's detail page. Franchise detail lists accessible movies in release order.
- R13. A member can create, rename, and delete their own personal movie collections. Deleting a collection removes the grouping and leaves its movies in the library.
- R14. A member can add a movie to more than one personal movie collection, with one entry for that movie in each collection.
- R15. A member can remove a movie from a personal movie collection and reorder its movies.
- R16. Collections identifies franchises and personal movie collections distinctly, and each opens its own detail view.

**Navigation, access, and resilience**

- R17. Members can choose a genre and open All Movies with that genre selected. People and Directors link to existing person and credit browsing.
- R18. Recently Watched shows the member's movie history with links to the corresponding titles.
- R19. Each destination offered in the Movies navigation opens a working movie feature.
- R20. Library access governs titles, artwork, counts, search results, viewing activity, and collection membership shown in the web UI. Personal movie collections are readable and editable only by their owner.
- R21. Movies supports desktop and narrow touch layouts and keyboard navigation within the shared [Baander design language](../../ui/DESIGN.md).
- R22. Movie views distinguish loading, errors with retry, an empty library, and a query with no matches. Movies with missing artwork or optional metadata remain discoverable and usable.

### Acceptance Examples

- AE1. **Discover without viewing history. Covers R1–R4, R22.** A new member with movies and no viewing history can open a featured movie or a Recently Added title. Browse opens All Movies. In a library without suitable artwork, they can still identify and open movies.
- AE2. **Return to filtered results. Covers R4–R7, R17.** A member opens a genre, applies a year and watched filter, sorts by release year, and opens a movie several screens down. Back returns to the same movie in the same view. The sort order holds across all matching results.
- AE3. **Search in Movies. Covers R7, R20, R22.** Searching the same term in Movies scope can return a matching movie, credited Person, franchise, and personal movie collection. The response omits movies beyond the member's library access and other members' collections. An unmatched query displays a no-results state.
- AE4. **Use a movie menu. Covers R8–R11, R21.** From a Browse poster a member right-clicks to favorite a movie and save it to a collection. They can do the same via More using keyboard or touch. Favorites and the collection show the movie, and the movie's available playback and watched actions still work.
- AE5. **Explore both kinds of collection. Covers R12–R16, R20.** A member follows a movie into its franchise and sees only accessible titles in release order. They create Friday Picks, add two titles, reorder them, and reload to see the saved order. Removing a title affects only Friday Picks. Deleting Friday Picks leaves both movies available in the library.
- AE6. **Resume an existing movie. Covers R3, R8, R18.** A returning member resumes a movie from Home or its detail page at the saved position. After finishing it, the member can reach the title from Recently Watched.

### Scope Boundaries

- Personalized recommendations and shared or collaborative collections are separate product work.
- Player behavior, ingestion, and metadata-provider lookup are covered by their existing product contracts. Movies discovery uses titles in the member's library.
- The delivery surface is Baander Web.

### Sources / Research

- The movie list reads a search query and applies library scope. Movie resources already carry the provider collection ID and name. [Movie list](../../src/Catalog/Interface/Controller/MovieController.php) · [Movie resource](../../src/Catalog/Interface/Resource/MovieResource.php) · [Franchise metadata](../../src/Catalog/Infrastructure/Doctrine/Entity/MovieCollectionEntity.php)
- Existing movie detail covers playback, viewing status, extras, credits, and version information. Activity exposes a Love flag on media activities. [Movie detail](../../ui/web/src/features/catalog/pages/MovieDetailPage.tsx) · [Movie metadata](../../ui/web/src/features/catalog/components/MovieMetadata.tsx) · [Love activity](../../src/Activity/Domain/Model/MediaActivity.php)
- The episodic viewing plan defines Continue Watching, and the design language defines browse, preview, and detail navigation. [Episodic viewing](2026-11-28-2235-feat-episodic-viewing-plan.md) · [App shell](../../ui/DESIGN.md#app-shell)

---

## Planning Contract

**Product Contract unchanged.** The implementation units cover the confirmed scope, including the distinction between featured Movies Home and the All Movies destination.

### Key Technical Decisions

- KTD1. **Reuse the member movie read path.** Apply validated title, genre, year, sort, and member watched criteria to ordered candidates. Resolve library scope from the request, and keep the existing file and hash availability check ahead of page selection and totals. Preserve the current defaults and response fields of `GET /api/movies/` for callers that omit the new criteria. A public ID breaks sort ties, nullable sort fields come last, and title queries without an explicit sort retain PGroonga relevance. [Member movie query](../../src/Catalog/Infrastructure/Doctrine/Query/MemberVideoCatalogReadQuery.php) · [Availability check](../../src/Catalog/Infrastructure/Doctrine/Query/VideoWorkAvailability.php) · [PostgreSQL ordering](https://www.postgresql.org/docs/18/queries-limit.html)
- KTD2. **Build franchise and genre projections from visible movie members.** Group franchises by the provider collection ID stored on the movie. A group can exist without a matching `movie_collections` row. Use that row for optional collection names and descriptions, and fall back to the collection name on a visible movie. Counts, genre choices, and representative art come from the same eligible movie set. For franchise order, carry a release date through the existing movie metadata mapping when the fetched payload supplies one. Older and incomplete records fall back to stored year with a stable title and public-ID tie-breaker. [Movie mapping](../../src/Catalog/Infrastructure/Doctrine/Entity/MovieEntity.php) · [TMDB mapping](../../src/Metadata/Infrastructure/Video/TmdbVideoMetadata.php) · [Collection repository](../../src/Catalog/Infrastructure/Doctrine/Repository/MovieCollectionRepository.php)
- KTD3. **Persist ordered personal collections as Catalog aggregates.** Store an owner, public ID, bounded text name, and revision on the collection. Store one row per collection and movie, with explicit position and named constraints. Serialize edits under a parent-row lock and require the displayed revision for reorder. Reorder the visible subset in the slots it previously occupied, preserving hidden memberships and their positions. Recheck the owner and eligible submitted IDs before applying a write. [Playlist concurrency pattern](../../src/Playlist/Infrastructure/Doctrine/Repository/PlaylistRepository.php) · [Naming rules](../../docs-book/part-2-developer-guide/development/database-naming.md) · [PostgreSQL row locks](https://www.postgresql.org/docs/18/explicit-locking.html#LOCKING-ROWS) · [PostgreSQL schema guidance](https://wiki.postgresql.org/wiki/Don't_Do_This)
- KTD4. **Use Activity for viewing and movie Love.** Activity owns viewing history, watched marks, and the Love state shown as Favorites in Movies. Reuse `media_activities.love` for explicit set and unset, including movies with no prior play. Catalog checks library access and file eligibility before paging movie history and Favorites or writing Love. [Love activity](../../src/Activity/Domain/Model/MediaActivity.php) · [Recent activity](../../src/Activity/Interface/Controller/UserRecentController.php) · [Member viewing](../../src/Catalog/Interface/Controller/MemberViewingController.php)
- KTD5. **Give each view an addressable origin.** Keep query, filters, sort, page, and explicit view in the URL. Store transient scroll and selected public ID against the current history entry and restore after its results render. Use the existing shell preview and detail interaction with a real detail link and entry-scoped focus restoration. [App shell](../../ui/DESIGN.md#app-shell) · [Directors navigation](../../ui/web/src/features/catalog/pages/DirectorsPage.tsx)
- KTD6. **Share movie actions across entry points.** Retain one action definition for the context menu and More button. Use the current watched and playback hooks, with member-specific favorite and collection mutations. Refresh the affected query families after a successful mutation under the initiating account and use the existing committed update path for registered views. [Video action menu](../../ui/web/src/features/catalog/components/VideoActionMenu.tsx) · [Catalog coverage](../../ui/web/src/features/catalog/live-coverage.ts) · [Mutation ownership pattern](../../ui/web/src/features/playlist/hooks/use-playlist-mutations.ts)

### High-Level Technical Design

**Read boundaries**

```mermaid
flowchart TB
    Web[Movies pages and shared search] --> Catalog[Catalog member read controllers]
    Catalog --> Scope[Library read scope and file availability]
    Catalog --> Movie[Movies, genres, franchises and personal collections]
    Catalog --> Activity[Activity viewing read contract]
    Web --> MovieLove[Catalog movie Love operations]
    MovieLove --> Scope
    MovieLove --> State[Activity Love state]
```

**Catalog data flow.** App entry or search → authenticated member and library scope → ordered candidates with typed criteria → availability in bounded batches → eligible count and page → resources and generated client. Calculate counts and representative art from eligible rows even when a matching candidate falls outside the current page.

**HTTP surface.** Extend the movie index with optional filters and explicit sort. Add catalog reads for genre and franchise indexes, franchise detail, and movie-scoped search. Use `/api/movies/collections` for member-owned list/create and a public ID for detail, rename, delete, and membership operations. Use `/api/user/movies/loved` for movie Love list, state, and writes and `/api/user/movies/recent` for the paginated movie history read. Register static paths separately from the public-ID route. Follow the existing pagination envelope and native OpenAPI conventions. [REST and public IDs](../../docs-book/part-2-developer-guide/development/api-reference.md) · [Director route pattern](../../src/Catalog/Interface/Controller/MovieDirectorController.php)

**Ordered write protocol.** Client sends collection ID, current revision and requested change → owner-scoped transaction locks the parent → validate visible members and the reorder revision → write memberships and bump revision → commit → return current projection and refresh affected reads. A stale reorder returns a conflict without writing. A duplicate add returns the existing membership. An owner-qualified empty collection stays visible as a collection with zero matching titles.

**Web navigation flow.** Movies Home → Browse → All Movies → shell preview or movie detail. From detail, Back restores the originating history entry. Shared Search in Movies scope → grouped results → movie, Person, franchise, or personal collection. An explicit More button and right-click open the same actions without changing the selected result.

**Playback and mutation state.** Missing or unavailable media disables playback; an available movie plays or resumes through the existing destination. Mutation feedback follows idle → pending → committed or failed → reloaded on conflict. Keep the last confirmed state on error, and re-read the current collection before offering another reorder.

### Constraints and integration

- Catalog verifies movie availability and library access before exposing rows or applying member movie actions. An owner identity comes from the authenticated request. Membership order, counts, artwork, favorites, history, and search must each use the same visibility rules as their page. A member collection remains owner-only even in a request with all-library access. [Scope provider](../../src/Library/Infrastructure/LibraryReadScopeProvider.php)
- Use scalar cross-context foreign keys and application ports or registered infrastructure boundaries for Activity reads. Keep changes to Deptrac limited to the specific new contract. Scope PostgreSQL changes to the affected relations and measured query paths. [Architecture rules](../../.agents/rules/architecture-rules.md) · [Activity foreign keys](../../src/Activity/Infrastructure/Doctrine/ActivityForeignKeys.php)
- Use named constraints and index names in the migration and mapping. Qualify a fresh schema and a populated local upgrade without resetting data. Ensure a movie or user deletion cleans dependent rows even when the foreign-key cascade bypasses the ORM. Exercise a subsequent flush in a long-lived unit of work when applicable. [Cascade learning](../solutions/runtime-errors/doctrine-refuses-a-flush-after-the-database-cascaded-a-delete-under-managed-children.md)
- Use generated API types, shared Axios, TanStack Query, authenticated image blobs, shared primitives, styled-components, and typography roles. Keep transient per-view state out of durable browser storage. Preserve ordinary modified link clicks and menu focus behavior. [Frontend rules](../../.agents/rules/frontend.md) · [Image hook](../../ui/web/src/shared/hooks/use-image-blob.ts)
- Land the implementation as one local feature branch, `feat/web-movies-experience`, with one eventual PR. Land U1 before dependent projections. U2 and U3 can proceed independently after U1, and U5 and U6 can proceed after the shared movie controls in U4. The lead owns the OpenAPI export, generated client, integrated checks, local commits and roadmap checkpoint. Push only when requested.

---

## Implementation Units

### U1. Make the movie catalog browsable and expose franchise and genre reads

- **Goal.** Supply accurate catalog pages, group visibility, and recently added candidates for the Movies UI.
- **Requirements.** R1, R2, R4, R5, R8, R12, R17, R20, R22.
- **Files.** `src/Catalog/Interface/Controller/MovieController.php`, `src/Catalog/Application/Port/MemberVideoCatalogReadInterface.php`, `src/Catalog/Infrastructure/Doctrine/Query/MemberVideoCatalogReadQuery.php`, `src/Catalog/Interface/Resource/MovieResource.php`, relevant movie metadata mapping and migration files, `tests/Functional/Catalog/Interface/Controller/MovieControllerTest.php`.
- **Approach.** Add typed request criteria and an allowlist for sort expressions. Use the existing watched-state semantics for the member predicate and a genre existence predicate to keep one row per movie. Add group list/detail reads and a bounded recent-additions query ordered by catalog creation time. Select the feature from all eligible movies with suitable existing artwork, preferring the most recently added and checking availability in bounded batches. Implement KTD1–KTD2 in the movie-specific path. Validate pagination before querying and batch page hydration. If the current indexes are insufficient, add only an index justified by the affected query plan.
- **Test scenarios.** Combine title, year, genre and watched state for two members across multiple pages with ties and nulls. Put unavailable and inaccessible titles before and inside page boundaries and verify count and page content. Verify franchise detail with no standalone collection row, two visible same-year titles with dates, an undated old title, and a hidden movie with artwork. Verify genre listing excludes music-only and inaccessible film genres. Place the only playable movie with suitable artwork beyond the Recently Added row and verify it is selected.
- **Verification.** Backend functional and PostgreSQL integration lanes, resource schema and route checks, and representative catalog query plans per the Verification Contract.

### U2. Store private named collections and their membership

- **Goal.** Give members a durable collection and bounded, transactional membership operations.
- **Requirements.** R10, R13–R16, R20, R22.
- **Dependencies.** U1.
- **Files.** New personal collection aggregate, repository and controller files under `src/Catalog/`, `src/Catalog/Infrastructure/Doctrine/CatalogForeignKeys.php`, `migrations/`, `tests/Integration/InitialSchemaMigrationTest.php`, and new focused Catalog functional and persistence coverage.
- **Approach.** Use a mutable aggregate state object and a repository contract. Map a UUID/public-ID root and positioned, unique memberships. Use owner-scoped listed and detail projections through U1, with bounded name search for collections. Foreign keys remove memberships when a movie or collection is deleted and remove collections when their owner is deleted. Bound names using existing member-input conventions. Follow the revision protocol in KTD3 and use stable collection order in list and search responses.
- **Test scenarios.** Create, rename, add the same movie twice, remove, and reload an updated order. Save the same movie to two collections. Reject another member's direct lookup and writes. Revoke one movie's grant before reordering other entries and restore it after the reorder. Exercise a race between reorder and membership edit, duplicate add retries, deletion cascades, and rollback with two PostgreSQL connections.
- **Verification.** Targeted Catalog request and persistence tests, actual constraints and schema parity, and fresh and populated migration checks.

### U3. Qualify movie favorites and recent history

- **Goal.** Make Favorites and Recently Watched accurate for a member's current libraries.
- **Requirements.** R2, R3, R10, R11, R18, R20.
- **Dependencies.** U1.
- **Files.** Activity movie Love and movie history ports, Catalog request and projection adapters, Activity persistence tests, and the movie web reads.
- **Approach.** Add a paginated movie-only Love list, bounded state reads, and idempotent set and unset operations using Activity's Love flag. Existing loved activity contributes to Favorites. Saving Love for a new movie does not synthesize a play. Use a movie-only history candidate read ordered by last played time and ID. Apply Catalog availability before both lists page and expose the movie-only history on Movies Home and Recently Watched.
- **Test scenarios.** Race the first movie play and Love write. Verify a repeated Love write preserves play history and list order. Check owner isolation, ACL revocation, and deletion cleanup. With more than 100 newer music activities, verify an older visible movie still appears in chronological movie history and that hidden or unavailable movies do not consume a visible slot.
- **Verification.** Favorite and Activity functional/integration lanes, viewing regression checks, and fresh schema parity. Verify that observed list totals agree with the corresponding visible result set.

### U4. Build shared movie preview, actions, and detail links

- **Goal.** Make the same movie controls work from cards, rows, preview and detail.
- **Requirements.** R6, R8–R11, R20–R22.
- **Dependencies.** U1–U3.
- **Files.** `ui/DESIGN.md`, `ui/web/src/features/catalog/components/MovieGridItem.tsx`, `MovieListItem.tsx` and `VideoActionMenu.tsx` in the same directory, `ui/web/src/features/catalog/pages/MovieDetailPage.tsx`, `ui/web/src/features/catalog/stores/selection-transition.ts`, `ui/web/src/features/layout/stores/context-panel-store.ts`, `ui/web/src/features/layout/components/DetailsTab.tsx`, `ui/web/src/features/layout/hooks/use-context-panel-selection.ts`, and focused web tests.
- **Approach.** Document the movie-card and movie-row More affordance in the design language's Context menus and anti-patterns entries, aligned with R9. Extend the existing selection path for movies and mount a movie preview in the shared shell. Compose menu triggers with cards and native table markup so More is a sibling of the card or row's main control. Use one action definition and retain the existing detail controller and playback overlay. Connect available genre/franchise metadata and credits to working links when views land. Add query family invalidation for watched, favorite and collection actions, tied to account ownership. Extend the existing live coverage and audience contracts when adding or rerouting mounted query families.
- **Test scenarios.** Preview and open through keyboard, pointer and touch. Right-click and More expose identical available actions, avoid duplicate actions and restore focus to the invoking control. Favorite, watched and collection writes refresh affected pages. An error or an account switch during a write does not update the next account's state. Cover Play/Resume, extras, watched state, and no-available-video behavior.
- **Verification.** Targeted Vitest for detail, movie actions, selection, and live coverage. Keep the existing movie playback departure browser proof and adapt its entry path to preview.

### U5. Wire All Movies, Genres, and Movies search

- **Goal.** Let members find movies and return to exactly where they were browsing.
- **Requirements.** R4–R7, R9, R17, R19–R22.
- **Dependencies.** U1, U2, U4.
- **Files.** `ui/web/src/features/catalog/pages/MoviesBrowsePage.tsx`, `SearchPage.tsx` in the same directory, `ui/web/src/features/catalog/components/SearchResults.tsx`, `ui/web/src/features/layout/routes.tsx`, `ui/web/src/features/layout/schemas/movies-sidebar.ts`, `src/Catalog/Interface/Controller/PeopleController.php`, `src/Catalog/Infrastructure/Doctrine/Repository/PeopleReadRepository.php`, and movie search composition in `src/Catalog/`.
- **Approach.** Use validated URL state for title search, genre, year, watched state, sort, page and view. Reset paging on new criteria. Restore the inner scroll container and focus when navigating Back after the page is ready. Build movie-scoped grouped search from available catalog movies and their People, franchise, and owner collection read projections. Cap the initial results per group and let the member continue to the respective scoped list with the query retained. Wire Movies scope into the existing shared search entry. Keep other search branches working. Wire all Movies navigation destinations across U5–U6 and keep routing state for People and Directors.
- **Test scenarios.** Navigate Home → Browse, combine filters, open a movie from a later page, and return to the original URL, scroll and selection. Restore after reload from URL with missing transient selection. Enter search from Movies and see each supported result type, with no results for inaccessible credits or another user's collection. Distinguish empty, error/retry and no match. Check static destinations versus individual public IDs and repeat existing music search behavior.
- **Verification.** Targeted Catalog search functional tests, web router and state tests, and the browser scenarios for desktop, narrow touch and keyboard.

### U6. Build Movies Home and the collection and member destinations

- **Goal.** Complete the artwork-led Home and the paths to franchises, owned collections, favorite movies, and recent viewing.
- **Requirements.** R1–R3, R8–R22.
- **Dependencies.** U1–U4. Coordinate route registration with U5, which owns the layout route and sidebar wiring.
- **Files.** `ui/web/src/features/movies/pages/MoviesHomePage.tsx`, new movie feature pages/components/hooks under `ui/web/src/features/movies/`, `ui/web/src/features/catalog/components/ViewingRows.tsx`, and home, collection and history UI tests.
- **Approach.** Render the featured movie returned by U1 and use the artwork-free Home layout when there is no eligible candidate. Build discovery rows from eligible contents. Keep Continue Watching directly usable and expose Recently Watched and Favorites as destinations. Give franchise and personal collection views distinct sections and identifiers sharing the common movie cards and menu. Personal detail provides create/rename/delete and accessible ordering controls, with revision conflict feedback and reload. Use authenticated imagery and content-led hierarchy inside Baander's shell.
- **Test scenarios.** Open Home for a new member with and without backdrop art and an empty library. Follow a movie to its franchise and back. Create a private collection, save a movie through its menu, reorder with keyboard, reload, remove, and delete. Check a concurrent collection edit prompt, favorite state after Back, and mobile navigation/content overflow. Resume a movie and see the proper recent entry.
- **Verification.** Targeted Vitest for Home, Collections, Favorites, and history. Browser examples AE1 and AE4–AE6, including an account with restricted library grants.

### U7. Qualify the integrated Movies experience

- **Goal.** Verify the full feature through normal web entry points and record the release evidence.
- **Requirements.** R1–R22 and AE1–AE6.
- **Dependencies.** U1–U6.
- **Files.** Movie acceptance specs under `ui/web/tests/e2e/`, `ui/web/tests/e2e/playback-destinations/movie-departure.spec.ts`, `openapi.json` and `ui/web/src/shared/api-client/gen/` for integrated contract parity, `ROADMAP.md` for final evidence.
- **Approach.** Use disposable movie/library data with two members, mixed playback states, tied filter values, an incomplete metadata record and named collections. Run against the isolated worktree preview URL. Seed playback with existing synthetic media patterns and mock external provider calls. Export and regenerate the client as the APIs land, then verify a clean regeneration against the integrated local commits.
- **Test scenarios.** Run AE1–AE6 from real UI entry points, including refresh, library permission changes, and the menu mutation paths. Verify browser history and focus after a filtered page, touch and keyboard alternatives to right-click, continued playback after resume, and no dead sidebar links.
- **Verification.** Run the full applicable gates below, apply justified `ce-code-review` findings, and record actual counts and unresolved checks in the roadmap.

---

## Verification Contract

| Gate | Required evidence |
| --- | --- |
| Backend | Run named functional/integration paths via `bash scripts/test-backend-container.sh <test-file>`. Run `make ci` with the repository test image for the final PHPStan, Deptrac, and backend gates. Include Symfony container lint through the documented container runner. |
| PostgreSQL | Run `InitialSchemaMigrationTest`, `DatabaseNamingConventionTest`, schema validation, and the populated-upgrade and concurrent edit cases. Capture `EXPLAIN (ANALYZE, BUFFERS)` for representative scoped genre/title/watched/sort and collection reads in the disposable database. Record candidate volume and the visibility checks, confirm stable results beyond a page, and avoid introducing a file-availability query per movie. |
| API parity | Export native OpenAPI through the documented preview command. Regenerate with `yarn --cwd ui/web generate`. Run the backend `app:export-openapi-spec --check` and `yarn --cwd ui/web generate:check` against integrated local commits. |
| Web | Run `yarn --cwd ui/web typecheck`, `yarn --cwd ui/web lint`, `yarn --cwd ui/web test` and `yarn --cwd ui/web build`. Exercise active live view registry and typography gates. |
| Browser | Run `make preview-up` after worker changes. Run `E2E_BASE_URL="$(make preview-url)" yarn --cwd ui/web e2e:headless <movie-specs>`. Use working controls and availability indicators as readiness signals. Retain the playback departure regression and capture evidence for AE1–AE6. |

[Backend runner](../../docs-book/part-2-developer-guide/testing/backend-runners.md) · [API export](../../docs-book/part-2-developer-guide/development/api-reference.md) · [Frontend and browser testing](../../docs-book/part-2-developer-guide/testing/frontend-and-browser.md) · [Browser readiness learning](../solutions/best-practices/a-browser-gate-that-passes-by-where-a-server-tick-falls-proves-nothing.md)

---

## Definition of Done

- Each unit lands with its tested behavior, dependency links and verification results. The Product Contract's six acceptance examples pass through the integrated web UI and applicable backend tests.
- The two-member fixture proves access isolation for results, artwork, counts, favorites, history, and collection operations. Reorder and repeated writes preserve integrity during conflicts.
- Fresh install, local upgrade, client export, and relevant static, backend, web and browser checks have recorded pass evidence. The plan's implementation scope passes code review and justified findings are resolved.
- The lead removes abandoned experimental paths, records coverage and any remaining checkpoint in `ROADMAP.md`, and leaves the feature branch ready for review.

## Implementation notes

All Movies uses the existing database movie ID as its final sort key for ties.
This keeps the index's tied ordering and gives the new sort options a stable
order across pages. [Query](../../src/Catalog/Infrastructure/Doctrine/Query/MemberVideoCatalogReadQuery.php) ·
[Batch-boundary test](../../tests/Integration/MemberVideoCatalogReadTest.php).

The OAuth route inventory gives discovery, movie People, history, and Love the
existing library scope. Personal collections and grouped search, which can
return members' collection names, are first-party routes.
[Scope inventory](../../src/Auth/Infrastructure/Security/OAuth/ScopeRouteMap.php).
