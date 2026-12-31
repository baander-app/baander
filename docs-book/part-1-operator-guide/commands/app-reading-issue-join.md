# app:reading:issue:join

Join two issues that are one. The files, reading positions and bookmarks of the second issue move into the first, and the second is removed. The command does what `POST /api/admin/reading/issues/{id}/join` does.

## Quick start

```bash
make exec cmd="php bin/console app:reading:issue:join keptIssuePublicId0001 joinedIssuePublicId01"
```

Without a terminal, for example in a script:

```bash
make exec cmd="php bin/console app:reading:issue:join keptIssuePublicId0001 joinedIssuePublicId01 --force"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `issue` | Yes | The public ID of the issue that stays |
| `joined` | Yes | The public ID of the issue to join into it and remove |

## Options

| Option | Description |
|--------|-------------|
| `--force` | Join without asking; required when no terminal is attached |
| `--json` | Print the joined issue as the API's `data` object, in JSON, and nothing else |

## Details

On a terminal the command names both issues and asks before it joins them. Files on disk stay as they are, and a rescan keeps the files together.

The issue that stays takes the date, week, number and name that the added files say, where it has none, unless an administrator corrected it. A correction of the removed issue is lost. When a member has read both issues, the later page stays, and the issue counts as read if the member finished either. Bookmarks are all kept: where a member has one on the same page of both issues, one bookmark stays with both notes.

Both issues must be in one library, and a comic cannot join a magazine. [app:reading:issue:separate](app-reading-issue-separate.md) takes a file out again, but the reading positions and bookmarks stay where the join put them.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The issues were joined |
| 1 | No issue has one of the public IDs, or the operator declined |
| 2 | A public ID is malformed, both name one issue, the issues are in different libraries, one is a comic and the other a magazine, or no terminal is attached and `--force` was not given |
