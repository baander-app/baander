---
title: Audience-Based Website Docs Navigation - Plan
type: feat
date: 2026-11-30
topic: website-docs-navigation
artifact_contract: ce-unified-plan/v1
product_contract_source: ce-brainstorm
execution: code
---

# Audience-Based Website Docs Navigation - Plan

## Goal Capsule

- **Objective** — Readers can find the documentation they need to operate Baander, develop against it, or look up a reference.
- **Means** — Organize the public documentation menu by audience, with a shared Reference section.
- **Product authority** — The user selected the audience-based visual proposal for #176 and confirmed the scope for the site entry points and the desktop and mobile sidebars.
- **Open blockers** — None.

## Product Contract

### Summary

The public site will give documentation readers three entry points. Operator Guide leads to running an instance, Developer Guide leads to building and contributing, and Reference leads to CLI, API, and Concepts pages.

### Problem Frame

The guides already serve distinct audiences, but the left menu follows chapter index links. Chapter headings group pages into static lists. That leaves dense material such as the CLI command catalog difficult to scan, and the site's Resources menu uses a different set of entry labels. [Site menu](../../ui/site/menu.php) · [Manual template](../../ui/site/templates/page.php) · [CLI index](../../docs-book/part-1-operator-guide/commands/README.md)

### Requirements

**Menu structure**

- R1. Give Operator Guide, Developer Guide, and Reference matching labels at the site's documentation entry points and in the manual navigation.
- R2. Give the Operator Guide the groups Install & Configure, Manage an Instance, and Monitor & Maintain.
- R3. Give the Developer Guide the groups Set Up & Build, Architecture & Integration, and Test & Contribute.
- R4. Give Reference the groups CLI and API & Concepts. Group commands by area within CLI.
- R5. Assign each published documentation page in scope one primary menu location. Add shortcuts where a page serves more than one group.

| Entry | Group | Example destinations |
| --- | --- | --- |
| Operator Guide | Install & Configure | Installation, Deployment Topology, Environment Variables |
| Operator Guide | Manage an Instance | Library Management, User Management, Worker Deployment |
| Operator Guide | Monitor & Maintain | Job Monitoring, Troubleshooting, Backup and Recovery |
| Developer Guide | Set Up & Build | Quick Start, Adding a Feature, Frontend Development |
| Developer Guide | Architecture & Integration | Communication Map, Bounded Contexts, OAuth Flows |
| Developer Guide | Test & Contribute | Backend Runners, Frontend and Browser, Contributing and CI |
| Reference | CLI | Auth & Users, Libraries & Catalog, Worker Deployment |
| Reference | API & Concepts | API Reference, Concepts |

Guide and reference inventory. [Operator Guide](../../docs-book/part-1-operator-guide/README.md) · [Developer Guide](../../docs-book/part-2-developer-guide/README.md) · [CLI index](../../docs-book/part-1-operator-guide/commands/README.md) · [Concepts](../../CONCEPTS.md)

**Finding and opening pages**

- R6. Readers can expand and collapse the documentation groups and reach the same pages on desktop and mobile with keyboard or touch controls.
- R7. When a reader opens a page, show its primary location and mark the page in the menu.
- R8. Existing published documentation links still resolve, including links from search results and other docs pages.

### Key Decisions

- Audience is the first level. The confirmed sketch gives operators and developers a familiar place to start and gives shared lookup material its own entry.
- Reference is the home for the CLI command catalog. Operator procedures can link to individual commands from the step that uses them.

### Acceptance Examples

- AE1. An operator can start at Operator Guide, open Monitor & Maintain, and reach Job Monitoring. A direct visit to Job Monitoring reveals the same location in the menu. Covers R2, R7.
- AE2. A contributor on a phone can start at Developer Guide, open Set Up & Build, and reach Quick Start. Covers R3, R6.
- AE3. A reader can open Reference, expand CLI, and browse the Auth & Users command group. A saved link to a command still opens the command page and reveals its place in Reference. Covers R4, R7, R8.
- AE4. A developer following a shortcut from Architecture & Integration to API Reference lands on the same page as a reader entering from Reference. Covers R5, R7.

### Scope Boundaries

The work covers public documentation entry points and the manual navigation hierarchy, including the guide indexes where they help readers browse. The page-level On this page navigation serves a separate purpose covered by the website section navigation plan (`git show 9b382b06b:docs/plans/2026-11-29-2033-feat-website-section-navigation-plan.md`).

### Outstanding Questions

**Deferred to Planning**

- Map the full page inventory into the confirmed hierarchy, including the CLI command groups and pages that need shortcuts.
