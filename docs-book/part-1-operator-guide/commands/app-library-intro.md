# app:library:intro

Read or change intro analysis for a TV library. Analysis starts disabled.

## Quick start

```bash
make exec cmd="php bin/console app:library:intro television --enabled=true --json"
```

## Arguments

| Argument | Description |
|----------|-------------|
| `library` | TV library public ID or slug |

## Options

| Option | Description |
|--------|-------------|
| `--enabled=true\|false` | Change the analysis switch; omit to read it |
| `--json` | Print the API data payload as JSON |

## Details

Enabling marks existing seasons due for analysis. Disabling stops new analysis; stored decisions remain available for playback and correction. The response contains `enabled` and `seasons`, whose public IDs are accepted by the season commands.

The [command](../../../src/Catalog/Interface/Console/LibraryIntroCommand.php) and [admin controller](../../../src/Catalog/Interface/Controller/IntroAdministrationController.php) dispatch the same [application use cases](../../../src/Catalog/Application/Service/Intro/IntroAdministration.php). The HTTP routes require an administrator; the console command runs with full authority. Output is JSON with or without `--json`.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Operation succeeded |
| 1 | Target not found, conflicting state or execution failure |
| 2 | Invalid input or unsupported library type |
