# app:reading:list

List the publications of every reading library, the issues of one publication, or the files of one issue. The other `app:reading:*` commands take the public IDs it prints. It shows what `GET /api/reading/publications`, `GET /api/reading/publications/{id}/issues` and `GET /api/reading/issues/{id}` return in the API.

## Quick start

```bash
make exec cmd="php bin/console app:reading:list"
```

The issues of a publication, newest first:

```bash
make exec cmd="php bin/console app:reading:list --publication=samplePublication0001"
```

One issue with its files:

```bash
make exec cmd="php bin/console app:reading:list --issue=sampleIssuePublicId01"
```

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--publication` | — | List the issues of the publication with this public ID, newest first |
| `--issue` | — | Show the issue with this public ID and its files. Not together with `--publication` |
| `--query` | — | Only publications whose title contains this text |
| `--library` | — | Only publications of the library with this public ID |
| `--page` | `1` | The page of the list, counted from 1 |
| `--limit` | `50` | Rows per page, between 1 and 100 |
| `--json` | — | Print the list or the issue as the API's `data` payload, in JSON, and nothing else |

## Details

An issue is listed while one of its files is there, and a publication while it has such an issue. `--issue` also shows an issue whose files are all gone, with the state `unavailable`.

The first file in the table of an issue is the one the apps show: a file that is there comes before one that is gone, a readable one before the others, then one with a text layer, then the larger one. The kind of an issue is `magazine` for a PDF and `comic` for an archive of pictures. The state of an issue is that of this file:

| State | Meaning |
|-------|---------|
| `readable` | The pages can be shown |
| `damaged` | The file cannot be read, has no page, or passes the limits for reading it |
| `encrypted` | The file opens only with a password |
| `unsupported` | The server that imported the file cannot open such files safely |
| `unavailable` | The last scan found none of the files |

With `--json`, an issue carries the reading state of a member who has read nothing, because no member is signed in at the console, and `canDownload` is `true`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | No publication or issue has the public ID, or the publication has no issue whose file is there |
| 2 | A malformed public ID, `--publication` together with `--issue`, or `--page` or `--limit` out of range |
