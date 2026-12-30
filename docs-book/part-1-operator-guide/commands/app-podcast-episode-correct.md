# app:podcast:episode:correct

Correct the title, date, season, number or description of a podcast episode for good. The command does what `PATCH /api/admin/podcasts/episodes/{id}` does.

## Quick start

```bash
make exec cmd="php bin/console app:podcast:episode:correct samplePodcastEpisode1 --title='The Old Pier' --date=2026-03-01"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `episode` | Yes | The public ID of the episode, from [app:podcast:list](app-podcast-list.md) or [app:podcast:review](app-podcast-review.md) |

## Options

| Option | Description |
|--------|-------------|
| `--title` | The title. It cannot be empty |
| `--date` | The day on which the episode came out, such as `2026-03-01`. It cannot be empty |
| `--season` | The season |
| `--number` | The number of the episode |
| `--description` | The description |
| `--json` | Print the episode as the API's `data` object, in JSON, and nothing else |

## Details

An option that you leave out keeps its field, and an empty one, such as `--season=`, empties it.

After a correction, neither a scan nor new tags change these fields; the other fields still follow the file. `Corrected` in the output names the fields that are fixed.

A show is ordered by dates when the day of each episode is known that members see. The correction of the last uncertain date therefore changes the [order of the show](../media/podcasts.md#the-order-of-the-episodes).

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The episode was corrected |
| 1 | No episode has the public ID |
| 2 | The public ID is malformed, no option was given, the title is empty, the date is no day, a season or number is not between 0 and 99,999, or a text is too long: a description has at most 20,000 characters, a title at most 500 |
