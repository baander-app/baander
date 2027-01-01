# Product

<!-- impeccable:product-schema 1 -->

This file holds the product facts that design work must respect. It points to the
documents that own the detail: [STRATEGY.md](STRATEGY.md) for direction,
[README.md](README.md) for what works today, [ROADMAP.md](ROADMAP.md) for open work and
[CONCEPTS.md](CONCEPTS.md) for terms. Visual rules are in [ui/DESIGN.md](ui/DESIGN.md)
and [ui/ICON-GUIDE.md](ui/ICON-GUIDE.md).

## Platform

adaptive

## Users

**Primary: the host who also listens** (owner, 2026-12-24). One enthusiast runs the
server on a computer they control and is also its main listener and viewer. They own a
large collection of music and movie files. The apps may assume a knowledgeable user.
As a listener, this person wants to find something in the collection and play it. As a
host, they connect libraries, follow scans and jobs, correct metadata and decide who
gets access.

**Secondary: household members and guests.** They have their own accounts on the host's
server and see the libraries the host shares with them. On a television, several members
can share one device. Where their needs conflict with the host's, the host's come first.

**Tertiary: developers** who extend Bånder or integrate with its API.

The public website and the operator manual address the person deciding whether to host.

## Product Purpose

Bånder is a self-hosted media server. It turns a person's own music and movie files into
a library they can browse and play, on hardware they control.

Playback reliability comes first. STRATEGY.md sets these targets, which are not measured
results:

- Music starts in under 200 ms; movies, TV and disc titles start in under 10 seconds.
- Failed or stalled plays are rare enough that a household never notices them.
- Search answers in under 100 ms at the 95th percentile.

## Positioning

"The self-hosted media server with a UX worth switching for" (STRATEGY.md). The strategy
claims no single differentiating feature; it claims doing everything well. Owning the
server does not set Bånder apart, because other open-source servers offer that too.

Mechanisms that support the claim:

- DVD and Blu-ray backups play with the menus authored on the disc, through Bånder's own
  disc menu runtime. Blu-ray menus have run only on test discs made for the project.
- Playback moves between browsers signed in to the same account, with the song, queue,
  position and playing or paused state.
- Equalizer and audio processing settings belong to the account. The web player and the
  native client read the same ones.
- Bånder has its own codec library, Bånder Audio Core, with published measurements.

## Operating Context

| Surface | Path | State |
|---|---|---|
| Web app, including administration | `ui/web` | The most complete client. Runs in desktop and phone browsers. |
| Public website and manuals | `ui/site`, `docs-book` | Live at baander.app. Static pages that work without an account or a server. |
| Native client, desktop window and TV mode | `ui/qt` | Runs on Linux. The macOS and Windows packages have not run on those systems, and the TV box checks on real hardware are open. |
| Android app for phones, tablets and Android TV | `ui/android` | Plays music, radio, films, series, audiobooks and podcasts online. It has run on emulators only and is not released yet. |
| iOS, Apple TV and HarmonyOS apps | none yet | Planned. |

The platform is `adaptive` because one product spans these systems. The web app and the
website are still browser surfaces: judge them by web conventions, not by iOS or Android
ones. Native clients share their rules through `packages/baander-client-core`, so a
screen draws and navigates but does not decide domain rules.

Input differs by surface: mouse, keyboard and touch in the web app; a TV remote, a
gamepad or a keyboard and mouse in TV mode.

The main workflow has four stages: connect a library, scan it, let background workers
build the catalog, then browse and play. A finished scan means that the files were
found; catalog work may still be running.

## Capabilities and Constraints

- **Pre-release.** The developer uses Bånder daily on their own instance. There are no
  production deployments.
- **Music and movies** are the main workflows. TV and disc backups are newer and less
  complete. Concerts do not work yet.
- **Magazines and newspapers** in PDF files and **comics** in CBZ, CBR, CB7 and CBT files are
  read in the web app, the desktop app and the Android app on phones and tablets.
- **EPUB books** without copy protection are read in the design of their publisher, in the
  web app, the desktop app and the Android app on phones and tablets.
- **Audiobooks** play in the web app, the desktop app and the Android app on phones and
  tablets, with chapters, speed and a sleep timer.
- **Podcasts** play in the same apps, from feeds that members subscribe to and from episodes on
  the disk. The server fetches the episodes of feeds and looks for new ones.
- **Smart playlists** store their rules but do not evaluate them, so they select no music.
- **Casting.** Safari offers AirPlay through the system's own picker; it has not been
  tried on a physical receiver. Chromecast and DLNA are in development, and the published
  images do not offer them: Chromecast needs a web build of one's own with a registered
  receiver application, DLNA a companion built from source.
- **Language.** The interface is in English only. Content names can be in any script,
  including Cyrillic, Thai, Burmese, Chinese, Japanese and Korean.
- **External services are optional.** Automatic metadata synchronization and lyrics
  fetching are off by default.
- **Appearance.** A user chooses one of four moods and one of eight accents, so every
  screen must work in all 32 combinations.
- **Unfinished code can be groundwork.** Capabilities for movies, concerts and native
  apps stay even when nothing calls them yet. Ask the owner before removing or narrowing one.

## Brand Commitments

- **Name.** Write Bånder in all text that users read. Baander appears only in code and
  domains.
- **Marks.** The logo is `ui/web/public/logo.svg` and the favicon is
  `ui/web/public/favicon.svg`.
- **Voice.** Plain and specific, in sentence case, without emoji or exclamation marks.
  The Writing section of `ui/DESIGN.md` has the full rules.
- **Claims.** Every claim in public copy has a source in shipped code, maintained
  documentation or a recorded measurement. Planned features are described as planned.
  Presentation copy names no competing product.
- **Free and open source.** First-party code is under Apache-2.0, with package-specific
  exceptions in [THIRD_PARTY.md](THIRD_PARTY.md). There is no paid tier, advertising or
  vendor account.

## Evidence on Hand

- **Screenshots** in `ui/site/assets/screenshots/`, in light and dark. Most show a
  fictional sample library; `ui/site/README.md` describes how they are captured.
  `ui/site/features/captures.json` records the commit and date of each capture.
- **Codec measurements** for Bånder Audio Core, published at `/bac/` on the website.
- **Installation checks**, with what each one left unchecked, in the
  [installation guide](docs-book/part-1-operator-guide/getting-started/installation.md#verified).

The repository holds no testimonials, press quotes, case studies or usage numbers. Do not
invent them.

## Product Principles

1. **Content is the interface.** Album art and film posters carry the screen; controls
   stay out of the way.
2. **Playback comes before everything else.** New discovery and social features wait
   while playback misses its targets.
3. **Metadata is part of the product.** Finding, correcting and merging it gets the same
   care as playing it.
4. **Simple by default, powerful on demand.** Batch editing, filters and keyboard
   shortcuts are there for the host who wants them and do not crowd the first view.
5. **The library belongs to its owner.** Bånder needs no account outside the host's
   server and adds no DRM.

## Accessibility & Inclusion

The web app and the website target WCAG 2.2 AA (owner, 2026-12-24). New and changed
surfaces must meet it. This is a target: the repository records no conformance audit.

Known exception, accepted by the owner: a context panel that opens by itself as an
overlay can cover the main content while focus stays behind it (SC 2.4.11). ROADMAP.md
tracks it under "Web app and website".

`ui/DESIGN.md` already requires 4.5:1 contrast for normal text and 3:1 for focus and
input boundaries. The web app also honors the browser's reduced-motion setting.

The Qt client's target (owner, 2026-12-24): every action works from the keyboard with
visible focus, and the shared controls tell a screen reader their name, role and state.
`ui/qt/README.md` describes how it does that and what checks it.

Native apps for phones, tablets and TVs have the Qt client's target. Every action works from
a keyboard with visible focus, and on a TV from the remote. A screen reader hears the name,
role and state of each control, and can open what opens by pressing and holding. Text follows
the person's size up to 200 % without cutting a word of the app, and nothing moves while the
system's animations are turned off. The tests of the Android app check this on every page that
they draw; `ui/android/README.md` describes how.
