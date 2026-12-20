# app:movie:update

Change a movie's metadata. The command does what `PATCH /api/movies/{publicId}` does in the admin API, through the same use case.

## Quick start

```bash
make exec cmd="php bin/console app:movie:update V1StGXR8_Z5jdHi6B-myT --title='Help!' --year=1965"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `public-id` | Yes | The public ID of the movie |

## Options

| Option | Description |
|--------|-------------|
| `--title=TITLE` | The new title; it cannot be empty |
| `--year=YEAR` | The new release year, as an integer |
| `--summary=TEXT` | The new summary |
| `--overview=TEXT` | The new overview |
| `--tagline=TEXT` | The new tagline |
| `--runtime=MINUTES` | The new runtime in minutes |
| `--rating=NUMBER` | The new rating, from 0 to 10 |
| `--original-language=CODE` | The new original language code |
| `--release-date=DATE` | The new release date as `YYYY-MM-DD` |
| `--clear=FIELD` | Clear a nullable field; repeat for several fields |
| `--json` | Print only the result, as the API's `data` payload, in JSON |

## Details

An option that is left out keeps its current value. Supplying a field locks it against automatic metadata updates; the API's `lockedFields` list replaces the lock list in one request. `--clear` accepts `year`, `summary`, `overview`, `tagline`, `runtime`, `rating`, `originalLanguage` and `releaseDate`, and clears the named fields before supplied values are applied.

With `--json` the command prints only the updated movie as the API's `data` object.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Movie updated |
| 1 | No movie has the public ID, or another error occurred; the message says why |
| 2 | The public ID is malformed or a value was rejected |
