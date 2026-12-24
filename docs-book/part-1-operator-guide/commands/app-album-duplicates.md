# app:album:duplicates

List the groups of albums in a library that look like duplicates. The command shows what `GET /api/admin/albums/duplicates` returns, which the Duplicates tab of the admin library page reads.

## Quick start

```bash
make exec cmd="php bin/console app:album:duplicates jazz"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `library` | Yes | The library's public ID or slug, as [app:library:list](app-library-list.md) prints them |

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the groups exactly as the API's `data` array, in JSON |

## Details

The command prints one row per album, with a separator line between groups:

| Column | Content |
|--------|---------|
| Group | The group number, on the group's first row |
| Confidence | How likely the albums are duplicates, as a percentage, on the group's first row |
| Public ID | The album's public ID, which [app:album:merge](app-album-merge.md) takes |
| Title | The album title |
| Year | The release year, or `-` |
| Label | The record label, or `-` |
| Artists | The album's artists, or `-` |

The command reads with full authority, so it searches any library. A library without duplicates prints `No duplicate albums found in the library.`

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | List printed, possibly empty |
| 1 | No library has the public ID or slug, or the duplicates could not be read; the message says why |
