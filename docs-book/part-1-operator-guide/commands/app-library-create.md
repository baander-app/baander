# app:library:create

Register a new media library. This tells Bånder where to find media files on disk and what type of content to expect. The command runs the same use case as adding a library in the admin panel (`POST /api/libraries` in the API), with the same validation and the same conflicts.

## Quick start

Run from the installed-instance host shell with the `dc` function from
[Install](../getting-started/installation.md#command-context). Paths name locations
inside the application container.

```bash
dc exec web php bin/console app:library:create 'My Music' /media/music music
```

With a custom slug:

```bash
dc exec web php bin/console app:library:create 'My Music' /media/music music --slug my-music-collection
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `name` | Yes | Human-readable library name |
| `path` | Yes | Absolute path to the media directory on disk |
| `type` | Yes | Library type: `music`, `podcast`, `audiobook`, `movie`, `tv_show`, or `publication` for magazines and newspapers in PDF files |

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--filesystem-type` | `local` | Filesystem backend. Currently only `local` is supported. |
| `--slug`, `-s` | Generated from the name | URL-friendly identifier. Omit it to generate one from the name. |
| `--sort-order` | `0` | Sort order for display (lower numbers appear first) |
| `--json` | — | Print only the created library in JSON, as the API's `data` returns it |

## Details

Registration accepts all six type names, but the discovery and ingestion path
currently handles only `music`, `movie`, `tv_show`, `publication` and `audiobook`. Registering a
`podcast` library does not make it ingestible; its scan fails as unsupported. See
[Library management](../media/library-management.md) for the supported import path.

The library path must be accessible from inside the app container. An installation has its [media folders](../getting-started/storage-and-data.md#media-folders) at `/media/<name>`; to use another directory of the host, add it as a media folder first. Check the path first with [app:library:validate-path](app-library-validate-path.md).

The slug appears in URLs and API endpoints. Without `--slug`, the command generates one from the name: lowercased, with each run of other characters replaced by a hyphen. If another library already has the slug, the command creates nothing and fails; give `--slug` in that case.

A library's root cannot lie inside another library's root, contain one, or be the same directory, because a file under both would belong to two libraries. The command creates nothing and fails with a message naming the other library; the API answers `409` with `reason` `root_overlaps` and the other library's slug in `library`. Roots are compared by their real paths, so a symlink to another library's directory is refused too, and as written when the directory does not exist yet. Only whole directory names count: `/data/music2` sits beside `/data/music`, not inside it. To split one collection into several libraries, create them on sibling directories, such as `/data/music/rock` and `/data/music/jazz` without a library on `/data/music`.

A library created in the admin panel grants its creating admin access, so that admin receives the notification when a scan of the library completes. The command has no user to grant: nobody receives the library's scan-completed notifications, and users who are not admins do not see it. Admins see and manage every library either way.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Library created |
| 1 | Another library has the slug, or its root overlaps the path, or another error occurred; the message says why |
| 2 | Invalid input, such as an unknown type, a relative path, a malformed slug, a blank name or a sort order that is not a whole number |

## Tips

- After creating a library, run [app:library:scan](app-library-scan.md) to index its contents.
- You can create several libraries of the same type, such as separate music collections.
