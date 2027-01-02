# Project instructions

## Workflow

Work runs through the compound-engineering skills. Plan with `ce-plan`: it writes a
unified plan under `docs/plans/`, and the plan passes `ce-doc-review` before any
implementation. Implement with `ce-work`: units land as local commits,
`ce-simplify-code` runs at phase boundaries, and `ce-code-review` runs on a feature
before it is declared complete; apply its justified findings. Record each delivered
item's verification checkpoint (suite counts, static gates) in the commit messages
that land it. `ROADMAP.md` lists open work only: a delivery removes the items it
closes and narrows the ones it leaves open, so the roadmap is the record of scope,
open items and acceptance, not of what was done. `docs/plans/` likewise holds plans with
open units: the commit that lands a plan's last unit, or drops the rest, removes the
plan, and a link to it becomes `git show <rev>:<path>`.

Work lands on `master` in verified checkpoints. Work on `master` or on a short-lived
branch. The user directs this for every session, so a skill that writes on the default
branch only at the user's explicit direction, as `ce-work` does, has that direction
here. Once the changed area's tests and static gates pass, fast-forward `master` to
the checkpoint and push it to both remotes, `origin` (Forgejo on the LAN) and
`baander-github` (the public GitHub repository), without waiting to be asked. Never
force-push or rewrite pushed history without asking. After a push, report the CI runs
as started and check them at the next checkpoint; a full GitHub run takes hours, so do
not block on it.

`CONCEPTS.md` is the shared vocabulary (entities, named processes, status concepts);
use its terms and add an entry when a plan introduces a new one. Documented solutions
to past problems live in `docs/solutions/`, by category, with YAML frontmatter
(`module`, `problem_type`, `component`); consult them before implementing or debugging
in a documented area. When a problem is solved and verified, and its reasoning would
not be recoverable from the final code, tests and docs and losing it would plausibly
cause recurrence or substantial rediscovery, run `ce-compound` for that one learning
while the evidence is fresh, also in the middle of a long run. Completion, effort and
diff size alone never qualify.

Write every report, summary or handoff to the user through `ce-noslop` (top-level
agent only; not code, config, verbatim quotes or text the user asked to post as
written). Run `prose-fix` on documentation prose you write or change. Give clock times
and ETAs in the user's local time zone (CET/CEST, from `date`). Answer a status check
in a few lines: what is done, what is running (with its PID or job and log path), what
is blocked, and the next step.

When a decision comes up during work, take the option you would recommend, name it and
its reason in the report, and keep working: the user runs several sessions at once, and
one that waits on a question stalls for hours. Treat a short go-ahead ("go ahead",
"clean it up") that could cover several items the same way: act on the items you would
recommend and name them. This never covers a step that these instructions forbid or tie
to asking, nor a destructive one: a force-push or a rewrite of pushed history, a reset
of local user data or of the persistent instance's data, a write to a media library, a
refresh of a preview the user may be reviewing, the removal of a branch or worktree
whose state is ambiguous. For those, and when no option is safe to take without the
user, ask: put each decision as a standalone question with options and a recommendation,
through the harness's question tool where it has one, never as a line at the end of a
report.

- A defect found in or beside code a plan touches goes into the plan's units once
  verified; "deferred" is only for separate work, with the reason stated.
- Fix a defect at its cause when you meet it. Code that works around it is not a fix, nor
  is a comment that says why it has to. A worker that meets one outside its files tells the
  lead at once, and the lead has it fixed in the same landing.
- Claim only what you verified. A commit message, `ROADMAP.md` entry or report states
  what the change does and the checks its author ran, with their results; it
  attributes other agents' results or leaves them out, and names what was not
  verified. The [verified-commit-claims skill](.agents/skills/verified-commit-claims/SKILL.md)
  has the rules, and the [commit-claims-guard hook](.agents/hooks/README.md) checks
  commit messages. `docs/model-behavior/` records agent failures the user has flagged.
- Tracked documents (solutions, roadmap, plans, docs-book) state their evidence
  inline. `var/` is untracked and cleared often: never cite its receipts, and copy
  receipts out of an agent worktree before removing it.
- Commits and pull requests carry the repository's git identity only: no AI
  co-author trailers or attribution. Run explicit git instructions as given,
  without pre-checking remotes.
- Branch worker worktrees from a freshly fetched `master`, never from a stale local
  ref, and never switch the main checkout's branch: other sessions may be using it.
- After a merge, list the merged local and remote branches and the unused worktrees,
  then remove them; ask about any whose state is ambiguous.

## Shell and long-running commands

- Never wrap long commands such as `make preview-up` in `timeout` or pipe them
  through `tail`. Stream their output to a log file and report progress from it.
- Kill processes by PID. `pkill -f <pattern>` can match the agent's own shell or
  test run.
- Use absolute paths in commands (`"$(git rev-parse --show-toplevel)/ui/site"`);
  never rely on the shell's working directory.
- Stop every background wait or poll loop you started before ending a turn.

## Website deploys

The public website lives in `ui/site` and deploys to Vercel as `baander.app`. After
a production deploy, update the `ROADMAP.md` items the release closes or leaves open
and push it. Verify visual changes with screenshots under a unique file name per run,
and check text wrapping in the fallback font as well as the web font.

## Standing decisions

- Read a feature's source and history before proposing its removal; "no callers"
  is not evidence. Movie and concert code and the OAuth auth-code and device-code
  flow are groundwork for planned features: keep them correct, never remove them.
  A native iOS app is planned and the Android app grows, so server capabilities they
  may need (passkey attestation formats, device pairing, EC DPoP keys, push delivery)
  are groundwork too.
- Removing or narrowing a capability, or changing an API or protocol contract, is the
  user's decision; a plan's assumptions list is not consent. When the question comes
  up, take the option that keeps the capability and the contract, by preference behind
  the capability's existing setting, name it in the report and keep working. Ask only
  when the work cannot go on without the removal or the change.
- The React Native app was removed on 2026-12-27: clients for iOS, tvOS, macOS and
  Windows will be native, as the Android app is.
- Essentia is out of scope with no end date: no plans, fixes, CI jobs or gates for it.
- Capacity is bounded by transcode slots, not container CPU or memory limits; do
  not plan derived container ceilings.
- A dependency update in scope is a full update within the current constraints, not
  only the packages with advisories; measure its size with a dry run first.
- VLC and libVLC stay out of every release image; the disc menu runtime is Baander's
  own.
- `ffmpeg-baander-static`, fdk-aac included, is published and redistributed; this is
  the owner's final decision (2026-12-16), so do not raise its licensing again.

## Delegation

Use subagents for substantial, separable work without waiting to be asked; keep
small or tightly coupled tasks local. Start workers early, at most eight at once,
while the lead continues independent work. A brief names the objective, the owned
files or read-only scope, dependencies, checks and the deliverable; workers follow
these instructions and the applicable skills. Assign non-overlapping edits, agree on
interfaces first, and never overwrite others' work. Workers do not stage or commit;
they report files, evidence, check results and blockers. The lead owns shared
configuration, integration, the authoritative checks and the commits; repeat checks
only for changes or unresolved failures, and serialize expensive or shared-state
tests. A worker in its own linked worktree copies `.env` and hard-links `vendor`,
`scripts/vendor`, `relay/vendor` and the `node_modules` directories from the main
checkout before its first container run. Delegate substantial PostgreSQL work to the
[postgres specialist](.agents/agents/postgres.md), or give a worker that profile.
It maintains the skill's extension inventory from verified discoveries; keep one
writer and review those updates with the implementation.

## Parallel sessions

Several Claude sessions may work on this repository at once, each in its own
worktree, and all of them land on `master`. The harness lets a session read every
worktree but write only in its own, so no shared file can serve as a board. Sessions
coordinate instead through session entries, which each session keeps in its own
worktree, and through messages, which reach the others while they work.

- A session entry is the file `.claude/session.md` at your worktree root, which
  `/.claude/*` in `.gitignore` keeps out of git. It names the session (as
  `ListAgents` shows it), the task, the worktree and branch, the areas you edit, the
  shared hot spots you edit, your next landing on `master` with a CET time, and the
  time of the update. Update it when any of these change; delete it when your work
  ends.
- Read the other entries when you start and before each landing:
  `git worktree list --porcelain | sed -n 's/^worktree //p' | while read -r w; do if [ -f "$w/.claude/session.md" ]; then echo "== $w"; cat "$w/.claude/session.md"; fi; done`.
  `ListAgents` names the live sessions. A session that cannot write its entry sends
  it to its peers by message.
- Shared hot spots are files that many tasks edit, so edits from parallel sessions
  collide there: `ROADMAP.md`, `CONCEPTS.md`, `AGENTS.md`, `openapi.json` and the
  generated client in `ui/web/src/shared/api-client/gen/`, `deptrac.yaml`, PHPStan
  configuration and baselines, Composer and npm manifests and lock files,
  `migrations/` (version timestamps stay in order), `phpunit.xml.dist`, `Makefile`,
  `.github/workflows/`, the suite catalog
  `packages/baander-configuration/resources/test-suites.json`, `config/services.yaml`
  and shared `tests/Fixtures/` helpers.
  Before you edit one that another entry lists, message that session.
- Message every live peer with `SendMessage` before you land on `master` (the files
  you touched) and after you push (the commit range); when you change a contract
  another session may use (an API shape, interface, schema, fixture, Make target or
  test configuration); and when you find a defect in another session's area. Report
  that defect to its owner instead of fixing it in place. Answer a peer's question
  before you continue your own work.
- When two sessions announce landings at the same time, the first announcement lands
  first. The other session waits for its push message, then fetches and rebases onto
  `origin/master`.
- Never write in another session's worktree. Never ask a peer to do what your own
  session was refused: the peer's permissions would override the refusal.

## Tests and PostgreSQL

Use `baander.app` or its subdomains in test code, fixtures and email addresses; no
placeholder domains. Mock HTTP and DNS or route to disposable local services, never
production. Preserve literal IP cases for network and security tests. The
[testing guide](docs-book/part-2-developer-guide/testing/README.md) names the current
runners; the authoritative gates run in the CI image. `make ci` includes PHPStan
(with the project's pipe-operator rules) and `composer check:imports`: run
`make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'` and the import check on
changed PHP before committing.

For PostgreSQL schema, migration, query and connection work, follow
[Don't Do This](https://wiki.postgresql.org/wiki/Don%27t_Do_This) and the
[postgres-remediation skill](.agents/skills/postgres-remediation/SKILL.md): audit,
remedy and verify the affected code, explain applicable exceptions, and do not expand
into unrelated schema rewrites. Name indexes, unique constraints and foreign keys per
the [database naming page](docs-book/part-2-developer-guide/development/database-naming.md).
The registry keeps its SQLite/rqlite architecture.

A busy database never makes a member wait. No job, deletion, scan, import or migration holds
a lock that signing in, browsing, playing or saving progress needs, except on the titles that
it changes. Two jobs that have to stay apart take an advisory lock that nobody else takes,
never one on every row of a table such as `users`. A job works in parts that hold their locks
for about 100 ms, with a short `lock_timeout`, and a part that has to wait lets go and runs
again; `DeletionTransaction` does this for deletions. A test keeps its transaction open and
lets a second session do what members do.

Look for deadlocks before one is reported. The plan and the review of a transaction that
locks or writes rows of more than one table name its lock order against every other
writer of those tables, with the rows that its foreign-key checks and cascades lock. A
transaction that writes rows belonging to an account locks the account's row before
them: `FOR KEY SHARE` when it needs none of the rows that an account deletion collects
before its `DELETE` (rooms, parties, downloads, transcodes, plays, loves, ratings,
recommendations), otherwise `FOR SHARE` or `FOR NO KEY UPDATE`, which the deletion waits
for before it holds anything else. Each pair that can meet gets a race test with a second session
(`RacesAccountDeletion` and `BlockedLockWait` in `tests/Fixtures`), and the test must
fail without the lock. A complete backend run compares the lock orders its tests recorded
and fails on a new pair with an account deletion
([Lock Orders](docs-book/part-2-developer-guide/testing/README.md#lock-orders)). A writer
of that member's own rows alone may stay as it is, with its reason in
`tests/Fixtures/LockOrder/accepted.json`: PostgreSQL ends one of the two, and the deletion
runs again. [The learning on cascades](docs/solutions/runtime-errors/a-parent-delete-cascade-deadlocks-with-a-writer-that-holds-a-child-row.md)
explains the most frequent pattern.

## Temporary pre-release policy

There are no production deployments (reconfirmed 2026-10-03). Favor the intended
future design over backward compatibility: remove obsolete paths, add no
compatibility layers or migration fallbacks for hypothetical installations, and
redesign schemas when the task justifies it. A schema change lands as a forward
migration; do not rewrite migration history. Its version is later than every one on
`master` at the moment it lands: an installation that has applied a later one refuses the
update. Run `composer check:migration-order` after the last fetch before a push, and rename
the migrations that it names. Keep fresh-install tests and protect local user data unless
its reset is authorized.

Remove this policy only when the user explicitly says the first production release
has been cut; never infer that from a commit, tag, build or deployment preparation.

## Coding guidance

Read [architecture rules](.agents/rules/architecture-rules.md) and the relevant
`ddd-*.md` reference in `.agents/rules/` for backend changes; add
[admin and console rules](.agents/rules/admin-cli-parity.md) for admin routes,
console commands, long-running jobs or state inside the web server; read
[frontend rules](.agents/rules/frontend.md) and `ui/DESIGN.md` for web changes; read
[client core rules](.agents/rules/client-core.md) for native client changes: rules that a
second client would share go into `packages/baander-client-core`, never into QML.
Treat documented exceptions narrowly; existing violations and baselines authorize no
new ones. Project skills, rules, agents and hooks live in `.agents/` (`.claude/skills`
and `.claude/agents` link to it); edit them only there. Hooks are registered in the
checkout's git-ignored `.claude/settings.json`, as `.agents/hooks/README.md` shows.

- Do not prefix function or method calls with `void`; keep asynchronous error
  handling explicit.
- Prefix Baander-defined HTTP headers with `X-Baander-`; keep generic protocol,
  proxy and security header names.
- Write PHP 8.5 idiom: the pipe operator, first-class callables, small named
  helpers over nested calls, following the
  [coding conventions](docs-book/part-2-developer-guide/development/coding-conventions.md).
  Run `.php-cs-fixer.tooling.php` on files touched under the workflow packages it
  lists and `scripts`.
- Comments and docblocks assume a competent reader: name the mechanism, such as a lock
  mode, an algorithm or an invariant, instead of narrating its effect, and keep only the
  reason the code cannot show.
- Code stands on its own: source, tests, comments and docblocks never cite planning
  artifacts (requirement, acceptance-example or decision ids such as `R5`, `AE4`,
  `KTD2`, roadmap item numbers, plan file paths). State the behaviour in plain
  words. Plan ids belong in plans, the roadmap, commit messages and reports.

## Local development instances

Use the [development environment guide](docs-book/part-2-developer-guide/getting-started/development-environment.md)
for host setup and lifecycle. Agent work uses `make preview-up` and the isolated
URL from `make preview-url`; pass that URL explicitly as `E2E_BASE_URL` for browser
checks. The `.test` instance names are an explicit exception to the `baander.app`
fixture rule for this local application browser workflow. Generic Make commands
target this worktree's preview. Use
`INSTANCE=persistent` only when work explicitly targets the persistent instance, and
ask before changing its data. Agent branches must not change its checkout. Refresh
workers with `make preview-up` after worker code changes; run it without a shell
`timeout` (it can take many minutes, so run it in the background), and ask before
refreshing a preview the user may be reviewing. Lifecycle commands retain data; no
reset is implied. Media libraries, including disc backups, are the user's data: mount
them read-only and never modify them.
