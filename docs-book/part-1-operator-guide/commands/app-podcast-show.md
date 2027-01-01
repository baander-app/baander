# app:podcast:show

Show one podcast show with its folder or feed, and how reading the feed goes. It prints what `GET /api/admin/podcasts/shows/{id}` returns in the API. [app:podcast:list](app-podcast-list.md) prints the public IDs.

## Quick start

```bash
make exec cmd="php bin/console app:podcast:show samplePodcastShow0001"
```

## Arguments and options

| Argument or option | Default | Description |
|--------------------|---------|-------------|
| `show` | — | Public ID of the show |
| `--json` | — | Print the show as the API's `data` payload, in JSON, and nothing else |

## Details

`Feed` is the address that the files of the show name, or the one that a member subscribed to. It can hold the key of a subscriber, so do not pass the output on.

The next three rows are for shows that a member subscribed to. `Last read` is when the publisher's server answered last, and `Next reading` when Bånder asks it again. Without a next reading the feed is asked no more, because its publisher took it away or it was not found for 30 days; a [scan of the library](app-library-scan.md) asks once again. `Not reached since` names the day and the reason in brackets:

| Reason | Meaning |
|--------|---------|
| `no_answer` | The server did not answer, or answered with an error |
| `not_found` | Nothing is at the address |
| `gone` | The publisher took the podcast away |
| `refused` | The server refused, such as for a key that is no longer valid |
| `not_public` | The name leads to no public address |
| `no_podcast` | What is at the address is no podcast |
| `too_large` | The answer is larger than 32 MiB |

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Show printed |
| 1 | No show has the public ID |
| 2 | A malformed public ID |
