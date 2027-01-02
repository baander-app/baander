---
name: design-language
description: "Bånder UI design language. Binding rules for all frontend implementation."
---

# Design Language

**Audience:** Anyone writing frontend code for Bånder.
**Status:** Authoritative. When in doubt, this document wins.

The product requirements below govern the web implementation. Implement them
with styled-components, shared UI primitives, and theme tokens as described in
`.agents/rules/frontend.md`; existing code deviations are not design exceptions.

## Static public website

The public website under `ui/site/` uses PHP templates, semantic HTML and static
CSS instead of the application's React shell, styled-components and Radix
primitives. Ordinary links, native disclosure elements and locally bundled scripts
provide its navigation and manual search without application authentication or APIs.

The header holds two fold-out panels, Features and Get started, a link to the source code,
search, the theme toggle and one primary button, Install, which stays visible at every width.
It stays at the top of the window while the page scrolls, and anchors stop below it.

Features lists the feature pages under the groups of the features page. An entry has the
name of its page and a line of at most 40 characters that says what a person gets, so
"Disc menus" reads "A DVD plays with its own menu". The name of a group links to its
section of the features page. The last entry, All features, names some of what has no page of
its own. From 1024px a real picture of the application stands beside the entries, in the
appearance of the page. The browser asks for it when the panel opens, and its place is
reserved. Get started has two named groups: setting a server up, which ends with the answer
to an invitation, and the manuals and the code. An address has the same name in the menu and
in the footer, and the build refuses a second one.

Each panel is a native disclosure element. The two share a name so only one is open, and
both open and close without JavaScript. An open panel lies over the page on the card
surface inside a border that stands out from it, without a shadow, so opening it moves
nothing. It hangs 8px below the header at every scroll position and scrolls within itself
when it is taller than the window. A panel that is cut says "More below" at its lower edge.
That note is a button: it scrolls the panel on, and goes away once the end is in view.

Opening a panel leaves the focus on its title, so a second Enter or Space closes it. Tab or
the down arrow leads into the panel, and the arrows walk through its entries. Escape, a press
outside, the focus leaving the panel and a press on an entry close it, the last also when the
entry leads to a place on the same page. A wheel over a panel never moves the page.

The entries use the `body` role at weight 500 and their lines `body-sm`. An entry takes the
`hover` fill under the pointer, `pressed` while it is pressed and `selected` when it is the
current page; the section above that page is underlined in the accent text color. The title of
the panel that holds either is underlined too, and the title of an open panel takes
`selected`. In the phone menu the title of a fold has weight 600 and its entries 400, so the
two levels read apart. Where forced colors remove the fills, the current page has a bar at
its edge and the pointer a dashed outline. A target is 44px high where the pointer is coarse.

At 640px and narrower one Menu disclosure replaces the panels and the source link. The row
of the header also counts in the size of its text, so for a reader who enlarges the text it
changes sooner: at twice the size, up to 736px. The groups become folds, and
with all of them closed the menu fits a window of 390 by 844. It opens with Features, then
shows the answer to an invitation open to view, then Get started, which leaves Install to the
button above it. The fold with the current page is open, with that entry in view, and the
title Menu carries no mark. Where the row is short of room, the name beside the mark gives
way first.

The footer has three named groups: setting up, the features and manuals, and the project. A
link that leaves the site carries an arrow that points out of it. Every page has the same left
edge.

Search opens from the header of every page, and with `/` or Ctrl+K, and loads its script and
index only then. In a manual it starts in that manual, and one press widens it to the whole
site. Enter opens the first result. Escape clears the words first and closes the dialog second.

The sidebar of a manual lists that manual alone, with one link to the other. Its search button
and the name of the open chapter stay in view while the list scrolls. The commands are folded
by group, and only the group of the page is open. Every page marks an entry of the list, and
the build refuses a page that it cannot place. Up to 860px wide the whole sidebar is folded.
The breadcrumb starts at Bånder and ends on the page, and a page of a manual ends with links to
the pages before and after it.

Below 1280px a bar under the header names the section on the screen and opens the list of
sections. From 1280px that list stands beside the text instead. In a window 360px high or lower
the bar scrolls away with the page.

Internal links that stand alone carry an arrow to the right, drawn inline so that no
page loads a font slice for it. A page that explains a feature names it above the headline, as
quietly as its breadcrumb, and ends with one invitation: what an installation needs, and the
Install button.

Its page composition adapts to a public introduction and long-form manuals. Body
copy may use 16px text, the homepage may use larger responsive headings, and section
spacing may use the shared 48px and 64px spacing tokens. Keep the shared typography,
semantic color roles, radii, visible focus and restrained surfaces. Use the generated
light and dark themes and existing SVG branding. The feature pages under `/features/`
follow the homepage's composition: a centred opening, a full-width picture, and
sections that set a short text beside a picture. A picture is shown at half its pixel
size at most and is never enlarged, so a capture taken at device scale 2 appears at the
size it was captured. On a narrow page a crop takes the place of a whole window whose
text would be too small to read. The website adds no surface
gradients or shadows; the player material remains inside real application
screenshots.

The website uses the application's font stacks on every page: Geist and Geist
Mono for Latin, Latin Extended, Vietnamese and Cyrillic, and Noto for other
scripts and for symbols Geist lacks. It self-hosts them as variable faces under
content-hashed names. Every page declares the Latin subsets of Geist and Geist
Mono, preloads the Latin Geist face, and preloads the Latin Geist Mono face when
its text reaches the mono stack. The published theme places fallback faces after
each Geist family: Arial or Liberation Sans for Geist, with a bold face for the
heavier weights and a Roboto pair behind them for Android, and Courier New or
Liberation Mono for Geist Mono, each scaled to Geist's advance width and line box,
so text does not move when the fonts arrive. After rendering, the build walks each
page's text in font-stack order and links a stylesheet that declares only the other
slices its characters reach first; pages that reach the same slices share one
stylesheet. Search results show text from other pages, so the search script links
one stylesheet for all indexed text when it first shows results. `code`, `kbd`,
`samp` and `pre` use the mono stack on every page. Rendered diagrams embed the
Latin Geist face.

The typography page at `/typography/` shows every supported script in live text
and gets its fonts the same way. It restates the application's language reorders
and script rules in its stylesheet, because the site has no `ContentText`
component, and reads the type roles from the design tokens.

The design system section at `/design-system/` publishes the rules of this design
language and the generated design tokens. It reads both when the site builds, so a
changed rule or token reaches the section with the next build. Its color swatches
show the application's values; the website's dark theme sets its text in a softer
foreground, which the section states beside them.

Codec comparison charts use a distinct color for each vendor, consistent across
profiles and encoding or decoding views. These data colors have light and dark
variants and do not replace the site's semantic colors. Keep vendor labels,
marker shapes and line patterns so color is not the only way to identify a series.

---

## Philosophy

Content is the interface. The UI gets out of the way. Progressive disclosure: simple by default, powerful on demand. Interactions are precise and immediate. Motion communicates spatial continuity, never decoration.

The reference era is Apple's 2008–2014 Human Interface Guidelines: clear hierarchy,
restrained controls, and precise interaction, adapted to Bånder's responsive web
interface and current accessibility requirements. The supplied
[2018 macOS HIG archive](https://martin-juul.github.io/aslice/library/apple-macos-hig-2018/index.html#470c81114d39cd61d4ec2d2af0c4aa565d70ee758c5b4b6dff3be78c84700e2c.html)
is supplementary Mojave-era material, not a 2014 source. Apple Music is not the
visual reference.

Bånder is gradually combining restrained Aqua material cues with flat surfaces.
The material is the well: a recessed face that one surface holds at a time. The
web music footer's centerpiece holds it by default and the sidebar notification
pane takes it while open; other surfaces retain their existing rules. Material
supports hierarchy while content
and controls remain dominant. Desktop, touch and TV share this visual language,
but each needs layouts and controls suited to its input model and viewing
conditions; visual consistency does not require the desktop footer arrangement
on every device.

---

## Layout

### App Shell
Three-panel structure: **Sidebar** (56px / 224px) | **Main Content** (flex) | **Context Panel** (0–360px).

In the web app the first stop of the Tab key is the link "Skip to content", beside every navigation, that of the
administration included. It stands at the upper left on `card` while it has the focus, and is out of sight otherwise. It
gives the focus to the main area, which shows a ring of 2px in `ring` within its edges, and the next Tab leads to the
first control there. While an open issue or book covers the navigation the link is away.

The main content area adapts to context — it is not a fixed page. It reshapes based on what the user is doing:
- **Browse mode:** Shows the active view (grid, list, columns, etc.)
- **Preview (click):** Context panel expands with item preview. Browse view stays visible.
- **Detail (Enter):** Full detail page replaces browse view.
- **Back:** Returns to previous browse view with scroll position and selection preserved.

The context panel of the web app has the tab Edit only for what it can edit: a song, an album or an artist.

### Footer player

The music footer is one console: transport on the left, a recessed central display
containing artwork, title/artist and timeline, and volume on the right. On mobile,
place the central display above one row of transport and volume controls; below 360px
the two groups take a row each. Shuffle and repeat stand at the ends of the transport. Keep
long metadata within its own region so controls remain reachable. Use the shared
Slider for seek and volume, with visible handles and keyboard access; keep elapsed
time, duration and recovery messages in the central display.
Keep the console compact with 6px top padding, 8px bottom padding and an 8px gap
between mobile rows. The unequal padding balances the top border and the
centerpiece's lower lip; these are footer-specific spacing values.

For OLED screens, retain the dark mood's true-black background and distinguish
near-black layers through existing roles: `--color-card` for the footer,
`--color-muted` for its central display and `--color-secondary` for the play
button. Other moods use their own values for those roles. The central display
holds the well: a shallow inset face and faint lower lip, with shading derived from
the existing theme colors. Keep this depth subtle, with track information and
playback controls visually dominant and legible. The shading is static at rest and
has no pointer-driven lighting; its only motion is the well handoff in the Motion
table. The footer and play-button surfaces remain flat.

One surface holds the well at a time, and it is the only surface on screen with
material shading or shadows that imply depth. The centerpiece holds it by default.
While the notification pane is open the pane holds it, and the centerpiece is flat
on `--color-muted` with no inset edge or lip. Keep surrounding panels and controls
flat so the well remains the focal surface. Focus indicators and the separation of
transient menus and overlays retain their existing rules.

When the device that has playback does not answer, one line stands above the console: a warning
sign, "Kitchen does not answer. It may still be playing." and the outline button "Play here
anyway". It goes when the device answers. The film player has the same line below its controls.
For a Chromecast or DLNA receiver, which cannot be taken over, the line ends in a Dismiss button.

#### Books and episodes

A book or an episode has the console while it is open, and the queue of songs waits. The five
places of the transport stay, with other buttons:

| Place | Button |
|---|---|
| Ends | Previous and next chapter |
| Beside play | Back 15 and forward 30 seconds, each a round arrow with its number inside |
| Middle | Play or pause |

- The central display names the title, then the chapter and the author or the show. The slider
  spans the chapter, with the time in it at the left and its length at the right. The time in
  the whole item and its length stand beside them. Where the display is narrower than that needs,
  the time in the whole item alone stands at the end of the line above. An item without chapters
  has the slider over all of it and no second time.
- Times from one hour on show hours.
- From the press on Play until the item plays, its play buttons read Pause and show the spinner in place of
  their icon. A second press ends the start, and so does whatever else the listener plays meanwhile.
- Speed, chapters and the sleep timer are three icon buttons between the volume and the equalizer.
  Each opens a panel above it. Speed is on when it is not 1×, and the sleep timer while it runs;
  their tooltips say the speed and the time that is left.
- Below 768px the three stand in one More menu, which opens each panel as a sheet from below.
  Between 768px and 959px the display has no artwork, and the volume slider is short, so that the
  slider and the times keep their room.
- Shuffle, repeat and the party invitation are not there.
- "Back to music" leads to the queue, paused at the song where it was left. It is an icon at the end
  of the central display, or an entry of the More menu, and is there only while the player has a song.
- While the server prepares the file for the browser, "Preparing…" stands in place of the time.

### Media types

The switcher in the sidebar shows Podcasts, Audiobooks and Reading only to a member who can open a library
of that type. Six buttons fit beside each other in the web app. A seventh puts them in two rows of four and
three, and no button gets smaller.

The switcher begins with the media types of the last time, and corrects them when the libraries are
known, so that no button moves away from under the pointer while the app starts.

Each media type keeps the number of its shortcut when another one is added, so the numbers do not follow the
order of the switcher.

### Sidebar footer

The footer holds what belongs to the person and the server, whatever media type is open. The web app
and the Qt client show the same entries in the same order:

| Entry | Who sees it | Where it leads |
|---|---|---|
| Settings | everyone | `/settings` |
| Admin | administrators | `/admin` |
| Bell, at the right end | everyone | opens the notification pane |

- One row, never two. The words have no icons and no separators between them. The entry of the open
  page has the fill of the navigation.
- Nothing appears in the row, leaves it or moves in it after the account is known.
- Where only icons fit, in the icon rail and on a phone with the navigation closed, the same entries
  stand under each other as icons with tooltips.
- The count of unread notifications stands to the left of the bell, so the bell keeps its place when
  the count comes. Where only the icon fits, a dot stands for it.

Everything else has another home, and a new entry needs a decision of the owner. The last section
of the navigation, "Yours", holds the places that a member keeps things in:

| Thing | Home |
|---|---|
| Party rooms; for a guest, Party invitations | "Yours", for every media type |
| Downloads | "Yours", in clients that have downloads |
| Equalizer | a button beside the volume in the music player where the bar has room, the output menu at every width, and Settings |
| TV mode | the title bar's menu below "Toggle Full Screen", and Settings |
| Customize sidebar | Settings, "Sidebar" |

"Yours" is part of the saved sidebar, so a member can shorten or empty it. An empty section has no heading.

### Notification pane

The sidebar bell opens the notification pane above it. While open, the pane holds
the well, so the one depth cue on screen marks the surface the user just opened.
The well sits on `--color-muted`, the centerpiece's face, which leaves the shade
room to darken in the dark mood. Like the centerpiece the pane has no border: the
inset edge and the lip mark its bounds, so no outline meets the shade. It keeps
the overlay radius and the overlay drop shadow, which lifts it off the sidebar and
page beneath. Its shade fades over a fixed 4rem
rather than a share of its height, so a long list keeps the centerpiece's
profile. Muted text in the pane uses the well's secondary text color,
`--well-secondary-text`, which keeps 4.5:1 over the shaded upper edge in every
mood; `--color-muted-foreground` does not in the warm mood. The pane fades in and out
over the well handoff time, and the centerpiece's shading fades out and back over
the same time. The admin bell's pane does not hold the well, because the admin
shell has no footer player to take it from.

The pane is 23rem wide, or as wide as the window leaves it, so that the words in its
head stand on one line from a window of 390px up.

An entry has its title on one line, the text of the message below it in at most two,
and the time. A bar in the color of its category runs beside all of them. Its head has
"Choose notifications", which leads to the section "Notifications" of the settings. That
section has one switch for push in this browser and, for each kind of notification, a
switch for each way in which it can come. A choice without an effect has no switch.

### Surfaces
- Background: `var(--color-background)`
- Card: `var(--color-card)`
- Sidebar: `var(--color-sidebar)`
- Borders: `var(--color-border)` — used sparingly, not between every element
- Surface colors follow the selected mood; dark-mode values are not universal defaults.
- No gradients except on the surface that holds the well, described above. No drop shadows except on context menus and overlays, including the notification pane (subtle, `0 4px 24px rgba(0,0,0,0.4)`); the well uses a shallow inset edge and faint lower lip.

### Window size (Qt client)
- The client works from 800 × 480 up, which is a Full HD screen at 200 %.
- Below 1100 px the sidebar is an icon rail and the context panel lies over the page.
- An icon rail that has less room than six entries need drops its logo, and with less room than two also
  its search button. The footer stays whole.
- A page of cards asks for as many whole rows as fill the window. More room shows more items,
  not larger cards.
- A list that gets narrow drops its secondary columns, never the text it is there for.

### Border radius
- Cards: 12px radius. Do not use 16px for card surfaces.
- Buttons/inputs: 8px radius — set by shared primitives.
- Overlays (dialogs, popovers): 16px radius — set by shared primitives.
- Context menus: 6px radius — set by shared primitives.
- Do not invent new radius values.

### Spacing
- Page padding: `24px` — applied by each page, not the AppShell.
- Section gap: `32px`
- Item gap: `16px` for grids, `2px` for lists
- Compact mode lists: `4px` vertical padding
- Header height: `48px`
- Context panel width: `360px` max
- Do not invent gap values. Use 16px, 24px, or 32px, except for the footer's mobile row gap defined above.
- Headings, paragraphs and lists have no margin of their own in the web app: the global styles remove the
  browser's. A component spaces its texts with `gap` or sets their margins.

---

## Typography

The web app follows these rules. The public website uses the same families and tokens with the
font subset described in its own section.

### Families

All interface and content text uses Geist through `var(--font-ui)`. Timecodes,
durations, technical metadata and file names use Geist Mono through
`var(--font-mono)`. Both are variable fonts.

Fallback works per glyph. Geist and Geist Mono cover Latin, Latin Extended,
Vietnamese and Cyrillic. Every other script falls through, in this default order,
to Noto Sans, Noto Sans Thai, Noto Sans Myanmar, Noto Sans SC, Noto Sans TC, Noto
Sans JP and Noto Sans KR. In a mono context, such as a file name with Japanese or
Thai characters, Noto Sans Mono comes first and the same chain follows, so the text
never falls to a system font.

Every font is bundled and served from Bånder's own origin. A browser downloads a
script's font only when text in that script appears on screen.

Two more families are only for the text of books, where a reader chooses them: Literata
and Atkinson Hyperlegible Next. No text of the interface uses them.

### Roles

Every text element uses one of the ten type roles. Captions and a page that is read as text
have the size that the member chose instead. Phone sizes apply at
`max-width: 767px`; the other values stay the same at every width.

| Role | Desktop | Phone (≤767px) | Weight | Tracking | Line-height | Use |
|---|---|---|---|---|---|---|
| `hero` | 40px | 34px | 700 | −0.02em | 1.1 | Hero titles, large browse headers |
| `title-lg` | 30px | 26px | 700 | −0.015em | 1.2 | Screen titles, shelf headers |
| `title` | 24px | 20px | 600 | −0.01em | 1.25 | Card group headers, detail-page titles |
| `subtitle` | 18px | 17px | 500 | 0 | 1.35 | Lines under titles, credit rows |
| `body` | 15px | 16px | 400 | 0 | 1.5 | Descriptions, settings, menus |
| `body-sm` | 13px | 14px | 400 | 0 | 1.5 | Dense lists, metadata rows |
| `caption` | 12px | 12px | 400 | 0 | 1.4 | Timestamps, badges, helper text |
| `label` | 12px | 12px | 600 | +0.12em, uppercase | 1.3 | Overline labels, category chips |
| `timecode` | 15px | 15px | 500, mono | 0 | 1.2 | Player timecodes, durations |
| `mono-sm` | 13px | 13px | 400, mono | 0 | 1.3 | Codec and bitrate lines, file names |

- **Weights:** 400 to 700 only; never 100 to 300. Use 400 for body text, 500 for
  emphasis and secondary buttons, 600 for section headers, buttons and active
  states, and 700 for titles and hero text. Every bundled family is variable: each
  weight has a real face, and no browser synthesises bold.
- **Floor:** no text renders below 12px. Two surfaces are exempt and may use
  11px: admin tables and feature-level badges and chips. They apply their role and
  then set `font-size: var(--text-dense-size)`.
- **Crowding:** when a role crowds a row, badge or column, adapt the layout through
  padding, truncation or width. The text keeps its role size.
- **Numerals:** durations, timecodes, bitrates, file sizes and episode counters
  use the `timecode` or `mono-sm` role. Both set tabular numerals, so digits keep
  their width as they change. Mono never sets paragraphs.
- **Muted text:** `var(--color-muted-foreground)`.

### Script rules

Script rules depend on the characters an element contains, and they override the
role where the two conflict. One decision covers the whole element, and the most
demanding script present wins.

- **Tracking:** an element containing any Thai, Burmese, Hangul or CJK character
  has zero letter-spacing throughout, including in tracked roles such as `label`,
  `hero` and the titles. The Latin part of a mixed string loses its tracking too.
- **Line-height:** an element takes the larger of its role's line-height and the
  minimum of the scripts it contains: CJK and Korean 1.6, Thai 1.8, Burmese 2.0.
  Fixed-height rows, such as virtualised song lists, must keep stacked Thai and
  Burmese marks fully visible.
- **Burmese size:** a string written wholly in Burmese, apart from digits, spaces
  and punctuation, renders 2px larger than its role. A mixed string keeps the role
  size.
- **Line breaking:** Japanese text uses strict line breaking. CJK text may break
  between any two characters when it would overflow. Never justify CJK text.
- **Text inputs:** typed values carry no language, so no script rule can reach
  them. Inputs and text areas use zero tracking and a line-height of 2 for every
  script instead.

### Content language

Interface text carries the active interface language, and the page language
follows it. Each content item, such as a song title, an artist name or an album
title, carries its own language:

1. A stored language that is a recognised language code wins. Songs inherit their
   album's release language. A movie's original language applies only to its
   original title; its localised title takes its language from the text.
2. Kana or Hangul in the text overrides a stored language other than Chinese,
   Japanese or Korean, because taggers often mark every album as English.
3. Without a usable stored language, the text decides: kana means Japanese, Hangul
   means Korean, and Thai, Burmese and Cyrillic characters mean their scripts.
4. Text with nothing to detect takes the interface language.

The language selects which Han glyph forms win. Japanese puts Noto Sans JP first,
Korean puts Noto Sans KR first, and Traditional Chinese, including Cantonese and
the Taiwan, Hong Kong and Macao regions, puts Noto Sans TC first. Every other
language keeps the default order, with Noto Sans SC first. Han-only text without a
stored language therefore shows Simplified Chinese forms, unless the interface
language is itself Japanese, Korean or Traditional Chinese.

Put one content item in each element. A song title and its artist name in one
element would share one language and one set of script rules.

### Applying the rules

- Set interface text with `textRole(role)` from `@/shared/theme`. It applies the
  role's family, size, weight, tracking and line-height, plus the script
  adjustments.
- Render content names with `ContentText` from `@/shared/typography`. Pass the
  item's stored language as `language` where one exists. `ContentText` writes the
  item's `lang` and the script markers the rules need.
- Choose the element `ContentText` renders with its `element` prop, also on a
  styled component that wraps it; `as` would replace `ContentText` itself.
- Do not write literal font sizes, weights, letter-spacing, line-heights or font
  families. A census test fails on them outside the allowed dense surfaces, canvas
  text and SVG viewBox text.

---

## Color

### Token authority

Web semantic colors are defined in
`ui/design-tokens/tokens/web/semantic-colors.json`, together with the shared inputs
under `ui/design-tokens/`: `tokens/base/`, `tokens/mood/moods.json`, and
`tokens/accent/palette.json`.
Run `yarn --cwd ui/design-tokens build` after changing those inputs. The generator
resolves one table of 32 mood/accent combinations and emits both
`ui/design-tokens/build/web/theme.css` and `theme.ts`. Do not edit generated files.
The same table supplies the Qt palettes in `ui/design-tokens/build/qml/` and the Android
theme in `ui/design-tokens/build/android/`.

`ui/web/src/index.css` imports the generated CSS; the root's `data-theme` and
`data-accent` select its colors. `resolveTheme` looks up the same generated table
for styled-components. `GlobalStyles` supplies global element rules, not another
set of theme-variable definitions. Use theme properties or their CSS variables;
never hardcode palette values in components.

| Token | Use |
|-------|-----|
| `--color-foreground` | Primary text |
| `--color-muted-foreground` | Secondary text, labels |
| `--color-primary` / `--color-primary-foreground` | Filled actions and their content |
| `--color-primary-hover` / `--color-primary-pressed` | Filled-action interaction states |
| `--color-accent-text` | Links, active text, and icons on ordinary surfaces |
| `--color-ring` | Focus indicators |
| `--color-input-boundary` | Visible input edges |
| `--color-secondary` / `--color-muted` | Subtle surfaces |
| `--color-highlight` | Hover and selection backgrounds of rows on the page background |
| `--color-hover` / `--color-pressed` | Hovered and pressed controls, and hovered entries on tinted surfaces |
| `--color-selected` | Controls that are on, chosen or open, and selected entries on tinted surfaces |
| `--color-state-accent-text` | Accent icons and links on the three state fills |
| `--color-state-muted-foreground` / `--color-state-destructive` | Secondary and destructive text on the three state fills |
| `--color-destructive` / `--color-destructive-foreground` | Destructive actions and errors |
| `--color-success` / `--color-success-foreground` | Success status and paired content |
| `--color-warning` / `--color-warning-foreground` | Warning status and paired content |
| `--color-info` / `--color-info-foreground` | Informational status and paired content |

Filled actions use their paired foreground at rest, hover, and press. Text on an
ordinary surface uses `accentText` or a suitable semantic text color; a fill's
foreground belongs on that fill. The former `accent` and `accentForeground`
aliases are removed. Status colors describe meaning independently of the user's
accent choice.

### State fills
`--color-secondary`, `--color-muted` and `--color-highlight` have the same value in
every mood, so none of them can show a state on a sidebar, panel, menu or secondary
button. Theme generation therefore derives three state fills from the ordinary
surfaces. `hover` differs from each surface by at least 1.12:1, `pressed` by 1.25:1
and `selected` by 1.4:1. `selected` is mixed towards the accent, the other two
towards the text color. The state text roles reach 4.5:1 on all three fills.

- A control that is on, chosen or open takes `selected`, with its icon in
  `stateAccentText` and its label in `foreground`. With the white accent both have the
  text color.
- An icon-only control that is on also shows a 3px dot below its icon, because the
  white accent has no hue and color alone would not show the state.
- Primary and destructive buttons keep their own hover and pressed colors.
- In the Qt client a labelled two-state button that is on also shows a short line below the label. In a list of options the chosen one has `selected` and a check mark.
- In the Qt client the current entry of a menu, a list of options or the quick search has the
  focus ring after a key, because no state fill reaches 3:1 against the surface below it.

The Qt desktop client uses the state fills. The web app uses `selected` and the dot for
the footer player's shuffle, repeat, speed and sleep timer buttons, for the chosen entry of their
panels and for the buttons of the reader, and still uses `highlight` elsewhere.

### Text over moving pictures
Text on a film, a disc menu or the visualizer keeps 4.5:1 against the least favorable
picture. Text over a film or a disc menu lies on a `card`. The full-screen lyrics of the Qt
client lay 60 % of `background` over the visualizer and take `stateMutedForeground` for
secondary text, since `mutedForeground` falls below 4.5:1 there. Never lower the opacity of
text to make it quieter.

### Theme and system
The account keeps the mood. Before a client knows it, a system set to light gets `balanced` and
any other system `dark`. In the Qt client the theme can also follow the system on one device: it
is dark while the system is dark, and has the account's light mood, or `balanced`, while the
system is light. It does so until a mood is picked there or the account has a light one, and a
switch in the settings turns it on and off.

### Dynamic accent (blurhash-derived)
On album and artist detail pages, extract the dominant color from the item's `coverImage.blurhash`:
1. Decode blurhash client-side (no image fetch)
2. Extract the most saturated pixel from the 4×3 grid
3. Set `--accent-derived` on the page container for decorative color, with
   `--accent-derived-foreground` carrying its contrast-adjusted text color.
4. Apply the decorative color as a subtle tint or 2px header underline; use the
   foreground color for playing-state text and icons.
5. **Fallback:** When blurhash is absent, or the extracted color has saturation
   < 10% or lightness < 10% or > 90%, use `--color-primary` for decoration and
   `--color-accent-text` for text and icons.

### Foreground-on-accent contrast
Measure accent-derived text against the surfaces where it appears. Keep the
artwork color when it reaches 4.5:1; otherwise blend toward white or black until
it reaches that ratio on every supplied surface, falling back to the theme's
`accentText` if necessary. A fixed lightness percentage cannot establish contrast.
Theme generation likewise checks normal text at 4.5:1 and focus/input boundaries
at 3:1; action fills and their paired content must remain readable through hover
and press.

---

## Interaction Model

### Primary actions
| Input | Action |
|-------|--------|
| **Click** | Select — highlight row/card, show preview in context panel |
| **Enter / Space** | Commit — play item or open full detail page |
| **Right-click, Menu key or Shift+F10** | Native context menu (full action vocabulary) |
| **Drag** | Shortcut for common actions (add to playlist, reorder queue) |
| **Keyboard** | Fully customizable, discoverable defaults |

### Selection
Selection is a first-class concept. The selected item is:
- What the context panel previews
- What keyboard shortcuts act on
- What the context menu targets
- Visually distinct (accent-colored left border or background tint, NOT full-row highlight). On a card the border lies
  over the cover, which reaches both sides of the card, so a cover stands in the middle whether it is selected or not.

In the Qt client a list of songs also has a selection of several rows, as a file manager does: Ctrl+click or Ctrl+Space
adds or removes one, Shift+click or Shift with Up or Down extends it, Ctrl+A takes all songs that are loaded, and Escape
clears it. The rows have the `selected` fill and a check mark in place of their number, or over the artwork of a row
without one. From the second song on a bar at the bottom of the list says how many songs they are and how long, and has
their actions. The context menu of a selected row acts on all of them. In the queue a click still plays the track.

### Drag and drop
Dragged songs show their title, or how many they are, at the pointer. While they are dragged, the Qt client's sidebar
gives way to the places that take them: Play next, Add to queue, New playlist and the playlists that the member may
change. A place under the pointer gets the `selected` fill and a ring; between two rows a line shows the place. Escape
cancels. Every drag has another way for the keyboard: the actions of the bar and the menu, and the arrow buttons of a
playlist's rows.

### Text selection
Titles, section headings, cards and rows take no text selection: a click selects or opens the
item and puts no text cursor into its text. Text that someone may want to copy stays selectable,
such as details, lyrics, log lines, error messages and IDs.

### Context menus
Right-click opens the context menu. In the Qt client the Menu key or Shift+F10 opens it for the focused item. Movie cards and rows, the bookmarks of an issue, and the playlists of the Qt client, also show a More button with the same actions for keyboard and touch.

Each item type's menu is defined in its source. The song, album and artist menus live in
`ui/web/src/features/catalog/components/menus/`. Movie and episode menus render through
`ui/web/src/features/catalog/components/VideoActionMenu.tsx`: a movie's actions come from
`ui/web/src/features/movies/hooks/use-movie-item-actions.ts`, an episode's from
`ui/web/src/features/tv/pages/TVDetailPage.tsx`. The party entries in these menus (Start a jam,
Start a watch party, Add to party) come from `ui/web/src/features/party/hooks/use-party-item-actions.ts`.

### Keyboard shortcuts
Fully customizable (VS Code-style). The default bindings are defined in
`ui/web/src/shared/lib/shortcut-definitions.ts`.
Keyboard shortcut help overlay: press `?`. Over an open issue or book it begins with the keys of reading,
and leaves out every shortcut whose key does something else there or nothing. After it closes, the focus is
where it was, as after every dialog.

### The title of a page
Every page names itself in the tab of the browser, with the product last: "Albums · Bånder". The page of one
item has the name of the item, and an open issue has the title and the issue: "Sample Weekly, May 2026 · Bånder".
Until the name is known, the kind stands there: "Album · Bånder". The name of a page is a part of its route.

---

## Writing

Interface text tells the reader what is happening and what they can do next. The
application's English strings in `ui/web/src/shared/i18n/locales/en/translation.json`
follow these rules; loading, error and empty states have rules of their own.

- **Plain and specific:** name the thing and the action in everyday words.
- **Person:** the reader is *you*. The product says *we* only for what it sends:
  "Open the link in the verification email we sent to this address, or send a new
  one."
- **Case:** titles, buttons and labels use sentence case. Text appears in uppercase
  only through the `label` type role; the string itself stays in sentence case.
- **Errors:** say what happened, then what to do next: "That code was not accepted.
  Wait for the next code and try again."
- **Progress:** text for work in progress ends with the ellipsis character (…), not
  three periods: "Verifying your email address…"
- **Tone:** no emoji and no exclamation marks.
- **Product name:** write Bånder. `Baander` appears only in code and domains.

---

## Motion

Motion communicates *where things went*, not *how fancy the UI is*.

| Transition | Duration | Easing |
|-----------|----------|--------|
| View switch (Grid↔List↔Column) | 80ms | ease-out |
| Enter detail page | 120ms | ease-out |
| Back from detail | 100ms | ease-out |
| Column browser column change | 80ms | ease-out |
| Selection highlight | 0ms | none (instant) |
| Context panel open/close | 120ms | ease-out |
| Well handoff (notification pane open/close) | 120ms | ease-out |
| Hover state | 60ms | ease-out |
| Context menu | Native OS | — |

**Rules:**
- Easing: `ease-out` only. Never `ease-in-out`, `bounce`, `spring`, or custom bezier curves.
- If you can name the animation, it's too slow.
- No bounces. No overshoots. No elastic.
- Selection must feel instant — zero delay between input and visual response.
- CSS: `transition-property: opacity, transform; transition-duration: 80ms; transition-timing-function: ease-out`

---

## Components

### Primitives
Use shared UI components from `@/shared/components/ui/`; their styling uses
styled-components and their accessible interactions retain Radix primitives:
- `Button` for all interactive buttons. Never raw `<button>`.
- `ContextMenu` for right-click menus.
- `Dialog` for modals (playlist picker, metadata editor).
- `Skeleton` for loading placeholders.
- `Tooltip` for icon-only button labels.
- `ScrollArea` for custom scroll containers.
- `Slider` for volume/seek controls. The filled part is 4px thick and the empty one 2px, because no two colors of a mood
  differ enough to tell them apart. A finger finds the line over 44px.
- `DropdownMenu` for select-like menus (column config, view mode).

Where the pointer is coarse, the buttons of a dialog or sheet with the one that closes it, the rows of a menu, a search
field with its button, the buttons of the page of a title, and links and names of one line take presses over 44px. The
mixins `touchSize` and `touchLine` from `@/shared/theme` do it; the second one moves nothing around the line.

### Lists and grids
- Virtualize any collection > 50 items with `@tanstack/react-virtual`.
- Row height: `32px` for compact lists, `48px` for standard lists.
- Grid item: aspect-ratio `1/1` for album art cards.
- Hover on list row: reveal inline action (play button replacing index number).
- Hover on grid card: no visible change — content is the affordance.
- A row of cards that goes on beyond its edge has an arrow in the web app on each side that hides something, as long as
  a mouse is over it. It is a chevron, because no word fits there, 20 by 64px in the margin of the page, in the middle
  of the row's height, so that it lies on no card. It moves the row by 85 % of its width, and with reduced motion
  without a movement. Keys and fingers scroll the row as they are used to: a finger sees no arrow, and the Tab key and a
  screen reader pass it over.
- On a TV a tile is a picture with the name below it, without a card behind them. A cover or a photo is square, a poster
  2:3. A film or an episode that somebody is in the middle of has a wide still, as high as a cover, with the title, the
  episode and the position below. A title has two lines where it needs them. An item without a picture keeps the
  coloured tile in the same place, with the first letter of its name on it.
- The focused tile there grows by the focus scale and has the ring around picture and name, with a gap between them.
  Neither reaches the next tile. A row that is as wide as its list has the ring alone.
- A row of tiles runs on to the edge of the screen, beyond the safe area. The focused tile stays inside it.

### Icons
**The word is the label.** An icon stands alone where there is no room for a word and everybody knows the symbol, says a state or a kind that the words do not say, or takes the place of a missing picture. It never stands beside a word that says the same: not in tabs, buttons, navigation, menus, headings, facts, messages or empty states. In a menu a group has icons for all of its entries or for none, and none is the default. One icon has one meaning. The icon guide, `ui/ICON-GUIDE.md`, has the rules and the assignments.

### Tabs
Words only. The open tab has its word in `foreground` and a 2 px line in the accent color below it, as wide as the word and clear of its descenders. Tabs that do not fit beside each other go on in a second row. They never scroll, are never cut and never shrink their type.

### Images (covers)
- Use `useImageBlob` hook (shared) for authenticated cover fetching.
- Blurhash placeholder while loading: decode blurhash → dominant color → set as card background.
- Never use raw `<img src>` for covers that require authentication.
- Always set `loading="lazy"` on cover images.
- Revoke blob URLs on unmount (handled by `useImageBlob`).

### Loading states
- Skeleton placeholders that match the layout of the loaded content.
- Skeleton color: `var(--color-muted)` with the shared Skeleton's pulse animation.
- Never show empty state while loading.

### Error states
- Error message in `var(--color-destructive)`.
- Retry button (shared `Button variant="ghost"`).
- Never silently show empty state on error.

### Empty states
- Short message: one line of text in `var(--color-muted-foreground)`, never dimmed further, which would fall below 4.5:1.
- No illustrations. No emoji. Just text.
- If action exists to fix the empty state, show it (e.g., "Add your music library").

---

## View Modes

Six view modes, all sharing the same interaction model, context menus, and selection state:

| View | Purpose | Primary content |
|------|---------|----------------|
| Grid | Browse by cover art | Album cards in responsive columns |
| List | Detailed browsing | Sortable table with configurable columns |
| Column Browser | Power-user navigation | Genre → Artist → Album → Songs columns |
| Timeline | Chronological exploration | Albums by year, grouped by decade |
| Activity | Self-awareness | Listening history grouped by time period |
| Discover | Serendipity | Recommendation clusters from API |

View mode preference persists across sessions (Zustand + localStorage).

---

## Detail Pages

### Album Detail
- **Compact fixed header** (one line): 32×32 cover thumbnail (36×36 in the Qt client, in line with the covers of its song rows), title, artist, year, Play button, Shuffle button, Back button. Accent underline from blurhash.
- **Full-height track list**: The star. Virtualized. #, title, artist (compilations), duration. Playing track shows accent equalizer icon. Hover shows play button.
- **Collapsible metadata**: One click expands. Format, bitrate, sample rate, bit depth, file size, replay gain, MusicBrainz IDs, label, catalog number, etc.

### Artist Detail
- **Compact header**: Avatar (first letter or photo), name, album count, Play/Shuffle buttons.
- **Discography**: Albums in grid or list, respecting user's view mode preference.
- **No `<a href>`** — always use React Router `<Link>` or `useNavigate()`.

### Audiobook
Every client shows a book in this way.

- **Cover:** a square cell shows the whole picture, because covers are square or as tall as those of printed
  books. What the picture leaves free has the color `--color-muted`. A book without a cover shows the
  `BookHeadphones` icon there.
- **Header:** one line with Back, the cover at 40px, the title, the authors, what is left, Details and Play,
  which reads Continue for a started book. When the page is narrower than 32rem, the two buttons take a second
  line.
- **Chapters:** a virtualized list in rows of 48px with the number, the name and the time that the chapter
  begins at. A press plays from there. The list opens at the chapter that the member stopped in, which has the
  `selected` fill. A chapter without a name is called "Chapter 12".
- **Details in the context panel:** the cover, the narrators, the series, the length, the year, the publisher
  and the description. An administrator also has the files and the corrections there. The page shows the book in
  a panel that is open, and does not open a closed one.
- **Times:** a length reads "9 h 42 min" and what is left "5 h 3 min left". The beginning of a chapter reads
  1:02:33 in `mono-sm`. A finished book says "Finished" in place of its length.
- **Continue Listening:** a press on the cover goes on with the book. In every other list it selects the book,
  and Enter opens it.

### Podcast
Every client shows shows and episodes in this way. What is not named here is as for an audiobook.

- **Cover:** a show or an episode without a cover shows the `Podcast` icon. An episode without one of its own has
  the cover of its show.
- **Episode in a list:** a row of 56px with a Play button, the title and a line below it. That line has the date, and
  behind it the number of the episode; in a list of several shows it has the title of the show and the date, and a
  cover at 40px stands before the title. At the end of the row stands what is left, the length, or "Finished".
- **Date:** the day, such as "28 Dec 2026". The year stands alone where no source states the day. An
  administrator reads in the details that a date is uncertain.
- **Page of a show:** one line with Back, the cover at 40px, the title, the author, the number of episodes and
  Details. Below it are the search in the titles, the order and the speed of the show. The episodes come in pages of
  50 from the server, under a heading for each season when they have seasons. An episode without a season stays
  among those around it.
- **Page of an episode:** chapters and notes scroll beside each other from 48rem of the page's width on. On a
  narrower page the chapters come first and take half of the window at most, so that the notes begin in sight.
- **Notes:** they come from outside, so they are text. A web address in them is a link that opens a new tab, and no
  markup of a feed is ever rendered.
- **Continue Listening:** a card says what is left, or "Up next, 58 min" for one that follows the last
  finished episode of a show with the oldest first.
- **Subscribing:** Podcasts has the button "Subscribe" at the top, a word without an icon, for a member who may
  subscribe and has a library for it. The dialog has the field "Address of the podcast" and the sentence "Everybody
  who can open Podcasts will see this podcast.", with the name of the library. A choice of the library stands there
  only when there are several. A refusal is a sentence at the field, and what was typed stays. After success the
  show opens.
- **New episodes:** the page of a show has the switch "Tell me about new episodes" beside its order and speed, with its
  label always in sight. The message names the show as its title and the episode below it, and opens the episode, or
  the show when there are several. In the Android app a second line says where the messages appear.
- **A list from another app:** below the address the dialog has one sentence about it and the button "Bring a list", which
  opens the file chooser. The dialog closes when the server has the list. Below the heading of Podcasts and of All shows
  stands a line of text with a word to act on it: "32 podcasts of your list are still to come." with "Stop", and "3
  podcasts of your list could not be added." with "Show them", which opens their names and reasons. The line has no
  icon, no box and no progress bar. Only its appearing and its end are announced. All shows has "Save my
  subscriptions" beside "Subscribe", for who has some.
- **No podcasts:** who can subscribe reads "Subscribe to a podcast with its address." with the button. An
  administrator reads that a library for podcasts is needed, and everybody else that an administrator can create one.
- **Waiting for a file:** an episode that is not on the server says "Getting the episode… 42 %" where the client
  shows that something is loading: in one line above the player bar on the web, and in the player of the apps. A
  screen reader hears the beginning and the end, and not each percent. Playing something else or "Cancel" ends the
  wait. A failure is one sentence with "Try again". Lists have no mark for a missing file, because every episode plays.
- **A length that nobody knows** is left out. It is never 0, and a card then says "Up next" alone.
- **Menu of a show that came from a feed:** "End subscription", for the member who subscribed and for
  administrators. The question names what goes: the podcast for everybody, with its episodes, their files and
  everybody's places in them. Its buttons are "End subscription" and "Keep it".
- **A feed that does not answer:** the page of the show says "Not reached since 24 December", with the year
  when it is another one, from the second day on.

### Titles of the reading library
- **Page of a title:** the favorite stands at the end of the row with the name, which takes further lines on a phone
  and is never cut there. Below are the order of the issues, the filter "Unread" and "Mark all as read", in one row also
  at 390px. What continues an issue stands in front of them, and on a phone above them. The years follow the order.
- **Order and filter:** both stand in the address, and another choice begins at the first page. When the filter
  leaves nothing, the page says "You have read all issues of this title." with a button that shows all issues.
- **Mark all as read:** it asks "Mark 48 issues as read?" and adds "You lose your place in 3 of them." only
  when places are lost. The notice offers Undo for eight seconds, and keeps it for another try when Undo fails.
  Without unread issues the action is away.
- **Menu of a title:** Open, the favorite, and "Mark all as read".
- **Verb:** what opens an issue or a book says "Read", "Continue" for one that was begun, and "Read again" for a finished
  one, since "Read" alone stands beside that as its state. The page of a title offers "Continue January 2027, page 8" for
  the issue that was read last.
- **Page of a book:** the head has what opens the book and the favorite, so the details beside it have neither. Elsewhere
  the details have both, the favorite as the same button "Favorite".
- **Marks of a book:** a book that was begun can be marked as read, or as not started, which forgets the place. One that
  was read can be marked as unread.
- **Damaged file:** the page and the reader say what to do: "Replace the file in the library and scan again." to an
  administrator, and "An administrator can replace the file." to everybody else.
- **Favorites:** they stand first on the home page of Reading and in no other list. A card has no sign for them,
  as with songs and movies.

### Reader
The reader shows the pages of a magazine issue in the main area, on the background of the mood. A page
is a plain sheet without rounding or shadow. While an issue is open, the player bar is away, and full
screen takes the navigation away too. What plays meanwhile is paused with a button in the reader's upper
bar, on Android with the system's media controls. Every client uses the values below.

- In a window narrower than 768px or lower than 480px, as on a phone in either position, the reader covers the
  navigation, and Back leads out of it. What it covers takes no focus. Full screen stands in the panel View there only
  where the browser has it.
- One page stands alone below 880px of the reader's own width, and two stand side by side from there on,
  with the cover alone. A member can also choose one page or two pages for every width. "Move pairs by one page" makes
  other pairs of them. A page that is wider than high always stands alone.
- The page fits the window, or its width does. Zoom reaches 400 % of that size and keeps what lies under the pointer or
  the fingers in its place. A double tap on words fits their column, with 4 % of the window free at each side and the
  line under the finger in the middle; the next one leads back. On a picture, in a comic, and while the words are on
  their way it leads to 250 %. The zoom stays when the page turns. Escape leads back to the page that fits before it
  leaves the issue, and so does "Whole page" above the lower bar, which goes and comes with the bars.
  Android's Back does the same, and ends a selection before.
- Arrows, Page keys and Space first move within a page that is larger than the window, arrows by a quarter
  of the window and the others by 85 % of it, and turn at the edge of the page. They go ahead of the
  global shortcuts while the reader is open.
- "Scroll" puts all pages of a magazine or a comic one below the other, 8px apart, as wide as the window and 960px at
  most. The page in the middle of the window is the shown one, which the slider and the bookmark follow. Arrows move
  by a quarter of the window, and Page keys, Space and the turn buttons by 85 % of it. Zoom enlarges all pages alike,
  and they scroll on at that size. The issue is read once the end of its last page was in sight. A title that is read
  from right to left scrolls down like any other.
- Whoever closes the reader has the focus on the card, link or button that opened it. Until that is there again, and
  for good when it is gone, as the card of an issue that is finished, the heading of the page has it.
- An open issue marks "All Titles" in the navigation.
- A swipe follows the finger. It turns after a fifth of the width, or at once when it is quick.
- A tap at the left or right edge does what the arrow key of that side does, at once and without the wait for a
  second tap. The edge is an eighth of the width that one page has, and at least 48px. Where nothing follows on
  that side, a tap there brings or hides the controls as in the middle.
- The wheel turns one page for each notch, and for each swipe on a touchpad. A page that is larger than the window
  moves with it and never turns.
- The slider takes a press over the height of its row, 32px and for a finger 44px. Each pair is one step of it, and the
  page field says "20–21". A typed number still opens one page.
- A turn moves the sheets sideways in 120ms. A jump to another page has no movement, and with reduced
  motion a turn has none either.
- The controls lie on `card` over the upper and lower edge of the page, each bar 48px high, 52px for a finger and 44px in
  a window lower than 480px, without the line at its edge. They go away after three seconds
  without input and return for a tap, the focus, and a mouse that moves 40px within a second or at all within 96px
  of the upper or lower edge. A hand that only rests on the mouse does not bring them. They stay while one of them
  has the focus or the mouse on it.
- After a key that brings the focus to the pages, such as Tab, or Escape in the panel, a ring of 2px in `ring` with an
  edge of 2px in `background` stands around the pages and the bars, in magazines and books alike, whether the bars are
  there or not. It is away when the reader opens, and goes with a press and with the first key that turns or moves the
  pages. The ring of a control that lies on a page has such an edge on both sides, since a page can have any color. That
  of a ribbon's button lies within it, because the pages end there.
- The focus goes back to where it came from: from a note to the button or the entry that opened it, and from the panel to
  the button that a key had pressed. After `O`, a pointer or a chosen place the pages have it.
- After three reports of the reading position that failed, "Your place could not be saved yet." stands at the edge of
  the lower bar, until one comes through.
- A button that turns the page lies on the picture, so it shows only while the mouse is in the outer eighth of its
  side, and for the focus. A screen reader finds both at all times.
- The place of a page has the page's proportions before its picture is there, so nothing jumps. Its small picture stands
  there enlarged until the usual one comes. Where there is none either, the place says "Drawing page 61…" after one
  second. A page that fails says so in its place, with Retry, and the other pages still turn. One whose picture arrives
  and cannot be drawn has failed as well, and a cover like that has the sign of a missing one. A pair of which neither
  page came says it once, with one Retry for both.
- The text of the shown page stands beside its picture for screen readers, and every turn announces the
  page.
- A page that a link, a search result or a jump opens becomes the reading position when the member turns to another
  one, or after 20 seconds in sight. Time does not count while the tab is hidden or the panel covers the page, nor
  where it would call the issue or book read: a look at the last page, at the back matter of a book or at a note
  marks nothing as read. The way back makes the page before the jump the reading position again.

#### The panel

One panel at the right leads to the pages. It has the tabs Pages, Bookmarks and Search.

- It is 320px wide beside the pages, which make room for it. In a reader narrower than 880px they would keep less
  than 560px, so there it covers them, and the chosen page takes its place. On
  Android the width counts without what system bars and a camera take at the sides.
- The panel button and `O` open it at Pages or Bookmarks, whichever was shown last on the device. Search opens
  it at Search with the focus in the field. A button is on while one of its tabs is shown. A press on the
  button that is on closes the panel, and a press on the other changes the tab.
- The entries of the shown pages have the `selected` fill. A pointer that chooses a page leaves the focus to
  the pages, and a key leaves it in the panel.
- Escape closes the panel before it leaves the issue. The keys that turn pages rest while the focus is in the
  panel; `B`, `O` and Backspace work there as everywhere outside of a text field.
- **Pages** shows every page as a small picture with its number, in two columns, and in more where the panel
  covers a wider window. It opens with the shown page in the middle and follows a turn that leaves its view,
  until the member scrolls it. A press on a page lets it follow again. A picture that is on its way or has
  failed keeps its place with the proportions of its page, and can be pressed. Only pictures in sight or near
  it are loaded.
- While the reader shows two pages, the two of a pair stand beside each other there, too. A cover that stands alone has
  an empty place before it, and any other page that stands alone one after it. "Move pairs by one page" and the
  direction move them along.
- **Bookmarks** lists the bookmarks and highlights of the issue in the order of its pages, each with a More
  button. A bookmark has the first two lines of its note, and without one the small picture of its page, 32px wide. A
  highlight has the first two lines of its passage beside a bar in its color, and its note below. The page Bookmarks in
  the navigation lists those of all issues with the same menu, the last changed first. There the picture of the page takes
  the place of the cover. After a removed one the focus is on the next.
- **Search** has the page number and one line of the text for each result, with the found words in bold.
  Emptying the field ends the marks on the pages.
- An empty list names a key only where there is a mouse.

#### Bookmarks

- Of two pages the bookmark in the upper bar concerns the first one, and after a jump the one that it led to. The
  name of the button says which: "Bookmark page 40", "Remove the bookmark of page 40". The key is `B`.
- The sign on a page is a ribbon of 20 by 32px at the upper outer corner, 12px from the edge. It stays inside
  the part of the page that can be seen, and below the upper bar while that is shown. It has the color
  `primary` with an edge of `background`, is drawn after the paper and stays when the controls rest. The same ribbon at 60 % stands on the small pictures. The announced name of the page ends with
  "bookmarked". A bookmark with a note has three lines of writing on its ribbon, in `primary-foreground`.
- A press shows at once. When the server refuses it, the bookmark goes back to what it was and a notice says
  why.
- Of two pages side by side each takes its bookmark at its own corner while the bars are shown: a press there, over 44px
  and on Android over 48 dp, sets or removes it. At rest the corner belongs to the tap that turns.
- That corner has the printed number of many pages, so nothing is drawn there until somebody is about to press it. The
  outline of a ribbon, 1.5px in `foreground` with an edge in `background` so that it shows on white and on black, comes
  for the focus, and for a mouse within 96px of the corner in a straight line. The corner is the upper outer one of what
  is in sight of the page, or lies at the lower edge of the upper bar where that covers it. A finger gets no outline; the
  last line of its help is "Tap the upper corner of a page", "Bookmark it", while two pages stand side by side. A ribbon
  that is set always shows.
- A press on a ribbon with writing removes nothing. It opens the note, also on a page that stands alone, and the dialog has
  "Remove the bookmark" at the other end of its buttons.
- A new bookmark offers "Add a note" beside its ribbon, towards the middle of the page, for eight seconds or until the
  page is turned. The offer stays when the bars go away, and follows the bookmark's button in the order of the Tab key.
  No notice tells of a new bookmark. That of a removed one offers Undo. While an issue is open, notices stand above the
  lower bar and the buttons over it.
- A note is written in a dialog, on a phone in a sheet from below, with the page's number as its title. That of a
  highlight shows its passage above the field, in four lines at most. Nothing darkens the pages behind it. A refused
  note stays in the field with the reason. Ctrl+Enter saves.
- Words that were typed and not saved stay as long as the reader is open. The note opens with them, says "These words are
  not saved yet." and offers "Discard them". The page Bookmarks keeps them as well. The desktop app keeps them until the
  member signs out.
- "Copy all" above the list puts all marks into the clipboard as one text: the title, and each mark with its place, its
  passage and its note. On Android "Share" beside it gives the same text to another app.

#### Words and highlights

- A mouse selects by dragging from a word on, and moves an enlarged page from anywhere else. Its pointer is a
  text cursor over words, a finger over a highlight and a hand where the page can move. A finger selects the
  word that it rests on for half a second and more while it moves on; it finds a word within 16px. After that
  two handles change the ends of the selection.
- With the keyboard, Enter puts a word cursor on the first word in sight. Arrows, Home and End move it through
  the lines in reading order, and Shift with them selects, ahead of the global shortcuts. Enter goes to the bar.
  Escape ends the selection and then the cursor. The word under the cursor is scrolled into sight, and the
  controls go away for it, because the first word can lie under the upper bar.
- A selection takes whole words of one page. It is drawn line by line, and it ends when its page leaves the
  sight. A press elsewhere ends it and does nothing else.
- The bar stands above the selection, or below it where there is no room, clear of the reader's bars. It has
  Copy, Search, the four colors and Note; for a highlight also its note and Remove. From 480px of the pages' width on all
  but the colors are words, below that icons. After a color it closes, nothing
  stays selected, and no notice comes. Note opens the note first, and makes a yellow highlight when that is
  saved.
- A press on a highlight opens its bar, ahead of the controls and of a second tap. Of several the smallest
  one opens.
- A highlight shows at once. When the server refuses it, its words are selected again and a notice says why.
- Copied text has its lines closed and divided words whole. A new paragraph begins on a new line.
- A page without words says "No words on this page can be selected so far." only when somebody tries to select
  there, and asks the server again, which may have recognized them since.
- The finds of a search are outlined on the shown pages: the words of a phrase with one line around them.
  Screen readers get their number, such as "2 finds on page 40".

What lies on a page is drawn after the paper. The colors are `reader.marks` in the same tokens: `inverted` for
that paper, `light` for all others.

| Mark | Drawn as |
|---|---|
| Highlight | `fill` over the words, with one opacity for all its lines together, and a 2px `line` below each, which shows on dark pages and photos. While its bar is open each line has an outline in `line` |
| Selection | `selection`, also faded as one |
| Find | a 2px outline in `find` with an edge of 1px in `edge` at 60 %, which lets the letters around it through, and no fill |
| Chosen find | a 3px outline in `find` with the same edge, and a fill in `find` at 28 % |
| Word cursor | the same in `cursor` |

On printed, warm and dimmed paper the fill of a highlight is multiplied with the page, as ink is: a plain layer
would make black words paler, 6.3:1 under yellow instead of 17.7:1. On inverted paper it is a plain layer, which
light words keep their contrast on. Lines, outlines, the selection and the cursor are plain on every paper.

The colors are called Yellow, Green, Blue and Pink highlight, on the buttons and in the lists. Both show the
`fill` without its opacity, edged with the `line`, since the line alone makes yellow look brown.

#### The finds of a search

- Ctrl+F opens the search of the open issue or book with the focus in its field. In a comic, which has no words, the key
  stays the browser's. The bar of selected words offers "Search this issue" or "Search this book" with them.
- While a search has finds, a strip leads through them: to the previous one, the number, to the next one, and an end of
  the search. A book counts its finds, "3 of 48", and an issue its pages with finds, "3 of 12 pages". Before the first
  step and after other reading it says "48 finds" or "12 pages", and the next step begins at the pages in sight.
- F3 and Shift+F3 step, and Enter does in the field of the search. After the last find the first
  one follows, and before the first one the last. The entry of the chosen find stays in sight in the list of the panel.
- The strip stands at the end of the lower bar, in the place of the minutes. In narrow pages of a book it has the lower
  row of the bar but for the share; in those of an issue it stands on the bar. "Whole page", the way back and the offers
  stand before it in one row, and above it where they do not fit. A page that is read as text ends above all of them.
- All steps together are one jump, so one way back leads to where the search began.
- Where a whole page would show the line of a find lower than 9px, as on a phone, its column fills the window instead, with
  the line in the middle.
- The button at the end of the strip takes the finds away. Escape does the same when no panel and no bar is open.
- With an empty field the panel lists the last ten searches of this account on this device, and can forget them. Without
  any it says that words in quotation marks are found only next to each other. A press on the tab Search puts the focus
  into the field, and an arrow key leaves it on the tab.

#### The way back and the next issue

- After a jump a button on `card` says "Back to page 12"; the key is Backspace. It shows that page as large as it was
  and at the same place. It stands at the start of the lower bar, where its place is kept free so that the slider keeps
  its length, and above the bar where the pages are narrower than 720px. The slider, the page field, Home, End and the
  entries of the panel are jumps when they show other pages. A turn is none, and the button stays for four of them.
  Several jumps lead back one after the other. They are forgotten with the fifth turn, and when the issue closes.
- At the end edge the last page offers "Next issue" and the first page "Previous issue", each with the name of
  the issue. Where no newer issue follows, the last page says "This is the newest issue." and offers "All issues". The controls come into view on the last page. Keys and swipes still end there. The new issue
  takes the place of the old one in the history and keeps full screen.

#### Comics

A comic opens in the same reader. It is an issue of the kind `comic`.

- What needs words is not there: no search button, no tab Search, no selecting with the mouse, a finger or Enter,
  and no sentence about words. A finger that rests on a page still swipes or moves it afterwards. The empty list
  of bookmarks says nothing about highlights.
- The label of a comic is its number with the year, such as "No. 12, 2019", with the story as the caption. Without
  a number the story is the label, then the date, then the title. The caption is one line that ends with an
  ellipsis; a story that is the label takes two lines on a card. The upper bar of the reader shows the number and
  the story. The offers of the previous and next issue, the bookmarks of all issues and the names of files have
  the label alone.
- The issues of a comic title stand with the first one on top. The order that a member chooses there counts for
  comics alone.

#### Right to left

A title has a direction. One that is read from right to left turns the reader round:

- The next pages come in from the left, and of two pages the first stands at the right. A swipe to the right, the
  left arrow key and a tap at the left edge turn on. The offset of the pages still follows the finger.
- The turn buttons keep their places and their chevrons and change what they do: the one at the left is named
  "Next page". In the web app the chevrons in the offers of the next and previous issue point the way that the
  pages go.
- Page Down, Space and their opposites keep their meaning. On an enlarged page they go through the columns from
  right to left, and a page opens at its upper right corner.
- The slider begins at the right and fills to the left. The overview and the small pictures run from right to
  left, line by line; arrows move the focus the way they point, and Home and End lead to the first and the last
  page.
- The ribbon of a bookmark stays at the outer corner of its page.
- The offers of other issues, "Back to page 12", the panel and the bars keep their places, and the names of pages
  keep the order of reading: "Pages 2 and 3 of 64".
- The panel View has the group "Reading direction of this title" with "Left to right" and "Right to left", after "Move
  pairs by one page". It is there for comics and for any title that is read from right to left. The choice counts for
  that title, for the account on that device. A change moves nothing across the window; the pages stand turned at once.
- An administrator sets the direction for everybody in the dialog "Correct title", beside the title.

#### View and paper

- The panel View holds the pages, "Move pairs by one page" while two pages are shown, the direction where a title has
  the choice, the size unless the pages scroll, and the paper. The choices of a group stand in even columns, three in
  one row and four in two, and the chosen one has the `selected` fill and a line of 16px by 2px below its word. A paper
  has a disc of 16px before its name, in the color that white has on it. The panel is 22.5 rem wide and hangs at the end
  of the upper bar; where the reader covers the navigation it is a sheet from below, at most 70 % of the window high. In
  a window lower than 480px its groups stand in two columns from 560px of width on. Neither darkens the page, and both
  stay open after a choice, so that the page shows it. On an Android tablet it stands at the lower right, where every
  sheet of the app does.
- "Read as text" is there for an issue with words. The paragraphs of the shown pages take the place of the pages then, on
  the chosen paper, in the interface's font and the text size of the books. Page keys and Space move through them and turn
  at their ends, and two buttons at the end turn as well. A turn passes over pages without words. The choice ends with the
  open issue, and with Escape.
- As text, paragraphs whose letters are at least 1.4 times as high as the ordinary ones of the page are headlines, up to
  160 characters. The running head and the number of the page are left out: short lines above or below everything else.
  A large initial is given back to the word that it begins, and paragraphs that stand close below each other in one
  column follow each other, whatever the order of the file. What reads up the page, and letters strewn over it, stand at
  the end. Finds have the outline that they have on the page; highlights are not shown there. A tap at the edge and a
  swipe turn as on the pages, and up and down the browser scrolls. The panel has "Text size" in the place of the size,
  the same one as for books, also on the keys `+`, `-` and `0`. The text has no language, since the server does not tell
  it.
- A group is one stop of the Tab key, and its arrows choose. Escape and a press outside close the panel, and that
  press does nothing else.
- While a page is enlarged the group is called "Size, 156 %" and none of its choices is on. Either of them leads back.
- Where the upper bar has no room, the panel also has the download and full screen; on Android it has neither,
  because the reader has the whole window there and the app saves no originals. The upper bar keeps one row at 390px.
- "Help" is the last entry of the panel. With a mouse it opens the help of the keys, those of reading first and then
  what the mouse does on the pages, and for a finger "Reading by touch", which lists the gestures in one line each. Over
  a comic, and a book that has no words, neither lists what needs words.
- On Android the search has no button in pages narrower than 720 dp: it is a tab of the panel, and the title has the
  room. In a window lower than 480 dp both bars are 44 dp high there and the lower one has one row, also for a book;
  their controls take presses on the 4 dp of the page beside them.
- The buttons of the upper bar are words as far as there is room: Search, Pages or Contents and View from 560px of the
  pages' width on, Download and Full screen from 760px on. The title keeps about 200px beside them. Back and the ribbon
  stay icons. A tooltip has the whole name and the key: "Pages and bookmarks (O)".
- The choices count for all issues, for the account on that device; the direction counts for its title.
  "Move pairs by one page" belongs to the open issue.
- The paper is one color operation on the picture of a page, in the small pictures too. The tokens are
  `reader.paper` in `ui/design-tokens/tokens/reader.json`:

| Paper | Operation |
|---|---|
| As printed | none |
| Warm | multiplies the page with a warm white |
| Dimmed | multiplies the page with a grey |
| Inverted | turns lightness round and keeps the hue, photos included. Magazines and comics call it "Inverted, photos too" |

- A paper changes no layout and loads no picture again. Skeletons, the reason of a failed page, the sign of a
  bookmark and what lies on the words are not part of the picture and keep their colors.

#### Books

A book opens in the same reader, in the design of its publisher. Its text flows into the room that the window gives,
so a page has no number, and the number of pages changes with the size of the text. Everything above holds for a book
as well, except where this section says something else.

- **Page:** a plain sheet in the color of the publisher, white where the book sets none. A line of text is at most 38
  times as wide as its type is high, and the sheet stands in the middle of a wider window. Two sheets stand side by
  side from 880px on. A section begins on a new sheet, at the left one of two; the other stays empty where the last
  one ends. A section that is one picture, such as the cover, has the whole sheet for it, without the background of
  the publisher's box around it. A heading goes to the next page together with its text. Pages without words are
  passed over. "The cover alone" and "Move pairs by one page" are not there.
- **Where one is:** the lower bar shows the chapter, the share of the book that is read, and the minutes that are left
  in the chapter: "The Road North", "38 %", "12 minutes left in this chapter". The share is that of the last word in
  sight, so the last page shows 100 %. After a jump the chapter is that of its target, also where that begins on the
  second page, and with the next turn that of the first page again. The names have up to 28 rem and take their room
  before the slider, which keeps 10 rem. A book of pictures alone has no minutes.
- **Narrow pages:** below 720px the lower bar has two rows, the slider above and the words below, each 44px high for a
  finger.
- **Above the lower bar:** the words of a page end above it in every window, whatever the margins, so it lies on none of
  them and nothing moves when the bars come.
- **Way back:** it stands before the chapter, and takes the place of the chapter and the minutes where the bar has two
  rows. A long name ends with an ellipsis and without its comma, and the share is never cut. In one row that leaves the
  words less than 280 dp the way back takes the place of the chapter on Android. Where the pages scroll it goes after
  five heights of the window.
- **Slider:** it covers the whole book in shares. While it moves, a label at its thumb names the chapter and the share,
  and the pages follow when it is let go. The page field is not there. Home and End lead to the first and the last page.
- **End:** once the text of the book is over, in front of its licence and the like, or else on its last page, the lower
  bar offers "Next book" with the title: the next one of the series in the same library that can be read. Where none
  follows it offers "All books". The offer has the place of the minutes, after the strip of finds; in narrow pages the
  way back comes before it, too.
- **Names of places:** a bookmark, a highlight, a find and the way back are named by chapter and share: "The Road
  North, 38 %", "Back to The Road North, 38 %". The way back has the share that the lower bar showed there. A place
  before the first chapter has the share alone. Only the way back to the first pages says "Back to the beginning" there.
  A screen reader gets the same name at a turn.
- **Scrolling:** the third choice beside one page and two. The text runs on without pages, and the next section follows
  below a space of two margins. Arrows move by a quarter of the window, and Page keys, Space and the turn buttons by
  85 % of it. The place is the first line that is wholly in sight.
- **Enlarged:** a press on a picture within the text enlarges it until its width or its height fills the reader, and one on
  a table that was made narrower shows it at its own width. What fills the reader already keeps a press for the bars, as a
  cover, a plate and a page with a fixed layout do; a double press enlarges it 2.5 times. Two fingers, and the wheel with
  Ctrl, go up to four times. What is enlarged moves with the hand, the bars stay away, and "Whole page" stands at the
  lower edge. A press, Escape and a turn lead back too. No place is reported meanwhile.
- **On its way, or failed:** a section on its way is a blank sheet, which says "Loading the page…" after one second. One
  that fails says so in the middle of the reader, with Retry. A cover, a plate and a page with a fixed layout that is one
  picture say "Loading the picture…" after one second, in the middle of their place; the book's first picture has the
  small cover there until it comes. A picture that fails says "This picture could not be loaded." with Retry, and the
  sign of the browser for it never shows. A picture within the text keeps a place with a thin edge, its name and Retry.
  A sign in a line of text keeps its name alone. The words lie on the paper as the text does. A screen reader hears once
  what became of the pictures in sight.

The panel has the tabs Contents, Bookmarks and Search.

- **Contents** lists the chapters, each level 16px further in, down to the fourth. Behind each stands the share where it
  begins, under the heading "Begins at", and nothing below 1 %, as for a cover and a title page. The chapter in sight has
  the `selected` fill, and the list opens with it in the middle. A heading that leads nowhere is muted and takes no
  press. The list is one stop of the Tab key; Up, Down, Home and End move in it.
- **Bookmarks** shows chapter and share above each note or passage, and above the first words at a bookmark without a
  note, without a heading that names its chapter already. The page Bookmarks shows the same. **Search** shows them above the line of a find, and says how
  many finds the book has. A book of pictures alone has neither this tab nor the button for it.

Bookmarks stand at words and not at pages.

- A new bookmark stands at the character that the pages hold on to when their size changes: the first one in sight
  after a turn, and after a jump the one that it led to. Its ribbon hangs on the page that shows this character,
  whatever the size of the text, and is away when the character is out of sight.
- The button and the key `B` say what they do: "Bookmark this page" sets one, and "Remove the bookmark" takes all
  bookmarks of the page away. Undo brings all of them back. Of two pages they concern the first one, and after a jump
  the one that it led to; the ribbons are named "Bookmark the left page" and "Bookmark the right page".

Words are selected as in a magazine, with these differences.

- A passage lies in one section. It can go on over a page break and over both pages. The word cursor of the keyboard
  turns the page at its end and takes the selection along.
- Copied text has the words as the book has them, without the reading aids above Japanese characters.
- In vertical text the line of a highlight stands at the right of the words, and the arrow keys move the cursor the
  way they point.

Links keep the look that the publisher gives them.

- A press on a link goes ahead of a highlight below it. Enter on a link under the word cursor presses it.
- A link inside of the book is a jump, with the way back.
- A note is what the book marks as one. Many free books mark none, so a raised number, one in brackets and a sign such
  as * lead to a note, too, when their target is a short paragraph that leads back. In a list of chapters they jump.
- A note opens in a panel on `card` beside its number, 12px away and at most 360px wide. It has the text in the role
  `body` and the button "Go to the note". It is as high as its text, up to half of the reader, and scrolls beyond
  that. Below 768px it is a sheet from below, which darkens nothing. Escape, a press elsewhere and a turn close it, and
  the focus returns to where it was.
- A link to the web asks first: "Open baander.app in the browser?", with the whole address below, and the buttons Open
  and Cancel.

The panel View has other choices for a book, in this order. They count for all books, for the account on that device.

| Choice | Values |
|---|---|
| Pages | Two where they fit, One page, Two pages, Scroll |
| Text size | 70, 80, 90, 100, 110, 125, 150, 175, 200, 250 and 300 %, also with the keys `+`, `-` and `0`. 100 % is 18px where the publisher keeps the browser's size |
| Typeface | As printed, Sans-serif, Serif, Easy to read |
| Margins | Narrow, Normal, Wide |
| Lines | As printed, Wide, Wider |
| Paper | as for magazines, without "photos too" |

- A choice keeps the first word in sight in sight.
- In columns narrower than 30 times the size of the text the browser divides words, where the book names its language and
  the browser has a dictionary for it. Headings and code stay whole, and a publisher's own rule comes first.
- A double click selects the word below it. On a link or a highlight it is two clicks.
- "As printed" has the fonts and colors of the publisher. Each other typeface makes simple text of the book: black on
  white, with links underlined. Sizes, bold and italic words, pictures and tables stay.
- Simple text is set in Geist, in Literata, or in Atkinson Hyperlegible Next, which tells similar letters apart.
  "Easy to read" also adds 0.05 times the size of the type between letters and 0.18 times between words, but not in code
  and in scripts that space between letters tears apart. Lines that the publisher stretches over the whole width begin at
  one edge there, since the wider spaces would tear them into gaps, and words stay whole but in columns narrower than 14
  times the size of the text. What a face lacks, such as Japanese, comes from the fonts of the language. The files of a
  face load when it is chosen.
- The inverted paper turns the page and leaves pictures alone, on a white ground where they are transparent. A picture
  that stands in a line of text, such as a letter or a sign, turns with the text. Warm and Dimmed take in the pictures.
- There is no zoom.

Books of right-to-left languages follow "Right to left". Vertical text shows one page at a time in every window and
changes at once, without a movement.

A book with a fixed layout shows whole pages, scaled to the window, in the pairs that it names. A page that names no
side follows the rule for magazines: the first one alone, then two and two. The choices for text, margins and lines
are away, and the inverted paper leaves the whole page as printed, because it is one picture.

---

## Phone, tablet and TV apps

The native apps follow the colors, type roles, spacing, radii, motion and writing rules
of this document, and no platform's own style. They have no Material components, no
ripple and no elevation, and they take no colors from the wallpaper. What the system
draws itself, such as a permission prompt or the text cursor's menu, keeps the system's
look. The Android app takes its values from the generated
`ui/design-tokens/build/android/Theme.kt` and its controls from `ui/android/design`.

A window narrower than 768 dp has the phone's layout and the phone's text sizes, and a
wider one the tablet's. A window lower than 480 dp has the phone's as well, however wide it
is: most phones on their side are wider than 768 dp and have no room for the tablet's
console. A device that the system calls a TV has the TV's.

### Controls for touch and remote

- A press changes the shade of the surface through the state fills. Focus draws a ring
  of 2 dp that leaves 2 dp free. Nothing ripples, glows or bounces, and a list stops at
  its end without stretching.
- Everything that a finger presses takes presses on at least 48 dp in both directions. A link
  inside a text is as high as its line, and stands on the color of the ring while it has the
  focus.
- Every control works by touch, by keyboard, by remote and with a screen reader. An
  icon-only control has a name, and a state that shows as a color is also spoken.
- Pressing and holding a song, a cover or a poster opens its menu under the finger. The
  Menu key and Shift+F10 open the menu of the focused item.
- Text follows the person's text size up to 200 %, and the layout gives it room. Labels
  wrap, names in cards and rows end in an ellipsis, and icons and artwork keep their size.
- A question stands in a sheet: along the bottom of a phone and no wider than 480 dp, at the
  lower right of a tablet and in the middle of a TV. Back gives the answer that changes nothing, and that
  answer has the focus first.
- A notice lies above the player and says its news once. What became of an action stays for
  four seconds, or longer when the person has asked the system for more time, and offers
  Undo where the action can be taken back.
- A page that asks for one thing, such as the sign-in or a permission, has a title, a sentence
  and its buttons. What stands in the way of a person has such a page too: what happened, and
  what to do. On a phone the buttons lie along the lower edge and above the keyboard. In a
  wider window everything stands in the middle, in one column of a phone's width.
- A field for a password can show it. The code of an authenticator app stands in one wide
  field of `title` size in Geist Mono, three digits and three.
- While a password or a code can be read on the screen, no screenshot and no list of recent
  apps shows the window.
- Placeholders hold still while content loads, because a pulse takes longer than the
  120ms that a motion may.
- The Android app bundles Geist and Geist Mono, and for books Literata and Atkinson Hyperlegible Next. Text in other scripts uses the system's
  Noto fonts for now.

### Phone

- Music, Movies, TV, Radio, Podcasts, Audiobooks, Reading and Search stand along the bottom
  of every page as words without icons. A line under the word marks the open one. A kind of
  media that the app does not offer to the account has no entry.
- The words share one row while all of them fit. Otherwise they take as few rows as they
  need, with the same number in each where that fits: eight kinds take two rows, and three at
  200 % text. No word is cut, shrunk or replaced by an icon.
- A kind's sections, such as Albums and Artists, are tabs under its title. A kind opens
  at the section last shown in it. An open detail page is not remembered.
- While music or a station is loaded, a slim player strip lies above the words on every
  page, with artwork, title, play and next. A tap or an upward swipe opens the page with
  the artwork, the queue and the lyrics, and a downward swipe closes it. Without anything
  loaded there is no strip. While a person types, the strip makes room.
- That page has, from top to bottom: a bar with the way back, the list or the device that
  plays, and the device button; the artwork, the queue or the lyrics; the title and the
  position in the well; five transport buttons; and three words that choose the part above.
  A station shows "Live" in place of the position and has only play and pause, and so does a
  film on another device, which also has no words.
- A book or an episode has its own five transport buttons there, and below them four icon buttons in
  place of the words: speed, chapters, sleep timer and "Back to music". Speed and the time that is left of
  the sleep timer stand beside their icons. The chapters take the place of the artwork. The well has a line
  for the chapter, with the time in the whole item at its end, and one for the author or the show.
- A button in the well leads to the page of the book or the episode, where a song has its
  star.
- The strip of a book or an episode names the chapter in place of the artist and has "Forward 30 seconds"
  in place of next.
- On a phone held sideways the artwork, the queue or the lyrics stand beside the controls.
- While another device plays, the page has "Play here". The device button is then switched on,
  and warns when that device is lost.
- Back leads from an item to the page that opened it, at the position it had. From a section
  it leads to the first section of the kind, then to the first kind, and then out of the app.
- A press on the word of the open kind leads back to its section, and a second one to the
  first section.
- A page that is about one item has only the way back in its bar, and the item's name in the
  page. The page of an [audiobook](#audiobook) or a [podcast](#podcast) has its header there,
  and a press on Details opens a sheet, on a tablet too. Where the page is lower than 480 dp
  at the person's text size, only the way back stays in the bar and the header scrolls with
  the page. A line of 2 dp in the strongest color of the cover lies under the head of an
  album.
- A start page has a shelf for each thing worth going on with. A shelf that has nothing is
  not there.
- In a long list every row that is not loaded yet holds its place with a placeholder of its
  size.
- "Edit" on a playlist of one's own gives each song a button that removes it and a handle
  that moves it. The arrow keys and the screen reader's "Move up" and "Move down" do the same
  as the handle.
- An item without artwork has the first letter of its name on a color of its own. A station
  always does, because the app loads pictures from the person's server only. An audiobook or a
  podcast has its icon instead.
- The strip also shows what plays on another device of the person, with that device's name
  in place of the artist.
- A swipe from either edge goes back.
- The settings lie behind the round button at the top right, which shows the first letter of
  the person's name. They are one list: first the notifications, without a heading, then two groups. A setting with choices of its own opens
  them from its text, and its switch still switches it. The entry
  "Notifications" has the number of unread ones in words below it. In the list, an unread one
  has the word "Unread" before its time.

### Tablet

- A sidebar of 224 dp holds search, the kinds, the sections of the open kind, and at its
  lower end "Account and settings". Its fill marks the page that is shown. A line above the
  last entry tells that more entries lie below.
- The page stands beside it, with the name of the section as its title. It has no tabs and no
  round button, because the sidebar has both.
- A side panel of 336 dp shows the queue or the lyrics. Two buttons of the console open and
  close it, and so does a press on the title in the console.
- The panel stands beside the page in a window that is at least 1024 dp wide and wider than
  high, and is open there until the person closes it. In any other window, such as that of an
  upright tablet, it lies over the page, starts closed, and closes with Back.
- The music console lies along the bottom: five transport buttons, the well with artwork,
  title, favorite and position, and the buttons for the queue, the lyrics and the devices.
  The well is 600 dp wide in the middle, or as wide as the buttons leave it. While another
  device plays, a line above names it beside "Play here". The console stays while a person
  types, and it is not there before anything was played.
- For a book or an episode the console has its transport, and speed, chapters and the sleep timer in place
  of the queue and the lyrics. The side panel shows the chapters. Without chapters there is no panel. Where
  one row would leave the well less than 400 dp, it has a row of its own above the buttons.
- A notice is no wider than 480 dp and stands in the middle of the page above the console.
- The open kind, section, page and position stay when a window is folded, turned or
  resized, and so do an open menu, what is typed, and the music. A person who reads the lyrics
  or the queue on a phone that they unfold finds them in the panel.
- The page of a film has the whole window: no sidebar, no console, no panel.

### Video player

- The player is dark in every mood, and text over the picture lies on a `card`.
- On a phone held upright the film stands on its page: a bar with Back and the device
  button, the picture, then the title, the position in the well, five transport buttons,
  sound and subtitles, quality, "Fill the screen" and the next episodes.
- On a turned phone the picture fills the screen. A tap shows a title bar and one console.
- On a tablet the picture has the console below it and a side panel with the title, the
  text and the next episodes beside it, so nothing lies over the film.
- The controls over a picture that fills the screen go away after four seconds while the film
  plays. They stay while it is paused, while a choice is open and while a screen reader is on.
- "Skip intro", the countdown to the next episode and what went wrong lie over the lower edge
  of the picture, on a tablet at the lower end of the side panel. Subtitles stand above them.
- What is buffered is lighter than the rest of the position's track.

### TV

- These rules hold for the Android app on a TV and for the TV mode of the Qt client, which look the same.
- A TV is always dark. A rail with the places stands at the left and the open page beside
  it, inside the margins of the TV canvas, which is scaled to the screen.
- On Android the canvas is as high as 1080 pixels, with margins of 5 %. The TV mode of the Qt client has three sizes of
  text and pictures. Normal, for a computer's screen, has a canvas of 1440 pixels, Small one of 1728, and Large, for a
  screen across the room, the 1080 of Android. Its margins are 64 pixels at the sides and 54 at the top and bottom.
- A page fills its width. The tiles of a grid become a little wider or narrower, so that a full row ends at the margin.
  The picture of a detail page grows with the height of the page. Text stays in lines of about 70 characters.
- The title of a page has the role `titleLg`, the title of a row `title`.
- Every function is reachable with the arrow keys, OK, Back and play/pause.
- Exactly one element has the focus, and it shows it. A focused tile also grows by the
  focus scale of the design tokens, and nothing else changes its size.
- Focus that enters the rail lands on the open entry, whichever entry is nearest.
- A page opens with the focus on what it is for, such as Play, or on its first tile. When a list
  loses the focused element, the nearest one gets the focus.
- Back returns to the previous page and to the element that had the focus there. From a start
  page it leads to the rail, and from there out of the app. Left from the first element of a page leads
  to the rail as well.
- What moves takes 120 ms at most, and no time where less motion is asked for.
- Technical details, such as the decoder or where keys are stored, stand on a page of the settings only.
- A page has no Back button for the remote. Where the app can be used with a mouse, one shows in the margin
  while the pointer moves.
- Buttons at the right of a start page's title lead to the whole library, such as Albums.
- The page itself has the keyboard for a search or an address, at the side of what it finds.
- A search shows a row for each kind of item as soon as there is an answer for that kind. What is shown stays
  until there is an answer for the next words. A kind that could not be searched says so in the place of its row,
  with a way to try again, and the page says it once when that is so for all of them.
- OK does the main thing with a row of a list, such as playing it. A second action is a button at the end of the
  row that has the focus, one press to the right, and the row says its name while the button has the focus.
- A list of which a later part could not be read keeps what it has and says so at its end, with a way to read on:
  below a grid or a list, and as the last tile of a row.
- The choice of who is listening, a code and a PIN have the whole screen, without the rail.
- A menu, sheet or question takes the focus to its first control. When it closes, the
  element that had the focus gets it back.
- A film has the whole screen. Without controls the arrows seek and OK pauses. Every key brings the
  title and one console at the lower edge, which go away by themselves while the film plays. Back
  takes them away before it leaves the film. What can be done only now, such as Skip intro, stands
  above the console and has the focus when it appears.

---

## Anti-patterns (do not do these)

| Anti-pattern | Instead |
|-------------|---------|
| `as any` type casts | Define proper interfaces. Use generated types. |
| Backend JSON API calls made with `fetch()` | Use shared `AXIOS_INSTANCE` from `@/shared/api-client/axios-instance` or generated hooks |
| Raw `<button>` elements | Use shared `Button` component |
| `../../..` cross-feature imports | Use `@/` path aliases |
| `useState` for derived state | Use `useMemo` or derive in the render |
| `getState()` calls in render body | Wrap in `useEffect` |
| `setState` inside `useMemo` | Extract to `useEffect` |
| Two-effect blob URL pattern | Use `useImageBlob` hook (single effect) |
| `any` type | Never. Define the type. |
| Gradients on surfaces | Flat colors except the surface that holds the well |
| Drop shadows on cards | No shadows except overlays and the well's shallow inset edge and faint lower lip |
| Bounce/spring animations | ease-out only, 120ms or less |
| Visible item menu buttons beyond Movies, the Qt client's playlists and the bookmarks of an issue | Right-click opens item menus. Those also offer More for keyboard and touch. |
| Full-page reloads for navigation | React Router `<Link>` / `useNavigate()` |
| Client-side filtering on paginated data | Server-side filtering via API params |
| Inline component definitions in pages | Extract to `components/` |
| Inline "Add to playlist"/"Add to queue" buttons on list rows | Play button replacing index number on hover; other actions in context menu |

Native fetch exceptions are limited to service-worker request forwarding and
streaming interception, binary/static asset loading such as WASM, and the
playback close report and the reading position an unloading page sends with
`keepalive` from
`ui/web/src/shared/api-client/keepalive-request.ts`. They do not relax origin,
client, credential, redirect, or authentication requirements.
See `.agents/rules/frontend.md` for the implementation boundary.
