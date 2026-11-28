# app:episode:intro:set

Correct one episode edition on its file timeline, or record that it has no intro.

## Quick start

```bash
make exec cmd="php bin/console app:episode:intro:set television SEASON_ID EPISODE_ID PLACEMENT_ID --start=490 --end=580 --json"
```

## Arguments

| Argument | Description |
|----------|-------------|
| `library` | TV library public ID or slug |
| `season` | Season public ID from `app:library:intro` |
| `episode` | Episode public ID from `app:season:intro:show` |
| `placement` | File placement public ID from `app:season:intro:show` |

## Options

| Option | Description |
|--------|-------------|
| `--start=SECONDS` | Intro start, including fractional seconds |
| `--end=SECONDS` | Intro end, including fractional seconds |
| `--no-intro` | Record no intro; omit both boundaries |
| `--json` | Print the API data payload as JSON |

## Details

The episode and placement IDs together select one episode in one file edition. Both boundaries must be finite, nonnegative and increasing, and must fit within the file duration. Overlapping intros in a shared file are rejected. Corrections remain available while analysis is disabled and survive later runs. If the file changes during the update, reload the season before retrying.

The [command](../../../src/Catalog/Interface/Console/EpisodeIntroSetCommand.php) and [admin controller](../../../src/Catalog/Interface/Controller/IntroAdministrationController.php) dispatch the same [application use cases](../../../src/Catalog/Application/Service/Intro/IntroAdministration.php). The HTTP routes require an administrator; the console command runs with full authority. Output is JSON with or without `--json`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Operation succeeded |
| 1 | Target not found, conflicting state or execution failure |
| 2 | Invalid input or unsupported library type |
