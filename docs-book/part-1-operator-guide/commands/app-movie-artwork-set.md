# app:movie:artwork:set

Set or replace a movie's poster or backdrop from an image file inside the web container. The command does what `POST /api/movies/{publicId}/artwork/{kind}` does when an admin uploads artwork, through the same use case and with the same limits.

## Quick start

Copy the image into the container, then set it as the movie's poster:

```bash
docker compose cp poster.jpg app:/tmp/poster.jpg
make exec cmd="php bin/console app:movie:artwork:set V1StGXR8_Z5jdHi6B-myT poster /tmp/poster.jpg"
```

Use `backdrop` instead of `poster` for the wide image. Print the result as JSON for a script:

```bash
make exec cmd="php bin/console app:movie:artwork:set V1StGXR8_Z5jdHi6B-myT poster /tmp/poster.jpg --json"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `public-id` | Yes | The movie's public ID, as the API and the app show it |
| `kind` | Yes | `poster` or `backdrop` |
| `path` | Yes | A JPEG, PNG or WebP file of at most 10 MB, as a path inside the web container |

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print only the result, as the admin API's `data` payload, in JSON |

## Details

The command reads the file's content to decide its type; the file name and extension do not matter. A file that is missing, unreadable, larger than 10 MB, or not a JPEG, PNG or WebP image is rejected, and nothing changes.

The file is copied into image storage and each upload gets its own path. The movie and its new image are saved together, the movie is pointed at `/api/images/{publicId}/file`, and the artwork field is locked against automatic metadata updates. Only after that save does the command delete the previous uploaded artwork for the same slot; provider artwork and sidecar images are left stored. If the save fails before it commits, the new file is removed and the previous artwork stays.

With `--json` the command prints the new image as the API's `data` object, with `publicId`, `url`, `size` in bytes, `width` and `height`.

To remove artwork, use [app:movie:artwork:remove](app-movie-artwork-remove.md).

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Artwork set |
| 1 | No movie has the public ID, or another error occurred; the message says why |
| 2 | The public ID or artwork kind is invalid, or the file was rejected; the message says why |
