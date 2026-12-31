# Public website

The website publishes the maintained `docs-book/` manuals with a static homepage,
shared design tokens and local Pagefind search. Its reference pages publish four
repository documents as they stand: `STRATEGY.md` at `/strategy/`, `CONCEPTS.md`
at `/concepts/`, `THIRD_PARTY.md` at `/licensing/` and `deploy/preset/README.md`
at `/deploy/`. Its design system pages under `/design-system/` publish the rules of
`ui/DESIGN.md` and `ui/ICON-GUIDE.md` beside the generated design token values. The
PHP builder writes a complete
artifact to `var/website/`, including `.vercel/output/` for Vercel, and publishes
`deploy/compose/install.sh` at `/install.sh` for the one-command turnkey install.
Serving the site requires no application server, account, database or worker deployment.

## Build and inspect locally

Run these commands from the repository root with PHP 8.5 or newer, DOM, mbstring,
tokenizer, Composer 2.11.1, Node.js 24 and Corepack available:

```bash
composer --working-dir=scripts install --no-interaction --no-scripts --no-plugins
(cd ui/site && corepack yarn install --immutable)
(cd ui/site && corepack yarn playwright install --with-deps chromium)
make website-build
make website-preview
```

Open `http://localhost:4177`. Stop the preview with Ctrl-C. The preview serves the
built files; rebuild after editing a manual, template or asset. A failed build
keeps the previous complete artifact. Build output is disposable; do not keep
credentials or other personal files under `var/website/`.

Each build also writes `sitemap.xml` and `robots.txt` at the site root, so the
sitemap follows every change without a separate step. It lists the homepage, the
features overview, each feature page, the Bånder Audio Core page, the typography
page, the reference pages, the design system pages and every manual page at its
`https://baander.app` URL, and never the 404 page. Each `<lastmod>` is the date of
the newest commit that touched the page's sources:

- **Manual page:** its Markdown file.
- **Reference page:** its source document, its data file in `ui/site/reference/`
  and `ui/site/templates/reference.php`; for the deploy preset page, the whole
  `deploy/preset/` directory, whose example files fill its comparison table.
- **Homepage and Bånder Audio Core page:** the template and the data it renders.
- **Typography page:** `ui/site/templates/typography.php`, `site.css`,
  `typography.css`, the type tokens and `ui/DESIGN.md`.
- **Design system page:** the section's data file, `design-system.php`, the page's
  body template, `design-system.css`, the documents it borrows from and the inputs
  it reads (see [Design system pages](#design-system-pages)).
- **Feature page:** its data file, the feature templates, its pictures and the
  manual pages it borrows blocks from.

Uncommitted edits do not move these dates, and a page whose sources have no commit
yet is listed without one, so publish a build made from a commit.

Every page also carries its search and link-preview metadata, built by
`SearchMetadata` in the website tooling:

- **Title:** the page name, then its chapter or manual, then Bånder, for example
  `app:user:enable — Commands — Bånder`. The middle part is dropped when the
  title would exceed 60 characters.
- **Description:** the page's opening paragraphs before its first subsection, as
  plain text cut at a word boundary within 155 characters. To change a page's
  search snippet, edit its opening paragraph.
- **Breadcrumbs:** the visible breadcrumb starts at the homepage, names the manual and,
  for a page in a fold-out chapter, that chapter, and ends on the page.
  `SiteMenu::parents` places the pages outside the manuals.
- **Structured data:** the same trail appears as schema.org `BreadcrumbList` data,
  next to a `TechArticle` carrying the page's last commit date. The homepage
  describes the site and the software, including the ASCII spelling Baander.
- **Link previews:** Open Graph and Twitter tags point to `assets/social-card.png`.
  The card repeats the homepage headline and hero description, written into
  `scripts/social-card.mjs`, beside the homepage's hero picture, `library`. After
  changing the branding, that picture or that copy, rebuild and regenerate the card with
  `(cd ui/site && node scripts/social-card.mjs)`.

Manual text belongs in `docs-book/`. Homepage text and layout belong in
`ui/site/templates/`, and the text of the feature pages in `ui/site/features/`
(see [Feature pages](#feature-pages)). A reference page's body is its repository
document; the page's title, search description and the short opening shown under
its heading belong in its data file in `ui/site/reference/`. The entries of the
Get started panel with their lines, the picture in the Features panel and the footer's
links belong in `ui/site/menu.php`, where `'phone' => 'button'` marks the entry behind
the header's Install button. The Features panel lists the feature pages by their names,
each with the line in the field `menu` of its data file, 40 characters at most. The
design system pages read their rules and values from their sources; only their
titles, descriptions and openings belong in `ui/site/design-system/index.php`. Site styles and the pictures of the application
belong in `ui/site/assets/`. The build copies shared token CSS, licensed fonts and
the three cassette marks from `ui/web/public/` into `/assets/site/`: the header and
footer show `logo.svg`, `favicon.svg` is the site icon, and the logo page shows all
three. It then builds the [search](#search).

A link in a manual or reference document to a manual page or to one of the four
published documents opens that page on the site, and the build fails when its
`#fragment` names no heading there. A link to any other repository path opens the
file in the source repository. For each rendered page it
also copies the Geist and Noto slices that the page's text reaches first along the
font stack, beyond the shared Latin faces, and links their rules from the page's
head. Search results get one such stylesheet for all indexed text, which the
search script links when it first shows results. Every page preloads the Latin
Geist face, and a page whose text reaches the mono stack preloads the Latin Geist
Mono face too. The published theme places fallback faces after each Geist family:
Arial or Liberation Sans for Geist, with a bold face for the heavier weights and a
Roboto pair behind them for Android, and Courier New or Liberation Mono for Geist
Mono, each scaled to Geist's advance width and line box, so text painted before the
fonts arrive keeps its width and line count. Change token inputs in `ui/design-tokens/`
and regenerate them with its existing build command rather than editing generated
CSS.

The Bånder Audio Core page at `/bac/` reads the recorded CSV and JSON results under
`packages/baander-audio-core/bench/results/`. Its charts and tables share the same
validated records: 55 quality configurations, 33 throughput observations and the
22 rows of the lossless run. The build checks the quality summaries against
their 550 selected per-item observations. It does not run codecs or download a
corpus.

The lossless table shows Bånder Audio Core at its default level 5 and at level 8 beside `flac`
at the same levels, FFmpeg's FLAC encoder at levels 5 and 8, and the FFmpeg and
Apple ALAC encoders. The build accepts exactly the rows the benchmark harness
writes: Bånder Audio Core and `flac` at levels 0 to 8 and the four other encoders, each once.
It refuses an unknown, missing or repeated row and a figure that is not positive,
with a message that names the row. Only the refalac row may lack speed figures,
because the harness does not time it. The run's date,
processor, compiler and reference versions come from the same file, and the
package version comes from `packages/baander-audio-core/CMakeLists.txt`. The build also
accepts the list of four references that `lossless.json` held before the harness
measured Bånder Audio Core; that list has no Bånder Audio Core rows and no run record. The tooling tests
read a made-up run in the harness's shape,
`packages/baander-dev-website/tests/Fixtures/aac-lossless-result.json`.

Capability and methodology text belongs in `ui/site/templates/bac.php`;
review it against the linked package documentation when the codec changes.
Bånder Audio Core source links identify the latest commit affecting the codec package in the
checkout, so website-only commits do not break those links in a local preview.
Measurement commits and dates identify the recorded experiments separately.

PHP examples use PHP's native tokenizer; other declared languages use Shiki.
Mermaid diagrams are rendered during the build, sanitized and packaged as light
and dark SVG images that embed the Latin Geist face. Code and diagrams remain
readable without JavaScript. The build uses the configured `tooling.budgets.website`
deadline, which defaults to 600 seconds; set it in `dev.local.json` when needed.

The pictures of the application are checked in under
`ui/site/assets/screenshots/`, so a website build does not need a running
application. [Pictures](#pictures) describes how they are taken.

Run the rendering fixtures and dedicated site browser suite after building:

```bash
(cd ui/site && node --test scripts/*.test.mjs)
(cd ui/site && corepack yarn test:browser)
```

The suite starts its own disposable static server. It uses a locally routed
`website.baander.app` origin and does not require the application preview. Only
taking pictures needs a preview; see [Pictures](#pictures).

## Search

The build indexes every page but the 404 page with Pagefind. The search loads with the
first opening of its dialog: from the header, from a manual's sidebar, or with `/` or
`Ctrl+K`. On a manual page it starts in that manual and can switch to the whole site.

Each template names its page for the search on its `data-pagefind-body` element:

- `data-pagefind-meta="label"` is the name a result shows beside its title.
- `data-pagefind-filter="part:…"` is the part of the site. `src/search-query.ts` gives
  each part a factor for its rank: the operator manual and the feature pages count for
  more than the command reference and the developer guide. The search does not
  find a page without one of these parts.

Code blocks and picture captions stay out of the index (`UNSEARCHED` in `Command.php`), and
`data-pagefind-ignore` leaves out one more element.

`ui/site/search-answers.php` holds answers written by hand. An answer appears before the
ranked pages when its words are in the question. The words and titles of the answers are also
the spelling list: a word that no page has is searched for as the listed word that is one
letter off. To add an answer:

1. Name the words people type, without question words, the page and place that answers
   them, and one sentence that the page states.
2. Run `make website-build`. The build refuses an address without a page or a heading, a
   sentence over 125 characters and a third answer for the same words.
3. Add the question and its page to the list in `tests/search.spec.ts`, which asks the
   built search every question.

## Feature pages

`/features/` is an overview, and each feature has a page below it: an opening, a
picture, a tour of two to four sections, a short guide, the feature's limits and
links into the manual. The templates hold the layout and the fixed headings; the
text of each page is data:

- `ui/site/features/index.php` holds the overview: its opening and its groups. A
  group has a large picture, its feature pages in order under `pages`, and rows for
  features without a page under `more`, each with one limit and a link to a manual
  page that explains it. The build refuses a row that leads to a console command.
  `outside` lists pages that belong to no group, such as the developers page.
- `ui/site/features/<slug>.php` holds one page, published at `/features/<slug>/`.

`FeaturePages` in the website tooling states the fields of both files. To add a
page:

1. Copy an existing page file to `ui/site/features/<slug>.php` and rewrite it. The
   composed title, `<name> — Features — Bånder`, may be at most 60 characters long,
   and the description at most 155.
2. Add the slug to a group's `pages` in `index.php`. That order is the order of the
   overview and of each page's links to its neighbours.
3. Give each figure a picture or a block of the manual:
   - A picture is named as the capture script names it, with alternative text and
     a caption: `'picture' => 'player-queue', 'alt' => '…', 'caption' => '…'`.
   - A manual block names a manual file and a text that occurs in exactly one
     code block or diagram of it:
     `'manual' => 'part-2-developer-guide/…/x.md', 'contains' => '…'`. The page
     shows the block as the manual renders it, so it changes with the manual.
4. Run `make website-build`. The build reports every problem in the data files at
   once, each under the file that has it.
5. Run the browser suite. The specs read the list of feature pages from the built
   sitemap, so a new page is tested without a change to a spec.

The build also reads the text of every rendered page and refuses the spelling
Baander outside code, commands, paths and addresses.

Three rules apply to the text:

- **Every claim has a source.** A statement about what Bånder does must be stated
  by `README.md`, the operator guide or the developer guide. Correct the document
  first when it is wrong. The commit that adds or changes a page carries the list
  of its claims with the sentence and line that supports each, or the page has that
  list beside it as `<slug>.sources.md`.
- **Limits are on the page.** What the feature does not do goes under `limits`,
  and a feature that is not available yet appears only under `planned`.
- **Registers.** The [house style](../../.agents/skills/prose-fix/references/project-house-style.md)
  names the register of each part: the name, headline and lead use the Jobs
  register, and the tour sections and guide steps the Chen register.

`stability.spec.ts` paints every page in the fallback faces and in Geist. It fails
when a block of text takes a different number of lines, when a line of the first
screen breaks at a different word, or when a one-line link such as a `text-action`
differs in width by 2.5 % or more. A sentence that just fills its line, or a short
link label in the medium weight, can do that. Reword the text; do not change the
CSS.

Its settled-load check also splits each page's HTML. The test server sends the
page up to the middle of the last block on the first screen, waits for the first
paint, then sends the rest, and nothing may move when it arrives. The first paint
lays out only the text received so far, so centred, balanced or baseline-aligned
text can move then, and so can a table sized by its rows or a grid column sized to
its content. Unlike the font comparison, a failure here is fixed in the templates
and CSS. Hold the first paint for such text with a render-blocking marker after it:
`feature.php` sets `$openingEnd` and follows its hero with the `opening-end` span.
Give a table or grid column fixed widths, as `design-system.css` does.

## Pictures

`ui/site/scripts/capture/capture.mjs` takes the pictures of the web application. It signs in to a
preview that holds fictional sample libraries, does what each feature page's guide tells a visitor
to do, and takes each picture twice from one state, in the dark and in the light theme.
`pictures.mjs` beside it writes the files to `ui/site/assets/screenshots/`:

| File | Shown |
|---|---|
| `<name>.webp`, `<name>-light.webp` | the whole picture, as captured |
| `<name>-half.webp`, `<name>-light-half.webp` | the same at half the width |
| `<name>-tablet.webp`, `<name>-tablet-light.webp` | a crop for pages from 641 to 993 px |
| `<name>-phone.webp`, `<name>-phone-light.webp` | a crop for pages up to 640 px, and beside text up to 993 px |

`ui/site/features/captures.json` records each picture: the scene that took it, the newest commit of
the application's source, the date, the size of the smallest text in each view and the SHA-256 of
every file. The build refuses a picture without a record, a file that is not the recorded one, a
missing file and a file over 500,000 bytes, so a picture cannot be edited by hand or retaken in one
theme only. It publishes each file under a name that carries the start of its hash, and the site
sends pictures with a year of cache. A picture that was captured in one appearance only, such as
the TV mode, has no light files and is shown in both.

A template names a picture and includes `screenshot.php`:

    $screenshot = ['name' => 'library', 'alt' => '…', 'loading' => 'lazy', 'place' => 'side'];

`loading` belongs to every picture below the first view. `place` is `side` for a picture beside
text, and is left out for one that takes the page's full width. The browser downloads one theme and
one size; `appearance.js` turns the light sources on or off for a visitor who chose an appearance.

The script refuses a picture whose text would be smaller than 9 px on the narrowest page that shows
it. A step without crops of its own gets the upper left part of its picture; a step with a better
composition returns a rectangle from `phone` and `tablet`, or names a `phoneWindow`, a window as
narrow as a phone in which the application lays the same view out anew. A step marked `film: true` holds a frame
of a film or a wall of posters and is written as lossy WebP at quality 90. Every other file is
lossless, and the whole picture is compared pixel for pixel with what the browser drew.

The script needs ffmpeg with its `libwebp` encoder, Playwright's Chromium and Firefox, and a
worktree preview. To retake the pictures from an empty preview:

1. Generate the sample libraries: 12 artists with 15 albums, 14 films and 3 series, none of them
   real. The films are silent stills of a film's length.

   ```bash
   node ui/site/scripts/capture/sample-library.mjs var/site-capture/library
   node ui/site/scripts/capture/sample-films.mjs var/site-capture
   ```

2. Make them the preview's only libraries. Write `dev.local.json` in the worktree's root with the
   absolute paths of the three directories:

   ```json
   {
       "libraries": [
           { "slug": "music", "name": "Music", "type": "music", "path": "/absolute/path/to/var/site-capture/library" },
           { "slug": "movies", "name": "Movies", "type": "movie", "path": "/absolute/path/to/var/site-capture/films" },
           { "slug": "series", "name": "TV series", "type": "tv_show", "path": "/absolute/path/to/var/site-capture/series" }
       ]
   }
   ```

3. Start the preview, switch off every lookup at an outside service, and scan. A preview keeps what
   was set in it before, and with a provider on the scan would send the sample names out:

   ```bash
   make preview-up
   make exec cmd="php bin/console app:settings:set metadata.auto_sync false"
   make exec cmd="php bin/console app:settings:set lyrics.auto_fetch false"
   for provider in musicbrainz discogs lastfm spotify tastedive coverartarchive tvdb tmdb; do
       make exec cmd="php bin/console app:metadata:provider:set $provider false"
   done
   for library in music movies series; do make exec cmd="php bin/console app:library:scan $library"; done
   ```

4. Add Big Buck Bunny, the one real film, from a copy on this computer, and scan the movies again.
   The Movies page features the film that came last. Its pictures need the credit "Blender
   Foundation | www.blender.org, CC BY 3.0":

   ```bash
   node ui/site/scripts/capture/sample-films.mjs var/site-capture --big-buck-bunny <file>
   make exec cmd="php bin/console app:library:scan movies"
   ```

5. Run the script once. It creates its six sample accounts and then stops, because the two
   development accounts are still there. Delete those; the last administrator cannot be deleted
   before the sample administrator exists:

   ```bash
   make exec cmd="php bin/console app:user:delete admin@baander.test --force"
   make exec cmd="php bin/console app:user:delete user@baander.test --force"
   ```

6. Take the pictures, all or one scene at a time. Scenes of different accounts may run at the same
   time with an `--out` directory each; two scenes of one account may not, because an account plays
   in one place at a time:

   ```bash
   (cd ui/site && corepack yarn playwright install chromium firefox)
   node ui/site/scripts/capture/capture.mjs --base-url "$(make preview-url)" [--scene <name>]
   ```

   `--out <directory>` writes a trial run and its record into that directory. `--revision <commit>`
   names the commit whose `src` and `ui/web` the checkout holds when they are not committed on its
   branch; the script checks that they are the same.

7. Look at every picture in `var/site-capture/contact-sheet.html`, then run `make website-build` and
   the browser suite.

The scenes `reading` and `books` run only when named, against a preview that has one more library
beside the sample libraries: one of magazines with the slug `magazines`, and one of books with the
slug `free-books`. Get the thirteen files that `FREE_BOOKS` in `checks.mjs` names, put them into a
folder, and add it to `dev.local.json` with the type `book`. The books are shown to the second
listener alone, so another library of books may be there as long as that account has no access to it.
Then run:

```bash
make preview-up
make exec cmd="php bin/console app:library:scan free-books"
node ui/site/scripts/capture/capture.mjs --base-url "$(make preview-url)" --scene books
```

Before the first picture the script checks the preview and stops when anything
differs:

- The catalog holds exactly the sample artists, albums and films, and the sample
  libraries are the only libraries.
- The accounts are exactly the sample accounts.
- `metadata.auto_sync`, `lyrics.auto_fetch` and every online metadata provider are
  off, so that no sample name is sent to a metadata or lyrics provider. The scenes
  open no screen that asks one.
- No scan and no background job is unfinished.

The script resets and deletes nothing. It keeps the sample accounts' passwords in
`var/site-capture/accounts.json`, which is untracked; do not commit it. A scene
that needs state, such as a playlist or a device profile, looks for it by name
before it creates it, so a second run photographs the same state.

A window picture shows a 1136 × 710 window at device scale 2. The site's full
column is 1136 px wide, so text in the picture is never scaled up. A crop shows
one part of the window, and a page shows it at no more than half its pixel width.
Lossy WebP blurs small interface text, so only frames of films are lossy.

`ui/site/scripts/capture/qt-client.mjs` takes the pictures of the desktop and TV app
against the same preview. It starts a built client in a private KWin session with a
temporary home folder, so it touches neither your session nor your settings, and it
needs bubblewrap, `kwin_wayland` and PipeWire:

```bash
node ui/site/scripts/capture/qt-client.mjs --base-url "$(make preview-url)" \
    --client <path to baander> --libraries <directory>:<directory> --scene desktop
```

`--libraries` names the directories of the client's own libraries. Run the scenes
`desktop` and `tv` one after the other: each client asks for a sign-in code when it
starts, and the script approves the newest one, which it reads from the preview's
database. `--account <address>` signs in another sample listener. The film picture
needs one who has not begun Big Buck Bunny, because the player says where it resumed.
The TV picture needs the listener of the `movies` scene, the default, after that scene:
it shows the films that the scene began, and the script stops when Big Buck Bunny is not
the first of them.

The disc menus scene photographs a disc backup instead of the sample library, so it
runs only when named, against a preview of its own:

1. Write `dev.local.json` with one movie library, slug `movies`, whose path is a
   folder holding one movie's disc backups, such as its ISO images. The preview mounts
   it read-only at `/media/movies`.
2. Start the preview and switch off every lookup at an outside service before the
   scan: the two settings above and each online metadata provider, so that the disc's
   name reaches no provider. Then scan:

   ```bash
   make exec cmd="php bin/console app:settings:set metadata.auto_sync false"
   make exec cmd="php bin/console app:settings:set lyrics.auto_fetch false"
   for provider in musicbrainz discogs lastfm spotify tastedive coverartarchive tvdb tmdb; do
       make exec cmd="php bin/console app:metadata:provider:set $provider false"
   done
   make exec cmd="php bin/console app:library:scan movies"
   ```

3. Give the movie its title, its year and a poster, because no provider is asked for
   them. The poster is a frame of the disc's own menu:

   ```bash
   make exec cmd="php bin/console app:movie:update <public id> --title=\"Harry Potter and the Sorcerer's Stone\" --year=2001"
   make exec cmd="tee /tmp/disc-poster.jpg" < var/site-capture/disc-poster.jpg > /dev/null
   make exec cmd="php bin/console app:movie:artwork:set <public id> poster /tmp/disc-poster.jpg"
   ```

4. Delete the two development accounts as in step 5 above, then run
   `node ui/site/scripts/capture/capture.mjs --base-url "$(make preview-url)" --scene disc-menus`.

Before the first picture it requires the movie library as the only library; the
listener `birthe@baander.app` and the administrator `grethe@baander.app` as the only
accounts, which it creates, granting the listener that library; the two settings and
every online provider off; the photographed movie in the catalog with a disc version;
and no unfinished scan or job. Each disc image in the folder becomes a movie of its
own, named after its file until it gets a title.

The playback destinations scene signs one account in to Chromium and Firefox and
expects the application to list them as "Chrome on Linux" and "Firefox on Linux".
On another operating system, change those two names in
`ui/site/scripts/capture/scenes/destinations.mjs`. After retaking `library`,
regenerate the link-preview card.

## Design system pages

`/design-system/` is an overview, and nine pages below it cover color, accents,
type, layout, motion, iconography, writing, the logo and the website's own
departures from the application. When the site builds, the pages read their rules
from the design documents and their values from the design tokens, the site's
stylesheets and the cassette marks; only each page's title, description and
opening are written for the website. `DesignSystemPages` in the website tooling states the fields and loads the
pages:

- `ui/site/design-system/index.php` holds the overview, then the nine pages in the
  order of the section navigation. Each entry has a `title`, a search
  `description` of at most 155 characters, an `opening` shown under the heading,
  and a `borrow` list of the document sections the page publishes. A page also has
  a `slug` and the one-line `summary` that the overview lists. A borrowed section
  names its `id`, its `document` and the heading path to it under `headings`;
  `'tables' => false` leaves out the section's tables, which the page renders with
  values instead, and `from` starts the section at the block that begins with that
  text.
- `ui/site/templates/design-system.php` lays out every page: the breadcrumb, the
  section navigation with Typography under Related, and the article. It includes
  the page's body from `ui/site/templates/design-system/<slug>.php`, and
  `overview.php` for the overview.

Each page reads these inputs and borrows these sections. DESIGN.md and
ICON-GUIDE.md are the documents in `ui/`, paths under `tokens/` are in
`ui/design-tokens/`, `theme.css` is the generated
`ui/design-tokens/build/web/theme.css`, and `site.css` is in `ui/site/assets/`:

| Page | Reads | Borrows |
|---|---|---|
| Overview | the data file's page list | DESIGN.md › Philosophy |
| Color | the Surfaces list and the Token and Use table of DESIGN.md; the default accent's colors per mood from `theme.css`; the mood names from `tokens/web/semantic-colors.json`; the website's dark foreground from `ui/site/theme-tone.css` | DESIGN.md › Color › Token authority, without its table |
| Accents | the identity colors from `tokens/accent/palette.json`; all 32 color blocks of `theme.css`; the contrast targets from `semantic-colors.json` | DESIGN.md › Color › Dynamic accent; Foreground-on-accent contrast |
| Type | the Roles table of DESIGN.md joined with `tokens/base/type.json`; samples set in the role classes of `site.css` | DESIGN.md › Typography › Roles, without its table |
| Layout | the spacing and radius scales of `theme.css`; the Border radius list of DESIGN.md, and the items of its Spacing list that describe a padding or a gap | DESIGN.md › Layout › App Shell; Footer player; Notification pane; Surfaces; Border radius; Spacing |
| Motion | the Motion table and the anti-patterns' duration limit in DESIGN.md; the duration tokens of `theme.css`, with the files under `ui/site/assets/` and `ui/web/src/` that use each | DESIGN.md › Motion, without its table |
| Iconography | nothing beyond the borrowed sections | ICON-GUIDE.md › When to use icons; Assigned icons; DESIGN.md › Components › Icons |
| Writing | nothing beyond the borrowed sections | DESIGN.md › Writing; Components › Loading states; Error states; Empty states; Typography › Content language, from its last paragraph |
| Logo | the size comment that opens `logo.svg`, `icon.svg` and `favicon.svg` in `ui/web/public/` | nothing |
| Website | the `body` and `.eyebrow` declarations of `site.css`; the dark foreground of `theme-tone.css`; the moods of `semantic-colors.json` and the light mood in `AssetPublication::LIGHT_MOOD`, in `packages/baander-dev-website/src/Assets/AssetPublication.php`; the `body` and `label` roles of `tokens/base/type.json` | DESIGN.md › Static public website |

The build fails, naming the cause, when a page's input is missing or disagrees with
another:

- a borrowed heading path that names no section or several, with the data file,
  the document and the path; a renamed heading is fixed with a one-line edit to the
  data file;
- a borrowed section with a link or an image whose address is not `https:`, or
  with raw HTML, because nothing rewrites a repository address for these pages;
- a token, theme block, table column, type role or stylesheet declaration a page
  reads, with the file and the missing part;
- a documented color role that a mood and accent block does not set;
- a Roles table value that differs from `type.json`, or a Hover state duration that
  differs from `--duration-hover`, with both values;
- an accent's label on its fill or accent text below 4.5:1, or its focus ring below
  3:1, with the mood, the accent and the color it was measured against;
- a mark without a size comment, an unknown key in the data file, a missing body
  template, a repeated slug or description, a composed title over 60 characters or
  a description over 155.

The pages are indexed for search under the label "Design system". Swatches, hex
codes, ratios, token values, type samples and logo figures carry
`data-pagefind-ignore`, so results show sentences rather than value lists, and the
search fonts stylesheet gains no slices for them. Each page's sitemap date follows
the files in its row of the table above, the data file, `design-system.php`, its
body template and `design-system.css`.

## CI artifact

The `Public website` workflow, which both forges run, checks token drift, builds the site and runs
the site browser suite in the repository's PHP 8.5 runner image. It retains
`website.tar.gz` and its SHA-256 checksum for 14 days under an artifact named
`public-website-<commit>`. The archive includes the hidden `.vercel/output/`
directory. Existing backend CI owns the tooling PHPUnit and PHP quality gates.

After downloading an artifact, place both files under `var/` in a checkout of the
same commit. Verify the checksum before extracting it into an empty
`var/website/` directory:

```bash
sha256sum --check var/website.tar.gz.sha256
mkdir -p var/website
tar -xzf var/website.tar.gz -C var/website
```

Keep the extraction directory empty before this procedure so files from an older
build cannot survive. Install the site's locked Yarn dependencies to use its
pinned Vercel CLI; the artifact itself does not need another build.

## Publish to Vercel

This procedure needs a Vercel account with access to the intended project and
control of `baander.app` DNS. Project creation, account login, domain connection
and live deployment are user-operated steps; CI only retains the artifact.

The production project is `martin-juuls-projects/baander`. Its Vercel hostname is
`https://baander.vercel.app`; `baander.app` is attached to the same project.

Publish an artifact built from a commit available in the public GitHub repository.
Manual source links point to that exact commit; they can return 404 in a local
preview built from an unpushed branch. The general Source links open the repository
home page.

1. Build locally or extract the verified CI artifact. Log in with the pinned CLI,
   then link the artifact directory to the intended Vercel project:

   ```bash
   (cd ui/site && corepack yarn vercel login)
   (cd ui/site && corepack yarn vercel link --cwd ../../var/website --scope martin-juuls-projects --project baander --yes)
   ```

   Confirm the team and project in the command before running it. Linking
   writes local project metadata under `var/website/.vercel/`. Rebuilds replace
   the artifact directory, so repeat linking after a rebuild or extraction.
   Linking can also create `var/website/.env.local` with an authentication token;
   keep that file out of shared archives. The prebuilt deployment uploads the
   generated build output.

2. Upload the existing build as a preview:

   ```bash
   (cd ui/site && corepack yarn vercel deploy --cwd ../../var/website --prebuilt)
   ```

   Previews sit behind Vercel's deployment protection, so a plain request is
   redirected to the login page. Fetch them through the logged-in CLI with
   `(cd ui/site && corepack yarn vercel curl <url> --scope martin-juuls-projects)`,
   passing curl options after `--`.

   Inspect the returned preview URL. Check the homepage, a direct nested manual
   URL, a section fragment, a real search result and an unknown URL returning HTTP
   404. Inspect light and dark presentation and narrow-screen navigation. Links
   stay on the preview origin; canonical metadata names `https://baander.app`.
   Vercel assigns a project's first deployment to production even without
   `--prod`; subsequent deployments use preview unless production is requested.

3. Connect `baander.app` to the selected project in Vercel's domain settings and
   apply the DNS records Vercel supplies. After the preview checks pass and the
   intended project is confirmed, publish the same artifact:

   ```bash
   (cd ui/site && corepack yarn vercel deploy --cwd ../../var/website --prebuilt --prod)
   ```

   Repeat the URL, search and 404 checks over `https://baander.app` and confirm
   valid HTTPS. Record the deployment URL and checks in the delivery checkpoint.

Do not commit Vercel credentials or project metadata. The prebuilt publication
flow was exercised on 2026-10-31 with revision
`c89470b054e4996a952a11c8a73bb1e48cdcf39a`. Both `https://baander.app` and the
Vercel hostname passed live page, redirect, search, fragment, theme, mobile and
404 checks with valid HTTPS. The delivery checkpoint is in the roadmap's git history.

When moving a domain to Vercel nameservers, check for an old DNSSEC DS record at
the registrar. During the initial publication, `baander.app` had an old DS record
but no matching key in its Vercel DNS zone. Validating resolvers returned
`SERVFAIL` until the owner removed that record in Spaceship's Advanced DNS
settings. `vercel domains verify baander.app --scope martin-juuls-projects`
then confirmed the domain configuration; certificate issuance followed separately.
