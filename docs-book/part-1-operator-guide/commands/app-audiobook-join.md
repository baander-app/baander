# app:audiobook:join

Join two audiobooks that are one, for example when its halves lie in folders with different names. The files of the second book move into the first, and the second is removed. The command does what `POST /api/admin/audiobooks/{id}/join` does.

## Quick start

```bash
make exec cmd="php bin/console app:audiobook:join keptAudiobook00000001 joinedAudiobook000001"
```

Without a terminal, for example in a script:

```bash
make exec cmd="php bin/console app:audiobook:join keptAudiobook00000001 joinedAudiobook000001 --force"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `book` | Yes | The public ID of the audiobook that stays |
| `joined` | Yes | The public ID of the audiobook to join into it and remove |

## Options

| Option | Description |
|--------|-------------|
| `--force` | Join without asking; required when no terminal is attached |
| `--json` | Print the joined audiobook as the API's `data` object, in JSON, and nothing else |

## Details

On a terminal the command names both books and asks before it joins them. Files on disk stay as they are. A rescan keeps the files together, whatever folders they are in and whatever their tags say, and a new file beside them joins the book too.

The folders play one after the other in the order of their names, and the first one says what the book is, except in the fields that an administrator [corrected](app-audiobook-correct.md) in the book that stays. Corrections of the removed book are lost.

Members keep [their place](../media/audiobooks.md#where-members-stopped). The joined book is finished for the members who finished both.

Both books must be in one library. [app:audiobook:split](app-audiobook-split.md) takes files out again.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The audiobooks were joined |
| 1 | No audiobook has one of the public IDs, or the operator declined |
| 2 | A public ID is malformed, both name one book, the books are in different libraries, or no terminal is attached and `--force` was not given |
