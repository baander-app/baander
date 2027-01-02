# app:reading:recognize

Have the workers recognize the words of magazine pages that have no text, and show how many issues wait. Comics are left out. [Scanned pages](../media/reading.md#scanned-pages) describes what they do and how long it takes.

## Quick start

```bash
make exec cmd="php bin/console app:reading:recognize"
```

Only look, and start nothing:

```bash
make exec cmd="php bin/console app:reading:recognize --status"
```

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--status` | — | Show how many issues wait, and start nothing |
| `--json` | — | Print the state as JSON, and nothing else |

## Details

You seldom need the command. A round starts after each import and every hour while the setting `reading.recognize_text` is on. The command starts one also while it is off, and that round runs to its end. When a round that looked at pages ends, the search for the [languages](../media/reading.md#languages) of titles begins.

The command queues the round and returns. The workers read a page in each step and let other work pass in between, so a round of many issues takes hours. One round runs at a time: while one does, or when no issue waits, the command starts nothing.

| Line | Meaning |
|------|---------|
| Issues that wait | Issues with a page without text that nobody has looked at. A page of photos counts until then |
| Issues tried again within a day | Their file was away or had changed, or a page took too long |
| Pages with recognized words | Pages that can be searched because of the recognition |

With `--json` the state has these fields: `started`, whether this call started a round; `running`, whether one was running before; `automatic`, the setting; and the three numbers as `waitingIssues`, `putOffIssues` and `recognizedPages`.

To stop a round, cancel its job in the job monitor or with [app:monitor:job:cancel](app-monitor-job-cancel.md). With the setting on, the next import or the next hour starts another. Each page leaves a record in the job monitor; [app:monitor:prune](app-monitor-prune.md) deletes old ones.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | State printed, and a round started where one was due |
| 1 | The database or the queue could not be reached; the message says which |
