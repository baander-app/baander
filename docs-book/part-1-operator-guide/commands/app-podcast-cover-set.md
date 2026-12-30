# app:podcast:cover:set

Choose the cover of a podcast show from an image file inside the web container. The command does what `POST /api/admin/podcasts/shows/{id}/cover` does when an administrator uploads a cover.

## Quick start

Copy the image into the container, then set it as the cover:

```bash
docker compose cp cover.jpg app:/tmp/cover.jpg
make exec cmd="php bin/console app:podcast:cover:set samplePodcastShow0001 /tmp/cover.jpg"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `show` | Yes | The public ID of the show, from [app:podcast:list](app-podcast-list.md) |
| `path` | Yes | A JPEG, PNG or WebP file of at most 10 MB, as a path inside the web container |

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the show as the API's `data` object, in JSON, and nothing else |

## Details

The command reads the file's content to decide its type; the file name does not matter. The file is copied into image storage, and the original stays where it is. The former cover is deleted after the new one is saved, unless an episode shows it too.

A chosen cover stays when the library is scanned again, whatever pictures the folder and the episodes hold. Episodes without a picture of their own show the cover of their show.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Cover set |
| 1 | No show has the public ID |
| 2 | The public ID is malformed, or the file is missing, too large or no JPEG, PNG or WebP image |
