# Disc menus page claim sources

This ledger covers `disc-menus.php`. The site README requires each claim about what
Bånder does to be stated in `README.md`, the operator guide or the developer guide.
Rows that once read **gap** named behaviour the documents did not state; the operator guide's
disc menu passage (`transcoding.md:178-185`) now states it, and code and the capture of
2026-12-03 corroborate it.

| Page copy | Source and corroboration |
| --- | --- |
| Name, headline, opening clause of the lead ("A DVD opens with its warnings, an intro and a menu with its own music…") | Reader framing; no claim about application behaviour |
| Lead, description, summary: Bånder plays a disc backup's own navigation (warnings, intro, menus) in the browser | `docs-book/part-1-operator-guide/media/transcoding.md:176`: "A disc menu plays the disc's own navigation. The menu runtime captures each warning, transition and menu screen, and the media worker encodes each as a short video" |
| Lead, description and tour: buttons chosen with the arrow keys, Enter or space, the pointer, and a direction pad on touch screens | `transcoding.md:178-185` (the **Disc menu** button, the keys, the pointer, the direction pad, menu links, titles starting in the player, Esc and the close button). Corroborated by [Disc menu overlay](../../web/src/features/catalog/components/DiscMenuOverlay.tsx) (`MENU_KEYS`, `onPointerMove`/`onClick` on the frame, `DirectionPad` under `any-pointer: coarse`); seen in the capture (arrow keys and Enter) |
| Tour "Open the disc": a movie from a disc backup has a **Disc menu** button beside **Play** | `transcoding.md:178-185` (the **Disc menu** button, the keys, the pointer, the direction pad, menu links, titles starting in the player, Esc and the close button). Corroborated by [Movie detail page](../../web/src/features/catalog/pages/MovieDetailPage.tsx) (the `Disc menu` button for a disc version); seen in the capture |
| Tour: plays each warning, transition and menu screen in the disc's order; **Skip to menu** during an intro | `transcoding.md:176`: "…so **Skip to menu** appears early; the intro is encoded while the first video plays." |
| Tour "Go where the disc goes": a button opens the menu the disc links it to; a button that starts the film, a chapter or an extra plays it in Bånder's player | Menu-to-menu links: seen in the capture (scene selection, chapter groups). Starting a title: `CONCEPTS.md`, Disc menu session ("`content` (the player plays a title the menu started)") and Extra ("also when the disc's menu starts it"). Operator guide: `transcoding.md:178-185`. Playback from the menu was not photographed |
| Guide needs: a server that encodes video and a DVD backup in a movie library; installation from source | Encoding: `transcoding.md:9`: "disc backups need a `transcode` deployment with video slots". DVD backup in a movie library: `transcoding.md:178-179` (an ISO image, or a `VIDEO_TS` or `BDMV` folder, is a disc backup; corroborated by `DirectoryScanner`) |
| Guide steps: All Movies, Disc menu, Skip to menu, arrow keys/mouse with Enter/click, Esc or the close button | `transcoding.md:176` (Skip to menu) and `transcoding.md:178-185`. [Disc menu overlay](../../web/src/features/catalog/components/DiscMenuOverlay.tsx) (`onEscapeKeyDown`, "Close disc menu"); seen in the capture |
| Limit: needs a server that encodes video; otherwise the movie page shows the disc version as unplayable with the reason | `transcoding.md:9`: "on a server that encodes no video, Movie Details shows the disc version as unplayable with that reason" |
| Limit: Linux 6.2 or later with Landlock among the active security modules | `transcoding.md:13-15`: "Disc backups also need a worker kernel with Landlock ABI 3 or newer: Linux 6.2 or later with `landlock` among the active security modules" |
| Limit: Blu-ray menus only on test discs; no real Blu-ray disc tested | `transcoding.md`, "Disc menus": "Blu-ray menus have run only on test discs made for the project; no real Blu-ray disc has been tried, neither its menus nor its titles." |
| Limit: only the disc's picture subtitles; no text subtitles of the disc, no subtitle files beside the backup | `transcoding.md`, "Subtitles": "A DVD or Blu-ray title lists the disc's own bitmap subtitles … Text subtitle streams on a disc title are not listed, and subtitle files beside a disc backup are not offered." |
| Manual link | `transcoding.md`, heading "Disc menus" (`#disc-menus`) |
| Pictures, alternative text and captions | [Capture records](captures.json), scene `disc-menus`. The film appears only in the pictures, their alternative text and captions, from a DVD backup in the project owner's collection. Nothing on the page states or suggests an endorsement |

The first wait for a menu, the ten minutes without input, the count against the account's video sessions
and the parts that the security review of December 2026 left out are in `transcoding.md`, "Disc menus"
and "Video sessions per user", and no longer on the page.

The page states no Blu-ray menu behaviour (HDMV, pop-up or BD-J) as available. Blu-ray
appears only in the limits. The page gives no computed figure.
