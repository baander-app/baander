# app:season:intro:analyze

Request fresh analysis of a TV season whose library has analysis enabled.

## Quick start

```bash
make exec cmd="php bin/console app:season:intro:analyze television SEASON_ID --queue --json"
```

## Arguments

| Argument | Description |
|----------|-------------|
| `library` | TV library public ID or slug |
| `season` | Season public ID from `app:library:intro` |

## Options

| Option | Description |
|--------|-------------|
| `--queue` | Queue the season for the worker instead of running inline |
| `--json` | Print the API data payload as JSON |

## Details

The default runs the season inline and records the job in the monitor. Its response adds `jobId`. `--queue` returns `queued: true`, matching the admin API. A disabled library rejects the request. Manual intervals and manual no-intro decisions survive a rerun.

The [command](../../../src/Catalog/Interface/Console/SeasonIntroAnalyzeCommand.php) and [admin controller](../../../src/Catalog/Interface/Controller/IntroAdministrationController.php) dispatch the same [application use cases](../../../src/Catalog/Application/Service/Intro/IntroAdministration.php). The HTTP routes require an administrator; the console command runs with full authority. Output is JSON with or without `--json`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Operation succeeded |
| 1 | Target not found, conflicting state or execution failure |
| 2 | Invalid input or unsupported library type |
