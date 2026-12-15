# Agent hooks

## commit-claims-guard

`commit-claims-guard.py` is a Claude Code `PreToolUse` hook for the Bash tool. It
blocks a `git commit` whose message claims a check, such as a test count,
PHPStan, Deptrac, a typecheck, a capability gate or an image build, when no Bash
command in the committing session ran that check and showed it passing. The
rules it enforces are in `.agents/skills/verified-commit-claims/SKILL.md`.

For a run of `php scripts/test.php run <suite>`, the hook reads the line the command
prints on standard error once the suite returns, such as
`scripts/test.php run backend: passed (exit 0) in 1830.4 s`. A passed line with exit 0
backs a claim, and any other summary line refutes it. A run through the command that
printed no summary line counts as not run. For a browser-check claim, the line counts
only when the suite's catalog entry, or its base suite's entry, lists browser engines.

It needs Python 3 and the standard library only. It exits 0 for every command
that is not a commit and for messages whose claims are backed. It exits 2 with
the reasons on stderr when a claim is unbacked or the message cannot be read
before the command runs. An unreadable transcript or an internal error lets the
command through with a one-line warning.

`.claude/` is ignored by git apart from `skills` and `agents`, so install the
hook by merging this block into the checkout's `.claude/settings.json` (or
`.claude/settings.local.json`):

```json
{
  "hooks": {
    "PreToolUse": [
      {
        "matcher": "Bash",
        "hooks": [
          {
            "type": "command",
            "command": "f=\"$CLAUDE_PROJECT_DIR/.agents/hooks/commit-claims-guard.py\"; [ -f \"$f\" ] || exit 0; python3 \"$f\"",
            "timeout": 30,
            "statusMessage": "Checking commit message claims"
          }
        ]
      }
    ]
  }
}
```

The command exits 0 when the script is missing, for example on a branch cut
before the hook existed; a bare `python3 <missing file>` exits 2, which would
block every Bash call. Run `/hooks` once, or restart Claude Code, so a running
session loads it.

Run the tests with:

```sh
python3 -m unittest discover -s .agents/hooks/tests
```
