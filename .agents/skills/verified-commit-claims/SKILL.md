---
name: verified-commit-claims
description: Use before writing any commit message, pull request body, ROADMAP verification entry or status report that states checks, test counts or results. Keeps every claim tied to a command this session ran, attributes other agents' results, and names what was not verified. Also explains what to do when the commit-claims-guard hook blocks a commit.
---

# Verified commit claims

Commit messages, pull request bodies, roadmap checkpoints and reports are records
people act on. Three disc playback commits claimed checks the committer had not
run (`docs/model-behavior/2026-12-01-unverified-claims-in-commit-messages.md`).

## Rules

- State what the diff does. Describe the change itself, not what it was meant to
  achieve or what you hope it proves.
- Claim only checks you ran in this session, with their real results: the
  command, the count it printed, the failure it showed. A run from before a later
  change, or of a different artifact, is not evidence for this commit; say what it
  ran against.
- Attribute other agents' results or leave them out: "the worker reported 351
  tests passing; not rerun". A worker report, a subagent summary or a CI run you
  did not read is not your verification.
- Name what was not verified and the caveats you know about: a bind-mounted
  binary, a path that never met real FFmpeg, an image built before the fix.
- Do not phrase intent as outcome. "Gate", "verified", "drove", "clean",
  "passed" and test counts are results; use them only when a command produced
  them.
- Use the codebase's terms. Invented labels such as "checked types" read as
  claims and mean nothing.

## Before every commit

1. List every claim in the message: counts, named checks, "verified", "built",
   "passed", "clean", "gated", "drove".
2. Map each one to the command you ran in this session and the output line that
   shows it.
3. Fix the message: drop claims with no command, attribute results that came from
   another agent, and add what was not verified.

## The commit-claims-guard hook

`.agents/hooks/commit-claims-guard.py` runs before every Bash call that contains
`git commit`. It reads the message from `-m`, from `-F <file>`, or from a
here-document that writes that file in the same command. It extracts test counts
and named checks (PHPStan, Deptrac, tests, typecheck, ESLint, `make ci`,
`make check`, capability gate, image build, browser check, "verified", "drove").
It then looks for each one in the output of this session's own Bash calls. Worker
reports, assistant prose and subagent runs do not count. A sentence that says the
result was reported by someone else, or was not rerun, is skipped.

When it blocks, it lists each unbacked claim and the reason: no command ran the
check, the last run failed, or the number never appeared in runner output. Then
remove the claim, attribute it, or run the check and commit again. If it cannot
read the message, pass literal `-m` text or `-F` with a literal path.

The hook judges a named check by its most recent run in the session. A
deliberately failing run made after the passing one, such as a mutation check
of the gate, therefore blocks the claim; rerun the passing check before you
commit. A blocked command does not run at all, so a message file that the same
command would have written does not exist afterwards: write it in a separate
call. The hook cannot see omitted caveats or a check that ran against the wrong
artifact; those stay the committer's responsibility.

## Examples from the record

Before: "The worker image passed its capability gate. A PHP process in it drove
Harry Potter Disc 1 to title 1 chapter 17." After:

> Verified on a worker image built from the previous commit plus this Dockerfile
> change. Its runtime binary still had the old parent check and exited at startup.
> With the fixed binary from this commit bind-mounted over it, a PHP process in
> that image drove Harry Potter Disc 1 to title 1 chapter 17. An image built from
> this commit has not run that path.

Before: "Focused backend runs passed 351 and 26 tests, PHPStan and Deptrac passed
on the changed paths." After:

> The worker reported focused runs of 351 and 26 tests and clean PHPStan and
> Deptrac; those were not rerun. The disc input has not run against real FFmpeg.
