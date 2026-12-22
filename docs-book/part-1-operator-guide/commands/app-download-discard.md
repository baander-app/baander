# app:download:discard

Discard any member's offline download as an administrator. A queued, preparing or paused download is cancelled with reason `admin`; a ready or fetched download is released, which frees the storage it held so downloads waiting for storage can start. Files already on devices stay there.

## Quick start

```bash
make exec cmd="php bin/console app:download:discard --force <download-public-id>"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `download` | Yes | The download's public ID, as [app:download:list](app-download-list.md) prints it |

## Options

| Option | Description |
|--------|-------------|
| `--force` | Skip the confirmation prompt, which non-interactive runs require |
| `--json` | Print the discarded download as the API's `data` object, in JSON |

## Details

The command is the CLI counterpart of `DELETE /api/admin/downloads/{download}`. It runs the discard immediately in this process, under the download's row lock, so a media worker cannot claim it between the read and the write. A download that had already ended is answered as it stands.

Discarding a download changes the server's copy, not the member's device: a file the desktop app already fetched stays on its disk. [app:download:purge](app-download-purge.md) removes the server's copy of a released download once no worker holds it; the storage accounting is freed at once, because the download no longer holds a file or reservation.

The command asks for confirmation on a terminal. Without a terminal it exits with code 2 unless `--force` is given. With `--json` the object carries the download's `id`, `userId`, `userName`, `video`, `title`, `device`, `state`, `reason`, `sizeBytes`, `ageSeconds` and `createdAt`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Download discarded, or already ended |
| 1 | No download has the public ID, or another error occurred; the message says why |
| 2 | The argument is not a public ID, or there is no terminal and `--force` was not given |
