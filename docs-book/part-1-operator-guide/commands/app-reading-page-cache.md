# app:reading:page-cache

Show how many pages of magazines the server keeps as pictures and how much space they take, or delete them.

## Quick start

```bash
make exec cmd="php bin/console app:reading:page-cache"
```

The answer names the pages, their size and the limit:

```text
The cache holds 312 pages with 160.0 MiB of at most 5 GiB.
```

Delete every picture:

```bash
make exec cmd="php bin/console app:reading:page-cache --clear"
```

## Options

| Option | Description |
|--------|-------------|
| `--clear` | Delete every picture, without asking |

## Details

The server draws a page when somebody opens it, together with the pages around it, and keeps the pictures in `page-pictures` under `CONVERT_STORAGE_PATH`. The magazine files in the library stay as they are, and nothing is lost by clearing: the next reader of a page waits a moment while it is drawn again. Someone who reads meanwhile is not disturbed.

You rarely need `--clear`. When the pictures pass the limit, the media worker deletes the ones unread for longest until 90 percent of the limit is left. The limit is the server setting [`reading.page_cache_gib`](../configuration/server-settings.md#settings-reference), 5 GiB unless you change it:

```bash
make exec cmd="php bin/console app:settings:set reading.page_cache_gib 20"
```

A lower limit takes effect after the next pages are drawn. [app:transcode:cache-sweep](app-transcode-cache-sweep.md) does not touch these pictures.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The numbers were shown, or the pictures were deleted |
