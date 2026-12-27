# Move between devices page claim sources

This ledger covers `destinations.php`. `PD` is
[Playback destinations](../../../docs-book/part-1-operator-guide/media/playback-destinations.md) in
the operator guide.

| Page copy | Source and corroboration |
| --- | --- |
| Lead: "You start an album at your desk and want to hear the rest in the kitchen" | Reader framing; no claim about the application |
| Name, summary, description, headline, lead: another browser tab or the desktop and TV app takes over with the song, queue, position and playing state | `PD`, the opening table and "Built-in destinations"; `CONCEPTS.md`, "Playback destination"; `ui/qt/README.md`, "Playback destinations" |
| Move: the menu beside the volume, one entry for each place, films too | `PD`, "Built-in destinations"; `ui/web/src/features/session/components/PlaybackDestinationSelector.tsx` |
| Control and return | `PD`, "Built-in destinations"; `PlaybackDestinationSelector.tsx` ("Return playback to this browser") |
| AirPlay: Safari on a Mac or an iPhone, the system's picker, the same position; the equalizer and the browser's volume do not reach the receiver | `PD`, "AirPlay in Safari" |
| Guide steps, the **Settings conflict** dialog included | `PD`, "Built-in destinations"; `ui/web/src/features/settings/components/PreferenceConflictDialog.tsx` |
| In development: Chromecast and DLNA, what each needs, not tried on a receiver | `PD`, the opening table and "Receivers in development"; `docs-book/part-2-developer-guide/casting-qualification.md`, "Hardware matrix" |
| Limits: open and signed in; a browser nobody has touched can refuse to start; sound processing belongs to the player that plays; about 30 seconds before **Play here anyway**; AirPlay not tried on a physical receiver | `PD`, "Built-in destinations" and "Limits" |

The page computes no figure of its own.
