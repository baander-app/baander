# Movies page claim sources

This ledger covers `movies.php`. Paths without a directory are in
`docs-book/part-1-operator-guide/media/`; `WEB` is `ui/web/src/features/`.

| Page copy | Source and corroboration |
| --- | --- |
| Lead: "It is Friday evening, and nobody can agree on what to watch" | Reader framing; no claim about the application |
| Name, summary, headline, lead, description: films by poster and title, playing in the browser, going on where the member stopped, choice of quality, sound and subtitles | `README.md`, "Browse and play movies"; `video-matching.md`, "Missing files and member state" (resume positions) |
| Find: filter by title, genre, year and watched state; sort by title, year, rating and date added | `README.md`, "Browse and play movies"; `WEB/catalog/pages/MoviesBrowsePage.tsx` (`SORT_OPTIONS`, the filter form) |
| Find: **Continue Watching** on the movies home page, on another device too | `README.md`, "Browse and play movies"; `CONCEPTS.md`, "Continue Watching"; `video-matching.md`, "Missing files and member state" (the position belongs to the member and the file); `WEB/catalog/components/ViewingRows.tsx` |
| Details: poster, story, length, people; a name opens the person's other credits in the member's libraries | `README.md`, "Browse and play movies"; `library-management.md`, "People and credits"; `WEB/catalog/components/WorkPeople.tsx` |
| Details: a choice of versions, extras in a row of their own | `README.md`, "Browse and play movies"; `video-matching.md`, "Extras and samples"; `WEB/catalog/pages/MovieDetailPage.tsx` |
| Player: a preview picture near the place under the pointer (at most 100 pictures for a film, made after it is first opened), chapters, quality, audio track, subtitles from the file or a file beside it | `README.md`, "Browse and play movies"; `transcoding.md`, "Subtitles"; `docs-book/part-2-developer-guide/development/video-playback-controls.md`, "Cinema controls and presentation choices"; `WEB/catalog/components/MoviePlayerOverlay.tsx`, `CinemaTimeline.tsx`, `CinemaSettings.tsx` |
| Player: the browser reports what it can play; the original file, a copy in another container or a converted stream follows | `transcoding.md`, "How It Works" |
| Titles: title and year from the file or folder name; poster, story and cast from files beside the film or from TMDB with a key in the server's configuration; with a key, every new film is looked up without a further step | `video-matching.md`, "Arrange the files", "Choose providers", "Configure online credentials", "Local NFO metadata and artwork"; `src/Catalog/Application/Service/VideoMatch/VideoMatchRequester.php` |
| Titles: an administrator reviews uncertain matches | `video-matching.md`, "Review and fix a match" |
| Guide: the installer takes the folder with `--media` and `--media-type movie`, also on a later run, creates the library and scans it; the files stay where they are | `docs-book/part-1-operator-guide/getting-started/storage-and-data.md`, "Media folders" and "Add or remove a folder"; `installation.md`, "One-command install"; `deploy/compose/install.sh`, `--help` |
| Guide steps | `WEB/layout/components/SidebarSelector.tsx`; `WEB/layout/schemas/movies-sidebar.ts` |
| Limit: formats that the browser does not play need a server that converts video; a server without conversion gives the reason | `transcoding.md`, "How It Works" (Original, Encoded, Incompatible) |
| Limit: about two 1080p conversions at once on the processor of the reference computer; more with a graphics card | `docs-book/part-1-operator-guide/getting-started/system-requirements.md`, "Reference margins at the default slots": eight software encodes together produced about two seconds of video per second, and with `hevc_vaapi` twelve slots stayed ahead of real time |
| Limit: no poster and only the file's title without a TMDB key or files beside the film | `video-matching.md`, "Configure online credentials" (both keys default to empty; scanning and playback stay available) |
| Limit: TV series are newer and less complete | `README.md`, "Current status"; `STRATEGY.md`, "Video — Movies, TV and Disc Backups" |
| Pictures, alternative texts and captions | [Capture records](captures.json). The film in them is Big Buck Bunny, (c) 2008 Blender Foundation, CC BY 3.0; `THIRD_PARTY.md` lists it |

The page computes no figure of its own.
