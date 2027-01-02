# Book view

`@baander/book-view` shows the prepared files of an EPUB book: page by page or scrolling, in the design of the
publisher. The web app uses it directly. The desktop and Android apps load it as a page in their browser views and speak
to it over a bridge. All three send the same commands and hear the same events.

The engine runs in Chromium 133 and later, which is the oldest WebView of the Android app, and in current Firefox and
Safari.

The engine shows a book and reports what happens on its pages. It asks the network for nothing but the files of the
book, keeps nothing, and knows no account. What an app does with a bookmark, a link or a tap is the app's affair.

| Command | |
|---|---|
| `yarn typecheck`, `yarn lint`, `yarn test` | types, the web app's lint rules, and the tests that need no layout |
| `yarn test:browser` | the tests in Chromium, Firefox and WebKit |
| `yarn build` | writes `dist/host.html` and `dist/host.js` for the browser views |
| `yarn build:check` | fails when `dist` is not what the sources build |

[The engine for books](../../docs-book/part-2-developer-guide/development/book-view.md) in the developer guide explains
how it works.

## Use it

In the web app, import the source, as with `ui/shared`. Vite builds it along.

```ts
import { BookView } from '../../book-view/src/index.ts'

const view = new BookView(element, event => { /* … */ })
view.send({ type: 'open', /* … */ })
view.close()
```

`Book` answers what an app wants to know without a view, for the label of the slider or the minutes that are left:

```ts
import { Book } from '../../book-view/src/index.ts'

const book = new Book(sections, chapters, rightToLeft)
book.shareOf({ section: 2, character: 1386 }) // 0.268
book.placeAt(0.268) // { section: 2, character: 1386 }
book.chapterAt({ section: 2, character: 1386 }) // the index in `chapters`, or null before the first one
```

`SectionText` counts the characters of a section in its document, for the words at a place that no page shows:

```ts
const { body } = new DOMParser().parseFromString(file, 'application/xhtml+xml')
new SectionText(body).passage(1386, 1476)
```

The element needs a size. The engine gives it a tab stop, the role `group` and the title of the book as its name, and
takes the keys while it has the focus.

In a browser view, serve `dist/host.html` and `dist/host.js` from the origin that also serves the files of the book.
`window.baanderBook.send(command)` takes a command or its JSON. Events go as JSON to `postMessage` of a bridge:

- An app that can put `window.baanderBookBridge` there before the page runs needs nothing else. Android's
  `WebViewCompat.addWebMessageListener` does that. Commands may come back through its `onmessage`.
- An app that has its bridge later calls `window.baanderBook.connect({ postMessage: text => … })` and gets what has
  happened until then. That is the way for Qt's web channel.

The page also asks for `fonts.css` beside it. The app answers with the `@font-face` rules of the families that it names in
`simpleFont`, with their files at the same origin, or with 404: simple text then has the fonts of the system.

A browser view that reads its files on a few threads can give up pictures that take long, and ask for them again when there
is room. So that the pages do not call them missing, the app marks each of them with the attribute `data-baander-waiting`
within 200 ms. To ask for one again it takes the mark away and sets the address of the picture once more. Android's
`PictureLine` does this.

The page does not take the focus by itself, because the hosts differ:

- The desktop app keeps the focus in QML and sends each key as `key`. With the focus in the page, Orca would keep the
  arrow keys for itself.
- The Android app keeps the focus outside of the view, too, and sends each key as `key`.

A screen reader that cannot reach into the view, as in the desktop app, gets its words from the app: `place.pages` has
the text of each page, and `cursor` the word that the keys have led to.

## Places

A place is a section and a character in it: `{ "section": 3, "character": 120 }`. Sections count from 1 in the reading
order of the book and characters from 0. A place stands before its character, and a passage holds the characters from
`start` up to, but not including, `end`. The server counts the characters by the same rule, and
`tests/Fixtures/Books/character-count.json` holds both to it.

A share counts the characters of the linear sections, from 0 to 1, as the server counts the progress. `Book` counts it
for the web app; the client core has to count the same way.

Boxes are in CSS pixels from the upper left corner of the engine's element.

## Commands

### `open`

Shows a book. Sections and chapters come as the API gives them. `files` is the address of the prepared files and ends with
a slash. `at` is where to begin: every target that `go` takes. A place in a section that the book does not have opens it
at its start.

```json
{
  "type": "open",
  "files": "/api/books/files/0198f0a2/1798700400/signature/",
  "title": "Den lille pige med svovlstikkerne",
  "language": "da",
  "rightToLeft": false,
  "sections": [
    { "number": 1, "length": 1, "linear": true, "fixedSize": null, "side": null },
    { "number": 2, "length": 5120, "linear": true, "fixedSize": null, "side": null },
    { "number": 3, "length": 33, "linear": true, "fixedSize": { "width": 600, "height": 800 }, "side": "left" }
  ],
  "chapters": [{ "title": "Sneen", "place": { "section": 2, "character": 0 } }],
  "look": {
    "flow": "pages",
    "pages": "fitting",
    "size": 18,
    "margins": "normal",
    "lines": "printed",
    "paper": "printed",
    "simple": false
  },
  "marks": [{ "id": "0198f0b1", "section": 2, "start": 40, "end": 95, "color": "yellow" }],
  "at": { "section": 2, "character": 40 },
  "enlarges": true
}
```

`enlarges` is optional. With it a press on a picture within the text enlarges that until its width or its height fills the
view, and one on a table that was made narrower shows that at its own width. A cover or another page that is one picture,
a page with a fixed layout, and a picture that fills the view already leave a press to the app; a double press or two
fingers enlarge them. Two fingers, and the wheel with Ctrl,
go up to four times. What is enlarged moves with the hand. A press, Escape, a turn, a jump and another layout lead back.

`wording` is optional, and so is each of its words. They stand on the pages in the place of what is not there, and are
English without the app:

```json
{
  "wording": {
    "loadingPage": "Loading the page…",
    "loadingPicture": "Loading the picture…",
    "pictureFailed": "This picture could not be loaded.",
    "retry": "Retry"
  }
}
```

The engine draws them on the paper that is chosen. A section and a page that is one picture say after a second that they
are on their way. A picture that has failed says so, or within the text by its own name, with a button that loads it
again. A small one in a line of text keeps what the browser shows for it.

### `cover`

The address of a small picture of the cover. Where the book begins with a section that is one picture, it stands in the
place of that until the large one is there. `null` takes it away. An app sends it after `open`, as soon as it has it.

```json
{ "type": "cover", "address": "blob:https://baander.app/0198f0a2" }
```

### `files`

The address of the files has changed, because the one before it runs out. What is shown stays, and later sections come
from the new address.

```json
{ "type": "files", "files": "/api/books/files/0198f0a2/1798704000/signature/" }
```

### `look`

Another look. The first word that was in sight stays in sight.

```json
{
  "type": "look",
  "look": {
    "flow": "scroll",
    "pages": "one",
    "size": 27,
    "margins": "wide",
    "lines": "wide",
    "paper": "inverted",
    "simple": true,
    "simpleFont": "\"Geist Variable\", sans-serif",
    "still": true,
    "roomBelow": 97
  }
}
```

| Field | Values |
|---|---|
| `flow` | `pages`, `scroll` |
| `pages` | `fitting` for two pages from 880 px on, `one`, `two` |
| `size` | the size of ordinary text in CSS pixels; 18 is 100 % |
| `margins` | `narrow`, `normal`, `wide` |
| `lines` | `printed`, `wide`, `wider` |
| `paper` | `printed`, `warm`, `dimmed`, `inverted` |
| `simple` | leaves out the fonts and colors of the publisher |
| `simpleFont` | the font families of simple text; the page's own `@font-face` rules for them are taken along |
| `simpleSpacing` | optional: what simple text adds between `letters` and to the spaces between `words`, as shares of the size of the type, such as `{ "letters": 0.05, "words": 0.18 }`. Justified lines begin at one edge then, and words stay whole except in columns below 14 times the size of the type. Code keeps its own spacing, and so do scripts that space between letters tears apart, such as Arabic, Devanagari, Thai, Chinese, Japanese and Korean |
| `still` | turns without a movement; without a value the setting of the system counts |
| `roomBelow` | what the app needs at the lower edge of the pages for its controls, in CSS pixels; the words of a page end above it, and a smaller value than the margin changes nothing |

### `marks` and `finds`

All highlights of the book, and the finds of a search, which are outlined. Each replaces what was sent before.

```json
{ "type": "marks", "marks": [{ "id": "0198f0b1", "section": 2, "start": 40, "end": 95, "color": "blue" }] }
```

```json
{ "type": "finds", "finds": [{ "section": 2, "start": 310, "end": 318, "chosen": true }] }
```

`chosen` is optional. It marks the words of the find that somebody has stepped to with a fill and a thicker line.

### `choose`

The highlight whose bar is open gets an outline. `null` takes it away.

```json
{ "type": "choose", "mark": "0198f0b1" }
```

### `go`

Jumps to a place, to an element as a link names it, to a share of the book, or to `"start"` or `"end"`.

```json
{ "type": "go", "to": { "section": 7, "character": 1200 } }
```

```json
{ "type": "go", "to": { "section": 7, "element": "n12" } }
```

```json
{ "type": "go", "to": { "share": 0.42 } }
```

### `turn`

1 turns on in reading order and -1 back. Scrolling text moves by 85 % of the window. While the section in sight is on
its way, the last turn waits for it.

```json
{ "type": "turn", "by": 1 }
```

### `key`

A key that the app has received, by its name in the DOM. Arrows, Page keys, Space, Home, End, Enter and Escape do what the
design says, also for the word cursor. The engine takes these keys by itself while its element has the focus, and leaves
an event alone that somebody has prevented.

```json
{ "type": "key", "key": "ArrowRight", "shift": false }
```

### `select`

Selects the words of a passage that is in sight, for a highlight that the server refused. `null` ends the selection and
the word cursor.

```json
{ "type": "select", "passage": { "section": 2, "start": 40, "end": 95 } }
```

### `retry`

Loads the sections in sight again that have failed, and the pictures that have failed in them.

```json
{ "type": "retry" }
```

### `focus`

Gives the keys to the pages. The web app sends it when the reader opens, and the Android app after `ready`. The desktop
app never does.

```json
{ "type": "focus" }
```

## Events

### `ready`

The engine takes commands.

```json
{ "type": "ready" }
```

### `place`

What is in sight, whenever that changes. `by` is `open`, `jump`, `turn`, `scroll` or `layout`; only a turn and a scroll
tell where somebody reads. `end` stands behind the last character in sight, whatever section that is in: at the end of a
section it is the length of that section, and not the beginning of the next one. `share.start` is the place of the slider and `share.end` the share that is read. `chapter` is
the index of the chapter that `held` lies in, or `null` before the first one: after a jump that of its target, also on the
second page, and after a turn that of the first page. `pages` has one entry for each page in
sight, in reading order, and one for the window while the text scrolls: a bookmark hangs on the page whose `start` and
`end` hold its place. `text` is what the page says, with a line for each paragraph and the names of its pictures. `held` is a character in sight that stays there when the size or the look
of the pages changes, so a bookmark there keeps its ribbon. `around` has up to 32 characters before and after the place, by which it is found again when the
text changes.

```json
{
  "type": "place",
  "by": "turn",
  "start": { "section": 2, "character": 1386 },
  "end": { "section": 2, "character": 2810 },
  "held": { "section": 2, "character": 1386 },
  "share": { "start": 0.268, "end": 0.545 },
  "chapter": 0,
  "pages": [{
    "start": { "section": 2, "character": 1386 },
    "end": { "section": 2, "character": 2810 },
    "text": "skyndte sig over gaden.\nDer gik nu den lille pige på de nøgne små fødder, …",
    "box": { "left": 314, "top": 0, "width": 812, "height": 900 }
  }],
  "around": { "before": "og dem tabte den lille, da hun ", "after": "skyndte sig over gaden." }
}
```

### `edge`

Somebody turned past the first (`start`) or the last page (`end`).

```json
{ "type": "edge", "side": "end" }
```

### `enlarged`

A part of the pages is shown larger from now on: a `picture`, a `table` that was made narrower, or a `page` with a fixed
layout. With `null` they have their own size again. The app keeps its bars away meanwhile and offers a way back, which is
the key Escape. The event comes only to an app that sent `enlarges` with `open`.

```json
{ "type": "enlarged", "part": "picture" }
```

### `tap`

A press on nothing in particular, near the left or the right edge or in the middle. `hand` is `mouse` or `finger`.

```json
{ "type": "tap", "zone": "middle", "hand": "finger" }
```

### `selection`

What is selected, at each change. `settled` is false while the hand still moves, and the bar waits for that. `asked` is
true after Enter, which asks for the focus in the bar. `box` holds the lines in sight.

```json
{
  "type": "selection",
  "selected": {
    "section": 2,
    "start": 40,
    "end": 63,
    "text": "det sneede og det begyndte",
    "around": { "before": "Det var så grueligt koldt; ", "after": " at blive mørk aften" },
    "box": { "left": 380, "top": 212, "width": 240, "height": 24 },
    "hand": "mouse",
    "settled": true,
    "asked": false
  }
}
```

```json
{ "type": "selection", "selected": null }
```

### `cursor`

The keys have led the word cursor to a word, for the announcement. `selected` is the number of selected words, or 0.

```json
{ "type": "cursor", "word": "svovlstikker", "selected": 3 }
```

### `mark`

A highlight was pressed. The app opens its bar beside `box` and sends `choose`.

```json
{ "type": "mark", "mark": "0198f0b1", "box": { "left": 380, "top": 212, "width": 240, "height": 48 }, "hand": "finger" }
```

### `note`

A link was pressed that leads to a note: one that the book marks, or a number or sign that is raised or stands in
brackets, whose target is a short paragraph with a link back. `label` has no brackets. `content` is the note as paragraphs of runs, without the design of the
book, so that each app shows it in its own type. `to` is its place, for "Go to the note". A note that cannot be found
comes as a `link`.

```json
{
  "type": "note",
  "from": { "section": 2, "character": 455 },
  "to": { "section": 2, "character": 4980 },
  "label": "1",
  "content": [
    [
      { "text": "Fortællingen blev trykt i ", "bold": false, "italic": false, "raised": false },
      { "text": "Dansk Folkekalender", "bold": false, "italic": true, "raised": false },
      { "text": " for 1846.", "bold": false, "italic": false, "raised": false }
    ]
  ],
  "box": { "left": 466, "top": 460, "width": 8, "height": 16 },
  "hand": "mouse"
}
```

### `link`

Another link was pressed. The engine does not follow it: the app keeps the way back and sends `go` with `to`, or asks
before it opens an `address` outside of the book.

```json
{
  "type": "link",
  "from": { "section": 2, "character": 1010 },
  "to": { "section": 7, "element": "t3" },
  "label": "den arabiske udgave",
  "box": { "left": 380, "top": 650, "width": 210, "height": 18 },
  "hand": "mouse"
}
```

```json
{
  "type": "link",
  "from": { "section": 2, "character": 1040 },
  "to": { "address": "https://books.baander.app/svovlstikker" },
  "label": "udgiveren på nettet",
  "box": { "left": 380, "top": 668, "width": 190, "height": 18 },
  "hand": "keys"
}
```

### `section`

What became of a section in sight: `loading`, `shown` or `failed`. The engine draws a blank sheet for the first and the
last. The app says why nothing is there and offers another try with `retry`. An address that has run out fails too, so
an app sends `files` first.

```json
{ "type": "section", "section": 4, "state": "failed" }
```

### `pictures`

How many pictures in sight are named as on their way or have failed. It comes whenever that changes, and when another try
has failed like the one before it; with two zeros nothing is missing any more. The pages themselves say it and have a
button, so an app needs the event only for a screen reader that cannot reach into the view, and to ask for a new address
of the files before it sends `retry`. Enter loads failed pictures again on pages that have no word for the word cursor.

```json
{ "type": "pictures", "loading": 0, "failed": 1 }
```

### `key`

A key that the pages have no use for, while they have the focus. The desktop and Android apps need it for their own
shortcuts. The web app hears the same key from the DOM and leaves this event alone.

```json
{ "type": "key", "key": "b", "shift": false, "control": false, "alt": false, "meta": false }
```
