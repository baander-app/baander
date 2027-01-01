# app:library:delete

Delete a media library. The command runs the same use case as deleting a library in the admin panel (`DELETE /api/libraries/{id}` in the API).

## Quick start

```bash
make exec cmd="php bin/console app:library:delete my-music"
```

Without a terminal, for example in a script:

```bash
make exec cmd="php bin/console app:library:delete my-music --force"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `library` | Yes | The library's public ID or slug |

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--force` | — | Delete without asking. Required when no terminal is attached |

## Details

Deletion cannot be undone. The database removes the library's albums and their songs, its movies, its file index and the users' access grants with it. The media files on disk stay where they are, except those of a [library that Bånder keeps itself](app-library-create.md#libraries-that-bånder-keeps-itself): its folder goes with all files once the library is gone. A folder that stayed because the server stopped in between goes when the next such library is created or deleted. A worker then deletes the covers and artwork that Bånder stored for the library.

The titles go in short steps with pauses between them, so that the web server keeps answering when the library is deleted in the admin panel. Members go on signing in, browsing and playing meanwhile; only someone who uses one of the titles that go may wait for a moment. Albums, movies, series, issues, books and episodes disappear one after another until the library itself goes. A large library takes minutes. What members had of its movies and episodes, such as their positions, goes too, unless another library has the same file.

A scan of the library that runs when the deletion begins stops, and no other one starts until it ends. If the deletion is interrupted, for example by a restart, the library is still there with the titles that were left; deleting it again removes the rest. When something else uses the library all the time, the command gives up after a minute, says so and exits with code 1, and deleting again goes on as well. After a restart the library counts as being deleted for up to 15 minutes, in which a scan is refused; [`app:library:scan`](app-library-scan.md) with `--release --force` ends that at once.

On a terminal, the command asks before it deletes; answering no leaves the library as it was. Without a terminal and without `--force`, the command deletes nothing and exits with code 2. In the API, only admins may delete a library.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Library deleted |
| 1 | No library has the public ID or slug, the operator declined, or another error occurred; the message says why |
| 2 | No terminal is attached and `--force` was not given; nothing was deleted |
