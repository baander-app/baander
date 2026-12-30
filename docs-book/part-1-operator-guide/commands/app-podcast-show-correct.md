# app:podcast:show:correct

Correct the title, author or description of a podcast show for good. The command does what `PATCH /api/admin/podcasts/shows/{id}` does.

## Quick start

```bash
make exec cmd="php bin/console app:podcast:show:correct samplePodcastShow0001 --title='Harbour Talk' --author='Nora Ellis'"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `show` | Yes | The public ID of the show, from [app:podcast:list](app-podcast-list.md) |

## Options

| Option | Description |
|--------|-------------|
| `--title` | The title. It cannot be empty |
| `--author` | The author |
| `--description` | The description |
| `--json` | Print the show as the API's `data` object, in JSON, and nothing else |

## Details

An option that you leave out keeps its field, and an empty one, such as `--author=`, empties it.

After a correction, neither a scan nor new tags change these fields; the other fields still follow the files. `Corrected` in the output names the fields that are fixed.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The show was corrected |
| 1 | No show has the public ID |
| 2 | The public ID is malformed, no option was given, the title is empty, or a text is too long: a description has at most 20,000 characters, every other text at most 500 |
