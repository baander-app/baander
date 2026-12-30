# Internet radio

A member who wants a station from home opens **Radio** in the music sidebar and chooses a country. The server then fetches that country's stations from a public directory, and the player plays the one the member picks. This page explains where the stations come from, what the server and the player each do, and what can keep a station silent.

## Find and play a station

The page has three tabs:

- **Countries** lists the countries of the directory with the number of stations in each. Choosing a country subscribes the member to it, and choosing it again ends the subscription.
- **Stations** searches the stations by name or shows those of one subscribed country. Each entry shows the language, format and bitrate that the directory states.
- **Starred** keeps the stations a member has marked with the star. They also stand on the member's music home page.

Subscriptions and stars belong to the member's account, so they are the same in the web app and the [desktop app](../../part-2-developer-guide/development/native-client.md).

The desktop app's TV mode shows the starred stations and those of each chosen country under **Radio**. Its **Search** finds a station by its name among all stations that the server has fetched, including those of a country that only another member has chosen.

Starting a station pauses the music, and starting a song stops the station. The player bar shows the station's name, country and genres, with a button that stops it and the volume. When a station lists several streams, the player tries the most reliable one first, by the directory's own figure, and goes on to the next when a stream fails. If none of them plays, the bar reads **Unavailable**.

## Where the stations come from

Bånder reads the directory of the [IPRD project](https://iprd-org.github.io/iprd/). The first subscription on an installation creates that source, so there is nothing to set up. The web server asks the directory for the list of countries, and the [background workers](../workers/background-work.md) fetch the stations. Both therefore need HTTPS access to `iprd-org.github.io`.

A country's stations are fetched when the first member subscribes to it. Until they arrive, the **Stations** tab says that the server has not fetched them yet. After that, the scheduled job **Sync radio stations** looks every 15 minutes for countries that are due; the IPRD source is due every six hours. A sync that failed is tried again on the job's next run. Countries that nobody subscribes to are not fetched.

An administrator reads the fetched stations under **Admin → Radio**, and pauses the job or changes its time on the admin **Scheduler** page. On the console:

| Command | Use |
|---------|-----|
| [app:radio:sync](../commands/app-radio-sync.md) | Fetch the stations of every subscribed country, or of one country, now |
| [app:radio:country:list](../commands/app-radio-country-list.md) | List the directory's countries with their codes |
| [app:radio:station:list](../commands/app-radio-station-list.md) | List the fetched stations |
| [app:radio:source:create](../commands/app-radio-source-create.md) | Add a source with an address and a schedule of its own |

## The stream goes to the listener

The server holds the list. The sound does not pass through it: the player connects to the station's own address. Three things follow:

- **The station sees the listener.** It gets the network address of the device that plays, as it would from any other radio player. The web app also loads the stations' logos from the addresses in the directory, as soon as it shows a list or a member's starred stations.
- **HTTPS admits HTTPS only.** A web app opened over HTTPS plays no station that streams over plain HTTP, because the browser would mix a protected page with an unprotected stream.
- **The server cannot repair a stream.** It neither converts nor stores a station's sound, so a format the browser does not play stays silent in that browser.

## Limits

- A station plays on the device where it was started. It does not move to another [playback destination](playback-destinations.md), and a [jam](watch-parties.md) cannot play it.
- In the web app the [equalizer](../../part-2-developer-guide/contexts/user-preference.md) and the other sound processing do not apply to a station; the volume does.
- Bånder does not record stations and shows no program or song titles.
- A sync adds new stations and updates the ones it knows. It removes none, so a station that has closed or left the directory stays in the list.
- The [Subsonic-compatible API](subsonic-api.md) offers no radio.
