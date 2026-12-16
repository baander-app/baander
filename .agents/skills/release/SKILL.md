---
name: release
description: Run Baander's release ritual on master - preflight, land chosen branches, run the local gates, push to both remotes, deploy the public website to Vercel and check it live, update the ROADMAP.md items the release closes, then offer cleanup. Use when the user asks to ship, release or land work end to end. Pass "dry-run" to print every mutating step without running it.
---

# Release

Seven steps, in order. Each helper script lives in `scripts/` next to this file;
call it by absolute path, `"$REPO/.agents/skills/release/scripts/<name>.sh"`, with
`REPO="$(git rev-parse --show-toplevel)"`. The scripts run in the foreground and
write gate logs to `var/ship/<timestamp>/`. Stop at the first failure and report
it (step 7's format) instead of working around it.

For a dry run, set `DRY_RUN=1` on every script. It still fetches and reads state
and runs the live-site checks, but it prints each merge, push, deploy, commit and
removal instead of running it, and skips the gates. Do not edit `ROADMAP.md` in
a dry run; show the change you would make.

Rules for the whole run:

- Never wrap a script in `timeout`, pipe it through `tail` or `head`, or start it in
  the background with a poll loop. Long gates stream to the terminal and their log.
- Kill a process only by its PID; never `pkill -f`.
- Never switch the main checkout's branch, force-push or rewrite pushed history.
- Before ending the turn, confirm no wait or poll loop you started is still running.
- Never guess what "clean it up" or "go ahead" covers: ask with options.

## 1. Preflight

Run `preflight.sh`. It fails when the checkout is not on `master`, the working tree
is not clean, or local `master` is behind a remote; it fetches `origin` and
`baander-github` and lists every branch with commits not in `master`, with its
size, whether it fast-forwards, and its last commit.

- A failure stops the run. Report the dirty paths; never stash, commit or discard
  them, since they may belong to another session.
- No candidate branches: say so, and ask whether to ship `master` as it stands
  (push, deploy, record) or stop.
- Otherwise ask with AskUserQuestion, `multiSelect: true`, one option per branch
  (up to four; past four, list the rest in the question and let "Other" name them).

## 2. Merge and gates

Run `merge.sh <branch>...` with the chosen branches in the user's order. It
fast-forwards when it can, otherwise merges with `--no-ff`, aborts on a conflict
and prints `SHIP_BEFORE=<sha>`, the pre-landing `master`. Keep that SHA.

Then run `gates.sh "$SHIP_BEFORE"`. It picks the gates from the changed files:
`git diff --check`; for PHP, `php -l`, `make phpstan` on the changed paths and
`composer check:imports`; changed PHPUnit test files through
`php scripts/test.php run backend`; the catalog suites that CI would run for the
change, as described below; and for website sources (the paths of
`.github/workflows/website.yaml`), the render tests, typecheck, `make website-build`
and the Chromium suite. Add `--full` for `make ci` when the user asks for it or the
change touches shared configuration. It prints `SHIP_SITE_AFFECTED=0|1`.

The catalog suites come from
`php scripts/test.php select --base "$SHIP_BEFORE" --head HEAD`, which names the CI
check jobs the change can affect; `build` and `production-image` are always among
them. A suite whose catalog entry lists a selected job runs here, once and with its
default arguments, when two conditions hold: it starts none of the images that CI
builds from the commit (the `application`, `postgres` and `proxy` roles), and this
host meets every requirement its entry names. The script prints every other suite
of a selected job, with the reason, and every selected job that has no catalog
suite, as left to CI. The push's CI run covers them, along with the arguments a CI
job passes that the gates do not, such as the registry's thread and fuzz modes.

On a failing gate, stop: report the gate, its log path and the last error, and
that local `master` holds unpushed merges on top of `$SHIP_BEFORE`. Ask whether to
fix forward or reset local `master` to `$SHIP_BEFORE`; do neither unasked.

## 3. Push

Run `push.sh`. It pushes `master` to `origin` and `baander-github`, reads both
remote refs back and fails on a mismatch. Report the CI runs as started; do not
wait for them.

## 4. Deploy the website

Deploy only when `SHIP_SITE_AFFECTED=1` or the user asks. Otherwise record
"website unchanged, not deployed" and go to step 5.

Run `deploy-site.sh` (`--skip-build` when step 2 just built the same commit). It
builds `var/website/` from HEAD, links it to the `martin-juuls-projects/baander`
Vercel project, runs `vercel deploy --prebuilt --prod` from the absolute
`ui/site` path, prints `SHIP_DEPLOYMENT=<url>` and runs `verify-site.sh <sha>`,
which checks:

- the homepage, features, manuals, `/bac/`, `/concepts/`, `/typography/`,
  `/design-system/`, `sitemap.xml` and `robots.txt` answer 200, and a missing page
  answers 404;
- the developer guide's source links name the deployed commit (the build writes
  `github.com/baander-app/baander/tree/<HEAD>` into every manual page);
- `og:image` is `https://baander.app/assets/site/social-card.png`, which answers
  200 as `image/png`.

A failed check after a successful deploy is a finding to report, not a reason to
redeploy blindly.

## 5. Record

`ROADMAP.md` lists open work only. Remove the items the landed range
`$SHIP_BEFORE..<new master>` closes, narrow the ones it leaves open, and add what the
release found open (a gate that did not run, a failed live check), in the house voice
(`prose-fix`), following the
[verified-commit-claims](../verified-commit-claims/SKILL.md) rules. The release's own
record (range, branches, highlights, gate results, the suites and jobs `gates.sh` left
to CI, the deployment URL and live checks, and the CI runs as started) goes in the
step 7 report, not in the roadmap.

If the roadmap changed, commit only `ROADMAP.md`
(`git commit -m "docs(roadmap): update open items after the <date> release" -- ROADMAP.md`)
and run `push.sh` again; otherwise mark the step `[-]` with "no open items changed".

## 6. Clean

Run `cleanup.sh list`. It removes nothing; it lists merged local and remote
branches, worktrees whose branch is merged (with their uncommitted path count),
stopped containers, unused volumes and this worktree's preview.

Ask with AskUserQuestion (`multiSelect: true`) which groups or items to remove,
with "nothing" as an option. Merged branches and clean merged worktrees may be
recommended; containers, volumes, preview data and any worktree with uncommitted
paths are never recommended and need an explicit pick. Remove each picked item
with `cleanup.sh remove <kind> <name>`; the script refuses unmerged branches and
the main checkout.

## 7. Report

Through `ce-noslop`, a checklist with each line's local time (`date` in
Europe/Copenhagen):

```
[x] Preflight   20:41  clean, 2 branches chosen
[x] Merge       20:43  5593a95db..3a4edf2ae (ff: feat/x, merge: fix/y)
[x] Gates       21:02  phpstan, imports, 3 test files, 2 catalog suites (19 left to CI), website build + 412 Chromium checks
[x] Push        21:03  origin and baander-github at 3a4edf2ae
[x] Deploy      21:09  <deployment URL>; 10 pages 200, revision and social card match
[x] Record      21:11  ROADMAP.md 7c1d2e0aa, pushed
[ ] Clean       21:12  removed 2 branches; kept the preview (user's choice)
CI: started on both remotes, not awaited.
```

Mark skipped steps `[-]` with the reason and failed ones `[!]` with the log path.
