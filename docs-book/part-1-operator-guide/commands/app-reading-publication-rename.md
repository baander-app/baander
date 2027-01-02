# app:reading:publication:rename

Rename a publication, or set the direction it is read in or its language, for good. The command does what `PATCH /api/admin/reading/publications/{id}` does.

## Quick start

```bash
make exec cmd="php bin/console app:reading:publication:rename samplePublication0001 'Sample Weekly'"
```

A comic that is read from right to left:

```bash
make exec cmd="php bin/console app:reading:publication:rename samplePublication0001 --right-to-left"
```

A magazine whose language the server did not find:

```bash
make exec cmd="php bin/console app:reading:publication:rename samplePublication0001 --language=is"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `publication` | Yes | The public ID of the publication, from [app:reading:list](app-reading-list.md) |
| `title` | No | The new title. It can be left out when a direction or a language is given |

## Options

| Option | Description |
|--------|-------------|
| `--right-to-left` | The publication is read from right to left |
| `--left-to-right` | The publication is read from left to right. Not together with `--right-to-left` |
| `--language` | The [language](../media/reading.md#languages) of the pages as its ISO 639-1 code of two letters, such as `da`. An empty value, `--language=`, gives the publication back to the server, which looks for the language again in the background |
| `--json` | Print the publication as the API's `data` object, in JSON, and nothing else |

## Details

The new title, the direction and the language stay when the library is scanned again. Files on disk keep their names, and new files that carry the old title in their name still join this publication. The direction stays also when a new comic says something else of itself.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The publication was renamed, or its direction or language was set |
| 1 | No publication has the public ID |
| 2 | The public ID is malformed, the title is empty or has a control character, the language is no known code, nothing to set was given, or both directions were |
