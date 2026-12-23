---
title: Dependencies hard-linked from the main checkout lag the worktree's lock files
date: 2026-12-12
last_updated: 2026-12-23
category: developer-experience
module: Linked worktrees' dependencies (vendor, scripts/vendor, relay/vendor, node_modules)
problem_type: developer_experience
component: development_workflow
related_components: [testing_framework, frontend]
severity: medium
applies_when:
  - A worker or lead hard-links `vendor`, `scripts/vendor`, `relay/vendor` or `node_modules` from the main checkout into a linked worktree
  - A test fails in a linked worktree and also fails on a clean master worktree that borrows the same dependencies
  - A rebase brings in a commit that changes `composer.lock`, `scripts/composer.lock`, `relay/composer.lock` or a `yarn.lock`
  - Gate results from a linked worktree are about to be recorded as evidence for master
  - A change in `packages/baander-audio-core` needs a new hash in `ui/electron/yarn.lock`
tags: [worktree, hard-link, vendor, node-modules, composer-lock, yarn-lock, stale-dependencies, local-gates]
---

# Dependencies hard-linked from the main checkout lag the worktree's lock files

## Context

On 2026-12-12 a worktree rebased onto master's dependency update ("fix(deps): update
within the constraints and clear the guzzle advisory") ran the web unit tests, and
`yarn test` reported 1 failed and 4576 passed: `MoviePlayerOverlay.test.tsx` expected
the seek slider without an `aria-disabled` attribute and received
`aria-disabled="false"`. The same file failed the same way on a clean `origin/master`
worktree and on the previous base. It looked like a regression on `master`, and
bisecting master commits could not find one.

All three runs borrowed the same `node_modules`. `AGENTS.md` (Delegation) has a worker
in a linked worktree copy `.env` and hard-link `vendor`, `scripts/vendor`,
`relay/vendor` and the `node_modules` directories from the main checkout before its
first container run. The links carry whatever the main checkout last installed.
Nothing ties them to the worktree's own `composer.lock` or `yarn.lock`, so after a
dependency update lands on `master` a rebased worktree runs its tests against packages
that its lock files no longer name, and CI does not. That worktree showed both halves:

- The linked `ui/web/node_modules`, installed on 2026-12-03, held
  `@radix-ui/react-slider` 1.6.1 and `radix-ui` 1.8.1 while `ui/web/yarn.lock` had
  pinned 1.6.3 and 1.8.3 since the 2026-12-10 JavaScript update. That update also
  changed the overlay test to expect no `aria-disabled` attribute on an enabled
  slider, which the older slider still renders.
- The linked `vendor` (link count 3, shared with the main checkout and another
  worktree) differed from the new `composer.lock` in 88 packages, because the main
  checkout had not yet installed the update.

The failure was not new. The playback waiting screen's worktree, set up with the same
recipe, failed that test in every web run on 2026-12-11 and 2026-12-12; GitHub's
Frontend job passed it on `master`, and that session carried it as a host-only failure
without comparing the installed slider with the locked one (session history).

The links also go stale in the other direction. When the main checkout reinstalls in
place, as it did at 12:54 CET that day for the PHP update (session history; the
main checkout's `installed.json` carries that time), a package Composer replaces
gets new files that a worktree linked earlier does not see, while a file rewritten in
place changes under it, so the worktree can hold a mix of both installs.

## Guidance

Treat linked dependencies as a cache that must be checked against the worktree's
locks, not as the worktree's install.

1. Before trusting a test failure, or before recording gate results, compare what is
   installed with what is locked:

   ```bash
   # PHP: installed versions against the worktree's composer.lock
   python3 - <<'PY'
   import json, subprocess
   lock = json.loads(subprocess.check_output(['git', 'show', 'HEAD:composer.lock'], text=True))
   want = {p['name']: p['version'] for p in lock['packages'] + lock.get('packages-dev', [])}
   have = {p['name']: p['version'] for p in json.load(open('vendor/composer/installed.json'))['packages']}
   print('differing:', [n for n in want if have.get(n) != want[n]])
   PY
   # JavaScript: spot-check a package the failing test depends on
   node -e "console.log(require('./ui/web/node_modules/@radix-ui/react-slider/package.json').version)"
   grep -A3 '^"@radix-ui/react-slider@' ui/web/yarn.lock | grep version
   ```

   The same check applies to `scripts/vendor` against `scripts/composer.lock` and to
   `relay/vendor` against `relay/composer.lock`.

2. When they differ, delete the worktree's links and install fresh. Deleting a hard
   link leaves the other checkouts' files intact; installing over the links in place
   would rewrite files the main checkout shares.

   ```bash
   rm -rf ui/web/node_modules && (cd ui/web && yarn install --immutable)
   rm -rf scripts/vendor && composer --working-dir=scripts install
   rm -rf vendor && composer install --no-interaction --optimize-autoloader \
       --ignore-platform-reqs --no-scripts
   ```

   The root install runs on the host because the container route is closed without a
   `vendor`: `StaticCheck::prepareCheckout` in `packages/baander-dev-ci` refuses with
   "Install Composer dependencies first." when `vendor/autoload.php` is missing, and
   `make composer-install` runs through `make exec`, which needs the worktree's preview.
   `--ignore-platform-reqs` only skips the extension check; the lock still fixes every
   package. Keep Composer plugins enabled, because `cweagans/composer-patches` applies
   the `z-engine` and `redis-messenger` patches that `composer.json` declares under
   `extra.patches`. `--no-scripts` skips `cache:clear` and `assets:install`, which need
   the application's extensions.

3. Run the gates again after the reinstall. Results from runs before it are evidence
   for a different dependency set.

4. Write `ui/electron/yarn.lock` from an export of the commit, not in the worktree. Yarn
   hashes the whole folder of a `file:` dependency, and a linked
   `packages/baander-audio-core/node_modules` is in that folder. The hash that
   `yarn install --mode=update-lockfile` computes beside it is refused in a clean
   checkout with "The lockfile would have been modified by this install", as in CI run
   51273229113.

   ```bash
   export_dir=$(mktemp -d)
   git archive HEAD packages/baander-audio-core ui/electron | tar -x -C "$export_dir"
   (cd "$export_dir/ui/electron" && corepack yarn install --mode=update-lockfile)
   cp "$export_dir/ui/electron/yarn.lock" ui/electron/yarn.lock
   ```

   `git archive` reads the commit, so commit the audio library's change first.

A guard would hold this better than a habit: the local runners could refuse to start
when `vendor/composer/installed.json` differs from `composer.lock`, next to the
`vendor/autoload.php` check in `StaticCheck::prepareCheckout`, and the web test setup
could compare a few installed packages with `yarn.lock`. Neither exists yet; both
change tooling code.

## Why This Matters

A stale link produces failures that look real and passes that are not CI's. The
overlay failure reproduced on a clean master worktree, which is the usual proof that
a failure belongs to master, so the natural next steps were to bisect master, report
a regression or edit the test. None of those would have been right: with the locked
slider the test passes. In the other direction, a gate run on stale packages can
pass where CI fails, and its counts end up in `ROADMAP.md` as evidence.

## When to Apply

- Right after creating a linked worktree with the `AGENTS.md` recipe, if the main
  checkout has not reinstalled since its last pull.
- After any rebase or merge that touches a lock file; `git diff --stat <old-base>
  origin/master -- '*composer.lock' '*yarn.lock'` shows it.
- When a failure reproduces on a "clean master" worktree that borrows the same
  dependencies; that reproduction proves nothing about master.

## Examples

With the stale `node_modules`:

```text
FAIL  src/features/catalog/components/__tests__/MoviePlayerOverlay.test.tsx
  > movie overlay control layout > keeps labels and disabled states on the bounded controls while volume is unsupported
Expected the element not to have attribute:
  aria-disabled
Received:
  aria-disabled="false"
 Test Files  1 failed | 386 passed (387)
      Tests  1 failed | 4576 passed (4577)
```

After `rm -rf ui/web/node_modules && yarn install --immutable` (installed slider
1.6.3), typecheck exited 0 and `yarn test` reported 387 test files and 4577 tests
passed. After the PHP reinstall, `vendor/composer/installed.json` matched
`composer.lock` in every package.

## Related

- [docker exec runs local tooling checks under umask 0000](docker-exec-runs-tooling-checks-under-umask-0000.md): another way a local gate run differs from CI's.
- [Rebuild the local CI image and run WebKit harnesses in the Playwright image](local-gate-images-and-webkit-harness-runs.md): local gate image setup.
- [yarn up -R '*' skips scoped packages in a full update](yarn-up-star-skips-scoped-packages-in-a-full-update.md): the full JavaScript updates that move `yarn.lock` ahead of an installed `node_modules`.
