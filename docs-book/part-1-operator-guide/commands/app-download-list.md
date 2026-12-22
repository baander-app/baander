# app:download:list

List every member's offline downloads with their holder, title, device, state, reason, size and age, and show how much download storage is in use against its limit. The command prints what `GET /api/admin/downloads` returns, a route administrators reach. Files already on devices stay there when a download is cancelled or released.

## Quick start

```bash
make exec cmd="php bin/console app:download:list"
```

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the downloads exactly as the API's `data` array, in JSON |

## Details

The default table has one row per download, newest first:

| Column | Content |
|--------|---------|
| Download | The download's public ID, which [app:download:discard](app-download-discard.md) takes |
| Holder | The member's display name and user public ID |
| Title | The title the video plays as, or `-` once the video is deleted or plays as nothing |
| Device | The public ID of the member's device the download is for |
| State | `queued`, `preparing`, `paused`, `ready`, `fetched`, `expired`, `failed`, `cancelled` or `released` |
| Reason | Why it waits or paused, why it failed, or who cancelled it; `-` without one |
| Size | The prepared file's size, the reservation while a conversion is in work, or the source file's size for an Original, with the exact byte count |
| Age | How long ago the download was created |

Before the table the command prints the download storage in use against the `download.storage_limit_gb` limit. The storage in use counts the reservations of conversions admitted to work and the prepared files of `ready` and `fetched` downloads; an Original's file belongs to its library and counts for nothing.

With `--json` the command prints only the API's `data` array. The API's `meta` carries `storageInUseBytes` and `storageLimitBytes`. Running the command changes nothing.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | The downloads could not be read; the message says why |
