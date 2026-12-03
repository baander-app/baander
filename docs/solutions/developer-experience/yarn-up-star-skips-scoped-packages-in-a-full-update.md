---
title: yarn up -R '*' skips scoped packages, so a full in-range update needs their names too
date: "2026-12-03"
category: developer-experience
module: JavaScript dependency updates (ui/web, ui/shared, ui/site, ui/electron, the player package)
problem_type: developer_experience
component: development_workflow
symptoms:
  - "After repeated yarn up -R '*' passes the lock stopped moving, yet @vitest/coverage-v8 stayed at 5.1.1 although 5.1.2, inside its range, had been published a week earlier"
root_cause: wrong_api
resolution_type: workflow_improvement
severity: medium
tags: [yarn, dependency-update, scoped-packages, lockfile, advisories]
---

# yarn up -R '*' skips scoped packages, so a full in-range update needs their names too

## Context

`AGENTS.md` asks for a dependency update to be a full update within the current
constraints, measured with a dry run first. On 2026-12-03 a worker updated every Yarn
project for the scheduled advisory check (commit `8e910fc0f`) with
`corepack yarn up -R '*' --mode=update-lockfile`, repeated until the lock stopped
moving. Packages under a scope, such as `@vitest/coverage-v8`, did not move: the
`'*'` pattern does not match scoped names. A second pass that named every scoped
package in each lock moved 25 more names in `ui/web`, 8 in `ui/electron`, 4 in the
player package, 2 in `ui/site` and 1 in `ui/shared` (the worker's counts). The
update of 2026-11-25 (`88d561f70`) used `yarn up -R` alone, so it likely left scoped
packages behind too.

## Guidance

- Run `yarn up -R '*'` for unscoped names, then a second pass over the scoped names
  the lock contains, until neither pass changes the lock. List the scoped names from
  the lock rather than by hand.
- Hold `@playwright/test` at the version the browser image ships, and leave other
  pinned tools the project ties to an image out of the scoped pass.
- Count changed, added and removed names per project in a dry run on a scratch copy
  of the manifests and locks before applying, as `AGENTS.md` asks.

## Applicability

This applies to every Yarn project in the repository. npm projects
(`packages/baander-audio-core`) update with `npm update --package-lock-only`, which
has no such gap.
