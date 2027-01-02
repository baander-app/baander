# The Engine for Books

An EPUB book is a small website: chapters in XHTML, style sheets, fonts and pictures, with no
pages. The web app, the desktop app and the Android app all have to turn that into pages, in
the publisher's design, and none of them has a view of its own that could. So one engine does
it, in the browser that each of them has: the web app itself, Qt WebEngine and Android's
WebView. It is the TypeScript package `ui/book-view`, and it has no dependencies at run time.

This page explains how the engine works and what holds it together. Its commands and events
stand with an example each in the [README of the package](../../../ui/book-view/README.md). What
a book looks like is decided in the section Books of [the design language](../../../ui/DESIGN.md).

## What the engine gets

The server prepares a book: it rebuilds each section from a list of what is allowed and writes
the result into files, which the engine loads by their address. The names are fixed.

| File | Holds |
|---|---|
| `<section>.xhtml` | a section, by its number in the reading order, from 1 |
| `s/<number>.css` | a style sheet |
| `r/<number>.<extension>` | a picture or a font |

All addresses inside of them are relative. The engine never opens an EPUB file, and it asks for
nothing else. How the files reach the browser differs: the web app has an address that the
server signs, the desktop app a scheme of its own, and the Android app an `https` address that
the app answers itself.

## Two walls around a section

Each section stands in a frame of its own with `sandbox="allow-same-origin"`. The files come
with a policy that allows their own styles, pictures and fonts and nothing else. Neither lets a
script run, so a mistake in the server's list costs the look of a page and not an account.

`allow-same-origin` is what lets the engine work at all: it measures the text in the frame from
outside. The frame and the engine therefore have to come from the same origin.

A frame without scripts has a cost that is easy to miss. WebKit runs no listener in such a
document, not even one that the page around it has put there, so a click, a key or a load inside
the frame goes unheard. The engine deals with that in four ways:

- A transparent layer lies over the frames and takes every press and swipe. The engine asks the
  frame's document what stands at that point.
- A screen reader presses links in the frame itself. The engine gives each link an address of
  its own, such as `#baander-link-4`, which leads nowhere. Chromium and Firefox report the
  click. For WebKit the engine looks at the frame's address four times a second.
- A screen reader also scrolls the frame to what it reads. The engine notices that in the same
  look and shows the whole page around it.
- Nothing tells what became of a picture. `SectionPictures` looks at each of them: one that is
  complete without a size has failed, and so has one that is on its way for 45 seconds. The Android
  app gives up slow pictures for a while, and marks them, so that they still count as coming.

## Pictures that are missing

The frame loads its pictures straight from the server. `notices.ts` draws on the page what the
reader has to know about them, in the colors of the paper: the small cover, or "Loading the
picture…" after one second, and for a failure the reason with Retry. The app is told how many
are on their way or have failed with the event `pictures`. It can ask for the address of the
files again, which may have run out, and then send `retry`. The words come from the app with
`wording`, and are English without it.

## Notes

`notes.ts` opens a note beside its number when the book marks the link as one. Many free books
do not. There a raised number, one in brackets or a sign behind words is a note as well, if its
target is a short paragraph that leads back to it. A chapter is never one.

## From a file to pages

`Sheet` holds a frame, and `SectionDocument` works on the document in it. When a section has
loaded, four things happen in order.

1. **The characters are counted.** `SectionText` walks the text once and remembers each text
   node with the number of its first character. Every place in a book, from a bookmark to a
   find, is such a number, so the engine and the server have to count alike. Both read the cases
   in `tests/Fixtures/Books/character-count.json`.
2. **The publisher's rules are freed.** Style sheets are written for one reading device. A box
   that is 200px high cuts off text that a reader has made larger, and `position: fixed` puts a
   banner over every page. `freePages` changes such rules in the style sheets of the frame, once
   and before the first layout: fixed heights become least heights, scrolling areas open, and
   widths end at the page.
3. **The root becomes columns.** The engine sets the size of the text and `column-width` on the
   root element, inline and with `important`, so that no rule of a book wins over them. Each column
   is as wide as a page, and the body has the margins beside the lines. Turning scrolls the frame
   by one sheet. Vertical text has its columns below one another and turns downwards. The engine
   also sets `--book-width` and `--book-height` to one percent of the room for the text, which the
   server writes in place of units such as `vh`.
4. **What does not fit is made to fit.** `Fitting` gives a table that is wider than the page a
   smaller `zoom`, and lets a picture that is the whole section fill the sheet. It also opens boxes
   that a browser cannot divide between two pages, because their end would be cut off.

In a column narrower than 30 times the size of the text the engine asks the browser to divide words, with `hyphens: auto`
and without `important`, so that a rule of the publisher wins. The browser draws the hyphens and adds no character, so
places and marks stay where they are. It needs the language, which the server writes into each section, and a dictionary,
which not every browser has for every language.

The last step does most of its work for Firefox, where columns can do less than in Chromium and
WebKit:

| In Firefox | The engine |
|---|---|
| `break-before: column` is unknown, so a chapter would begin in the middle of a page | reads the `page` that the server writes before it, and puts an empty box there that is as high as a page and may not be divided |
| a table or a grid stands on one page, however long it is | makes blocks of it, whose cells keep their widths |
| what is placed beside the text, such as the number of a note, slips further down with each page | ties it to its paragraph |

Two more faults are looked for after each layout. Neither Firefox nor WebKit keeps a heading with its text, so
the engine lets a heading that stands alone at the foot of a page begin the next one. WebKit can tear a picture or
place the lines of a table wrongly when it lays a section out a second time, for another size or window. The
engine then lays the section out from the start.

A page with a fixed layout goes another way. Its frame has the size that the book names, and is
scaled to the window as a whole.

To find the first character of a page, the engine asks the browser where characters stand. It
halves the text nodes and then the characters in one of them, so it takes some 25 questions and
not 300,000. This works because text stands on later pages the later it comes.

## Pages and scrolling

`PagesFlow` and `ScrollFlow` are the two ways through a book, with one interface.

`PagesFlow` keeps the section in sight and the ones before and after it, laid out ahead, so that
a turn into the next chapter has nothing to wait for. Pages of one section move inside of their
frame, and sections move with their frames.

`ScrollFlow` puts the sections below one another in one long strip, which the browser scrolls. A
section that is far away has only a guessed height. When it comes near and gets its real one,
the engine moves the strip by the difference, so what is being read stays where it is.

Both hold on to one character, the **anchor**, when the layout changes. It is where the last turn,
scroll or jump led. A change of the size does not move it, so somebody who tries five sizes ends
at the word where they began, and not five pages earlier.

## What lies on the words

`Ink` draws marks, finds, the selection and the word cursor above the frame, in layers that move
with its content. Two details have reasons that the code alone does not show:

- The browser's own selection is not used. It would run through the frame's whole document, over
  pages that nobody sees, and phones put their own menu over it.
- The inverted paper is a filter on the frame, and larger pictures are drawn once more above it.
  Only files of the book are, since the walls around the frame do not reach there. Inverting them a second time would not bring them back, because the filter cuts off strong
  colors. `backdrop-filter`, which would leave them out, does nothing in Firefox and WebKit on a
  computer without a graphics card.

## The page for the browser views

The desktop and Android apps load `dist/host.html`. It holds nothing but the engine and passes
messages to the app as JSON. The app that serves it may add `fonts.css`, whose `@font-face` rules
simple text uses. The oldest browser view that it runs in has Chromium 133, which `build.mjs` names
as its target. The two files in `dist` are built and checked in, because the builds
of these apps have no Node.js. After a change to the engine:

```bash
cd ui/book-view
yarn build
```

CI runs `yarn build:check` and fails when the files are out of date.

## Tests

```bash
cd ui/book-view
yarn install
yarn typecheck && yarn lint && yarn test
yarn test:browser
```

`yarn test` runs what needs no layout: the count of the characters, words, links and notes, and
the pairs of fixed pages. `yarn test:browser` runs everything else in Chromium, Firefox and WebKit
against `tests/browser/server.ts`, which sends the sample book in `tests/sample-book` with the
headers of the server, and a page with the policy of the web app. Ports 5196 and 5198 have to be
free. On a host without WebKit's libraries, run that project in Playwright's image:

```bash
docker run --rm --init --user "$(id -u):$(id -g)" -e HOME=/tmp --ipc=host \
  --security-opt label=disable -v "$PWD:$PWD" -w "$PWD/ui/book-view" \
  mcr.microsoft.com/playwright:v1.64.1-noble \
  node node_modules/@playwright/test/cli.js test -c tests/browser/playwright.config.ts --project=webkit
```

The image's version is the one of `@playwright/test` in `ui/book-view/package.json`.

A book that breaks the pages is worth a sample. Add its rule to `tests/sample-book/s/3.css` and an
element for it to `3.xhtml`; the test "no words are cut off, covered or outside of the page" then
covers it at three widths. `11.xhtml` is the sample for what goes on over several pages.
