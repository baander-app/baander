# app:reading:page-cache

Show how many pages of magazines the server keeps as pictures and how many books it keeps prepared for reading, with the space they take, or delete them.

## Quick start

```bash
make exec cmd="php bin/console app:reading:page-cache"
```

The answer names the pages and the books, their size and the limit of each:

```text
The cache holds 312 pages with 160.0 MiB of at most 5 GiB.
The cache holds 14 books with 38.2 MiB of at most 5 GiB.
```

Delete every picture and every prepared book:

```bash
make exec cmd="php bin/console app:reading:page-cache --clear"
```

## Options

| Option | Description |
|--------|-------------|
| `--clear` | Delete every picture and every prepared book, without asking |

## Details

The server draws a page when somebody opens it, together with the pages around it, and keeps the pictures in `page-pictures` under `CONVERT_STORAGE_PATH`. It prepares a book when somebody opens it, and keeps the files in `prepared-books` beside them. The files in the library stay as they are, and nothing is lost by clearing: the next reader of a page or a book waits a moment while it is made again. A page that somebody reads at that moment is not disturbed.

You rarely need `--clear`. When the pictures pass their limit, the media worker deletes the ones unread for longest until 90 percent of the limit is left. It does the same with the books, whole books at a time. The limits are the server settings [`reading.page_cache_gib` and `reading.book_cache_gib`](../configuration/server-settings.md#settings-reference), 5 GiB each unless you change them:

```bash
make exec cmd="php bin/console app:settings:set reading.page_cache_gib 20"
make exec cmd="php bin/console app:settings:set reading.book_cache_gib 2"
```

A lower limit takes effect after the next pages are drawn or the next book is prepared. [app:transcode:cache-sweep](app-transcode-cache-sweep.md) touches neither.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The numbers were shown, or the pictures and books were deleted |
