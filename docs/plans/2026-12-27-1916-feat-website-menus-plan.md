---
title: Menus That Show Bånder - Plan
type: feat
date: 2026-12-27
topic: website-menus
artifact_contract: ce-unified-plan/v1
artifact_readiness: implementation-ready
product_contract_source: ce-plan-bootstrap
execution: code
---

# Menus That Show Bånder - Plan

## Goal Capsule

- **Objective:** Whoever opens a menu on `baander.app` sees what Bånder is, finds the way to a server of their own or into a friend's, and never loses their place in the manual.
- **Authority:** the owner's answers of 2026-12-27; AGENTS.md; `ui/DESIGN.md`; the critique of the menus of the same day (81 findings, F1 to F81).
- **Execution:** units land on `master` as local commits after the site's complete browser suite. The owner allows production deploys of the menu work without a further question once all tests pass, and of nothing else.
- **Stop conditions:** a claim without a source; a deploy that would carry anything but the menu work and what is on `master` for the site already.

---

## Product Contract

### Summary

The header gets the titles Features and Get started, a Features panel with explanations and a real picture, a phone menu that fits, a footer in three groups, and a manual that keeps its reader oriented. The six gravest findings (F1 to F4, F69, with F49) land first; search (F5 to F14, F38, F59 to F61, F67, F68, F72, F73) is a unit of its own.

### Key Decisions

- (session-settled: user-directed; 2026-12-27) All 81 findings are fixed.
- (session-settled: user-directed) The titles are "Features" and "Get started". Get started has two groups: setting up (installing, what you need, trying it beside your server, connecting a phone or TV, the invitation) and the manuals.
- (session-settled: user-directed) The Features panel has a line for every entry and one real picture beside the list, which loads when the panel opens.
- (session-settled: user-directed) Menu fixes go live without a further question once all tests pass.
- (agent decision) One destination has one name in menu, footer, sidebar and heading: "Install", "What you need", "Try it beside your server", "Connect a phone or TV", "Invited to a server", "Operator manual", "Developer guide", "Contribute", "Audio Core". The addresses stay. The breadcrumb and the menu title say "Features", the entry for the overview "All features". A guide's own first entry in the sidebar reads "Overview".
- (agent decision) Opening a panel leaves the focus on its title; Tab or Arrow Down enters it. `ui/DESIGN.md` says otherwise today and changes with it.

Page titles that change, all first-level headings:

| File in `docs-book/` | Old | New |
|---|---|---|
| `part-1-operator-guide/README.md` | Part I — Operator's Guide | Operator manual |
| `part-2-developer-guide/README.md` | Part II — Developer's Guide | Developer guide |
| `…/getting-started/installation.md` | Installation | Install |
| `…/getting-started/system-requirements.md` | System Requirements | What you need |
| `…/getting-started/migrating-to-baander.md` | Migrating to Bånder | Try it beside your server |
| `…/getting-started/connecting-a-phone-or-tv.md` | Connecting a Phone or TV | Connect a phone or TV |
| `part-1-operator-guide/commands/README.md` | CLI Commands | Commands |
| `part-2-developer-guide/contributing/contributing.md` | Contributing | Contribute |

### Requirements

**Header and phone menu**

- R1. Features lists the feature pages under the five groups, each entry with one line of at most 40 characters that does not wrap, in the panel the group's name as a link to its section of the overview (on a phone it is the title of the fold), and one line that names what has no page of its own: radio, lyrics, offline downloads, music apps.
- R2. The Features panel shows one picture of the application with a film or covers in it, in the appearance of the page. With scripts on it is requested only when the panel opens; its place is reserved. From 1024 px the entries stand in two columns beside a picture of about 300 px; from 641 to 1023 px in two columns without it.
- R3. Get started has two named groups in the order of the decision, a line for every entry, and Source code; on a phone that is its only link to the source.
- R4. In the phone menu all seven groups are folds, and it fits one window of 390 x 844 while they are closed, apart from "Invited to a server", which stands open to view. It opens with Features, then "Invited to a server", then Get started without a second Install; entries of Get started keep their line. The fold with the current page is open, and that entry is in view.
- R5. The current page and the section it belongs to are marked inside the panel, also for pages that stand under a manual, such as the design system. The phone's title "Menu" carries no mark.
- R6. Group names are headings or labels of their lists. Hover, press, focus and current state differ visibly from rest and from each other, in forced colours too, where Install keeps its box. The gap between header and panel is the same at every scroll position.
- R7. A second Enter on a title closes its panel. A wheel over a panel never moves the page.
- R8. Without JavaScript a cut panel says that it goes on.
- R18. The appearance entry says which appearance it switches to, search has a tooltip and from 1024 px the word "Search", and the focus ring of the header's titles lies inside them with the medium radius.
- R19. The homepage answers an invitation in a section of its own, as wide as the page and titled "Invited to a server".

**Footer**

- R9. Three named groups: setting up, reading, the project. They hold the entries of Get started, Features, contributing, the design system, the source, reporting a problem, the license and third-party licenses; links that leave the site carry the arrow.

**Manual**

- R10. The sidebar shows the current manual, with one link to the other. The search and the name of the current chapter stay in view. The command chapter unfolds only the group with the current page. Every page marks an entry. The design system's sidebar has the search button too, and the button's label stays on one line.
- R11. A page has a breadcrumb that ends on it, with one root for the whole site; `/bac/`, `/concepts/`, `/typography/`, `/deploy/` and `/licensing/` have one too. The parents are those of the table in KTD4. Links in a breadcrumb show a hover.
- R12. A page ends with the previous and the next one in the order of the sidebar.
- R13. "On this page" shows third-level headings where a page has fewer than four of the second level. Below 1280 px it stays at hand under the header, with the name of the current section.
- R14. Up to 860 px the sidebar is folded, so that the text has the width of the page.
- R15. Every page of the site is at most two clicks from the header or footer of any page, apart from the single commands.
- R16. A feature page names its feature above the headline.

**Everywhere**

- R17. A target is at least 44 px high where the pointer is coarse, and 24 px elsewhere. Disclosures look alike. Menu text uses the type roles.

### Acceptance Examples

- AE1. A friend with a link opens the menu on a phone: "Invited to a server" is visible without scrolling, one tap shows the answer, and the menu is gone.
- AE2. Somebody opens Features: a film or covers from Bånder stand beside the list, and "Disc menus" says that a DVD plays with its own menu.
- AE3. A host reads `app:library:scan`: the sidebar shows search, "Commands", the group with the command and its neighbours, and the page ends with the next command.

### Scope Boundaries

- The look stays: black page, violet accent, Geist, thin rules, 12 px cards. No motion beyond 120 ms.
- The manual's text changes only in the page titles of the table, and in links that name them.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The lines of the Features panel are data of the feature pages:** a new field `menu` in `ui/site/features/<slug>.php`, at most 40 characters, checked by `FeaturePages`; the group's section comes from `index.php`.
- KTD2. **The picture is a `<picture>` inside the closed `details` with `loading="lazy"`,** so no browser requests it before the panel opens while scripts run. It is `library-albums` through `screenshot.php` with `place` and `loading` set and `sizes` for the panel: its covers are invented and need no credit, and its phone crop is readable at 300 px. `SiteMenu::load` refuses a name without a capture record.
- KTD3. **The phone menu uses nested `details` for the groups,** so folding works without a script. The build writes `open` on the fold with the current page, because `SiteMenu::forPage` knows it; the script only brings the entry into view. Ids in the menu carry a prefix per copy, because the panels and the phone menu render the same groups.
- KTD4. **`SiteMenu` knows for every page the entry that stands for it,** through this map, which the breadcrumbs read too. The longest prefix wins, and a test over the sitemap checks every page but `/` and the 404 page.

| Page | Parent |
|---|---|
| `/bac/` | its own entry |
| `/design-system/`, `/concepts/`, `/deploy/`, `/strategy/`, `/licensing/`, `/features/developers/` | Developer guide |
| `/typography/` | Design system |

- KTD5. **The sidebar and the pager share one ordered list** of the manual's pages, built once in `WebsiteBuilder`. The three pages about moving from one server stand below "Try it beside your server", and the equalizer qualification below its testing page, in both. `/docs/` offers the two manuals and has no pager; the pager does not cross from one manual to the other.
- KTD6. **The bar for "On this page" is a sticky `details`** under the header; `section-navigation.js`, which knows the current section, writes its name into the title. The list opens as an overlay with a height of its own and closes on a choice, on Escape and on a press outside. Pages with the bar add its height to `scroll-padding-top`, and the exemption for a focused header covers the bar. `section-navigation.php` renders it for every template that has a list; the design system pages have none.

### Sequencing

U1 is landed first. U2 (menu and footer) and U3 (manual) run at the same time from that state; they share `site.css`, each in its own part of the file, with separate blocks for narrow windows and one rule for the arrow of a disclosure, which exist before they start. `SiteMenu.php` belongs to U2, which publishes the parents of KTD4 first. U4 (search) runs beside them. U5 joins, reviews and closes.

---

## Implementation Units

### U1. The six gravest findings

- **Requirements:** F1 to F4, F49, F69. **Files:** `site.css`, `site-menu.js`, `header.php`, `menu.spec.ts`. In place before the other units.

### U2. Menu and footer

- **Requirements:** R1 to R9, R16, R17; KTD1 to KTD4.
- **Files:** `ui/site/templates/{header,footer,feature,features,home,screenshot}.php`, `ui/site/menu.php`, `ui/site/features/*.php` (the new field), `SiteMenu.php` and `FeaturePages.php` with tests, `site-menu.js` (menu part), the header, menu and footer parts of `site.css`, `ui/DESIGN.md`, `menu.spec.ts`, `features.spec.ts`, `site-menu.ts`. The trail of the feature pages in `FeaturePages.php` is U2's.
- **Test Scenarios:** every line fits its entry at 1024 and 1440; the picture is requested on opening and in one appearance; the phone menu at 390, 360 and 320; the current entry on one page of every kind; the keyboard with Enter, Space, arrows, Tab and Escape; forced colours; no JavaScript; targets by pointer type.

### U3. The manual finds its way

- **Requirements:** R10 to R15, R17; KTD5, KTD6.
- **Files:** `ui/site/templates/{head,page,reference,design-system,bac,typography,section-navigation}.php`, `manual-navigation.js`, `section-navigation.js`, `WebsiteBuilder.php`, `Command.php`, `ReferencePages.php`, `DesignSystemPages.php` with tests, the manual parts of `site.css`, `design-system.css`, the page titles in `docs-book/`, a spec `manual.spec.ts`, `website.spec.ts`, `design-system.spec.ts`.
- **Test Scenarios:** the sidebar on a page of every chapter; the command chapter; first, middle and last page in the pager; breadcrumbs of every kind of page; "On this page" with second- and third-level headings; the bar at 1024, 820 and 390; the sitemap within two clicks.

### U4. Search

- Built in a worktree of its own from the findings themselves. It owns `search.ts`, `search.css`, the dialog, `404.php`, the search attributes in the templates and `search.spec.ts`, and labels the page for developers as the developer guide's. The lead joins its small edits in shared templates.

### U5. Join, review, close

- A second look by a reviewer who did not build it, the complete browser suite, `ui/site/README.md` and `ROADMAP.md`; this plan is removed; deploy.

---

## Verification Contract

| Gate | Command or evidence |
|---|---|
| Build | `make website-build` |
| Tooling | PHPUnit of `packages/baander-dev-website/tests`, PHPStan with `phpstan-tooling.neon` |
| Browser | the complete site suite, in parts |
| Review | the 81 findings checked on the rendered site |

## Definition of Done

- Each finding is fixed, or the report says why not.
- The live site serves the landed commit, and its menus were looked at there.
