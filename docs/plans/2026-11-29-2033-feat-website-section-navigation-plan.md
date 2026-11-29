---
title: Website Section Navigation - Plan
type: feat
date: 2026-11-29
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Website Section Navigation - Plan

## Goal Capsule

- **Objective.** Readers can see where they are and jump between sections of a long page while they read on desktop.
- **Means.** A sticky right column and a current section derived from the document's scroll position (KTD1 and KTD2).
- **Authority.** The Product Contract governs behavior. [Baander's design language](../../ui/DESIGN.md#static-public-website) governs presentation. The implementation units guide the code changes.
- **Execution.** Land U1 then U2 as local commits on a branch named after this plan, in one change. The implementing agent verifies the result and records it in `ROADMAP.md`. Push only on request.
- **Stop condition.** Both units satisfy the Verification Contract and Definition of Done.

## Product Contract

### Summary

Move the existing “On this page” navigation to the right on desktop and highlight the entry for the section in view. Keep the current inline controls on narrower screens.

### Problem Frame

The manuals and reference pages put section links in an inline disclosure. Typography and Bånder Audio Core use inline link lists. Readers scroll past these controls as they read, and the controls give no indication of the current section. [Manual template](../../ui/site/templates/page.php) · [Reference template](../../ui/site/templates/reference.php) · [Typography template](../../ui/site/templates/typography.php) · [Bånder Audio Core template](../../ui/site/templates/bac.php)

### Requirements

- **R1.** On desktop, the existing “On this page” links sit in an expanded right column that stays in view while the article scrolls. The manual chapter navigation stays on the left.
- **R2.** On narrower viewports, manuals and references keep their inline disclosure, and Typography and Bånder Audio Core keep their inline links. Section links work with keyboard navigation and when JavaScript is disabled.
- **R3.** Scrolling in either direction selects the last listed section whose start has passed the reading position near the top of the viewport. The introduction has no active entry. At the bottom of a scrollable page, select the final entry even when its section starts too low to cross the reading position.
- **R4.** Opening a URL with a listed section fragment, choosing a section link, or returning to a listed fragment through browser history selects the destination on arrival. Passive scrolling leaves the URL and browser history alone.
- **R5.** The active entry uses a thin rule, stronger text weight, and existing theme colors. Its current state is available to assistive technology and distinct from keyboard focus. The same active state appears in the inline navigation when its links are visible.

### Scope Boundaries

Scope follows the existing section links and their targets in the four templates, including the preset comparison on `/deploy/`. Other website pages keep their current layout. The [Cloudflare Workers documentation](https://developers.cloudflare.com/workers/) is the reference for the reading interaction. The visual treatment follows [Baander's design language](../../ui/DESIGN.md#static-public-website).

## Planning Contract

### Key Technical Decisions

- **KTD1.** Render desktop and narrow-screen presentations from the same ordered section entries in PHP. CSS shows one presentation at each width, removing the hidden one from the tab order and accessibility tree. Use the existing chapter sidebar's sticky positioning and focus clearance as the CSS pattern. Anchor the right column to the article layout and make its list independently scrollable when the viewport is too short for every entry. Choose the breakpoint from the space needed by the article, chapter navigation, gaps, and right column. Preserve the manual's current reading measure where space permits and keep existing content scroll regions usable. [Site CSS](../../ui/site/assets/site.css)
- **KTD2.** Load one local deferred script on pages with section navigation. Resolve the actual fragment targets in document order, including section elements on Typography and Bånder Audio Core. Use the document's existing top scroll padding as the reading position. Coalesce document scroll and resize updates into a frame and refresh after initial fragment placement or restored scroll position. When a listed fragment is opened, select its entry on arrival even if the browser clamps the scroll. Subsequent document scrolling returns to the viewport rule. Set `aria-current="location"` on the matching entry in each presentation so a resize or disclosure reveals the same state. Leave native link navigation and focus handling to the browser. [Existing scroll padding](../../ui/site/assets/site.css) · [Script loading](../../ui/site/templates/head.php)

## Implementation Units

### U1. Move section navigation into a desktop column

**Goal.** Deliver the desktop layout and keep the inline links usable with or without JavaScript.

**Requirements.** R1, R2. **Dependencies.** None.

**Files.** `ui/site/templates/{page,reference,typography,bac}.php`, a shared section navigation partial under `ui/site/templates/`, `ui/site/assets/{site,typography,bac}.css`, and `ui/site/tests/website.spec.ts`.

**Approach.** Build each presentation from the existing labels and fragment IDs. Use the filtered list of level-two headings on manual and reference pages and preserve the reference template's added preset link. Render navigation when the entry list is nonempty. Keep navigation text outside Pagefind's indexed body or under its existing ignore marker. Add the desktop column without constraining the reference table, codec charts, or typography specimens beyond their existing scroll behavior.

**Test scenarios.** On a wide viewport, check right-column geometry on a manual page, `/deploy/`, `/typography/`, and `/bac/`. Scroll a long page and verify the column stays in view. At a regular laptop width near the breakpoint and at 320 CSS pixels, check that the navigation switches to the inline presentation where needed, only one presentation is available, and the page does not scroll sideways. With JavaScript disabled, use a desktop link and open and use a narrow manual disclosure by keyboard. Verify focus remains visible and links in a long right column remain reachable on a short viewport.

**Verification.** Build the site and run the focused website browser cases from the Verification Contract.

### U2. Highlight the current section

**Goal.** Keep the section indicator in sync with the reader's position across both layouts.

**Requirements.** R3, R4, R5. **Dependencies.** U1.

**Files.** `ui/site/templates/{head,page,reference,typography,bac}.php` as needed for per-page script loading, `ui/site/assets/section-navigation.js`, `ui/site/assets/site.css`, and `ui/site/tests/website.spec.ts`.

**Approach.** Implement KTD2 using the fragment links emitted by U1 as the source of truth. Use the existing muted and accent text colors, reserve space for the marker, and use the shared focus ring. Keep the change in the active marker immediate. An invalid or unlisted fragment uses the viewport rule.

**Test scenarios.** Start in the introduction, scroll into successive sections, then reverse direction and check that a single visible entry has `aria-current="location"`. Check direct loads and native link clicks, including the synthetic preset section and a section-element target. Check Back and Forward after link activation. At maximum scroll on a page whose last section starts below the reading position, confirm the last entry is current and the fragment is unchanged. Resize between layouts and verify the current entry in the visible list. Check the current marker and focus in both themes.

**Verification.** Run the focused browser cases and the full website verification below.

## Verification Contract

Use the public website's disposable local server and the Chromium suite documented in [the site README](../../ui/site/README.md) and [the website workflow](../../.github/workflows/website.yaml).

1. Run `make website-build`, then run the focused cases with `(cd ui/site && corepack yarn test:browser website.spec.ts --grep 'section navigation')`.
2. Run `(cd ui/site && node --test scripts/*.test.mjs)` and `(cd ui/site && corepack yarn test:browser)` for the rendering fixtures and full browser suite. The browser suite covers the existing Pagefind, fragment, table, chart, typography, and layout stability behavior.
3. Run `git diff --check`. Use the Public website workflow's PHP 8.5 runner for authoritative checks.

## Definition of Done

- Both units satisfy their browser scenarios on the built site.
- Apply justified findings from `ce-simplify-code` and `ce-code-review` before final verification.
- Record the delivered scope, suite counts, and static checks in `ROADMAP.md`, citing tracked files as evidence.
