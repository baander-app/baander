# app:season:intro:show

Inspect each episode edition in a TV season and its current intro decision.

## Quick start

```bash
make exec cmd="php bin/console app:season:intro:show television SEASON_ID --json"
```

## Arguments

| Argument | Description |
|----------|-------------|
| `library` | TV library public ID or slug |
| `season` | Season public ID from `app:library:intro` |

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print the API data payload as JSON |

## Details

The response contains `episodes`. Each row identifies an episode placement, its file, its boundaries and its source. A row with `noIntro: true` is an explicit manual veto. A row without a source has no current decision.

The [command](../../../src/Catalog/Interface/Console/SeasonIntroShowCommand.php) and [admin controller](../../../src/Catalog/Interface/Controller/IntroAdministrationController.php) dispatch the same [application use cases](../../../src/Catalog/Application/Service/Intro/IntroAdministration.php). The HTTP routes require an administrator; the console command runs with full authority. Output is JSON with or without `--json`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Operation succeeded |
| 1 | Target not found, conflicting state or execution failure |
| 2 | Invalid input or unsupported library type |
