# app:movie:artwork:remove

Remove a movie's poster or backdrop and delete its uploaded image files. The command does what `DELETE /api/movies/{publicId}/artwork/{kind}` does in the admin API, through the same use case.

## Quick start

```bash
make exec cmd="php bin/console app:movie:artwork:remove V1StGXR8_Z5jdHi6B-myT poster"
```

Without a terminal, for example in a script:

```bash
make exec cmd="php bin/console app:movie:artwork:remove V1StGXR8_Z5jdHi6B-myT poster --force"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `public-id` | Yes | The movie's public ID, as the API and the app show it |
| `kind` | Yes | `poster` or `backdrop` |

## Options

| Option | Description |
|--------|-------------|
| `--force` | Remove without asking; required when no terminal is attached |
| `--json` | Print nothing on success, as the admin API answers `204 No Content`; the exit code reports the outcome |

## Details

On a terminal the command asks before it removes anything. Without a terminal and without `--force` it removes nothing and exits with code 2. `--json` does not stand in for `--force`.

The movie is saved without that artwork first, and the artwork field stays locked against automatic metadata updates. When the removed image was uploaded for the movie, the command also deletes its image record, its file and its derived WebP files. Provider artwork and video sidecar images are not deleted. This cannot be undone.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Artwork removed |
| 1 | No movie has the public ID, the movie has no such artwork, the operator declined, or another error occurred; the message says why |
| 2 | The public ID or artwork kind is invalid, or no terminal is attached and `--force` was not given; nothing was removed |
