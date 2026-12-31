// The parts of the picture capture that need no browser and no running application: what the
// preview must hold before a picture is taken, how each difference is worded, how a single picture
// is refused, and what the capture record and the contact sheet contain.
import { createHash } from 'node:crypto';

/**
 * A picture the driver will not take, with the reason as a lowercase phrase. The run records it as
 * not taken and goes on with the next picture; any other error ends the run.
 */
export class NotReady extends Error {}

// The slugs of the libraries the preview may have: the generated music, films and series.
export const SAMPLE_LIBRARIES = ['music', 'movies', 'series'];

// The addresses of the sample accounts that have a part of their own in the scenes: the listener,
// the second listener, whom a playlist is shared with, and the administrator.
export const LISTENER = 'birthe@baander.app';
export const SECOND_LISTENER = 'kaj@baander.app';
export const ADMINISTRATOR = 'grethe@baander.app';
// The one whose pictures show how music plays, on an account that no other scene plays on, so that
// the scenes can be taken at the same time.
export const PLAYER_LISTENER = 'inger@baander.app';
// The two who only join a watch party.
export const GUESTS = ['lis@baander.app', 'verner@baander.app'];

// The only accounts the preview may have. A listener is granted the sample libraries; an
// administrator sees every library without a grant.
export const SAMPLE_ACCOUNTS = [
  { email: LISTENER, name: 'Birthe Kjærgaard', roles: ['user'], libraries: SAMPLE_LIBRARIES },
  { email: SECOND_LISTENER, name: 'Kaj Mortensen', roles: ['user'], libraries: SAMPLE_LIBRARIES },
  { email: GUESTS[0], name: 'Lis Damgaard', roles: ['user'], libraries: SAMPLE_LIBRARIES },
  { email: GUESTS[1], name: 'Verner Toft', roles: ['user'], libraries: SAMPLE_LIBRARIES },
  { email: PLAYER_LISTENER, name: 'Inger Thorsen', roles: ['user'], libraries: SAMPLE_LIBRARIES },
  { email: ADMINISTRATOR, name: 'Grethe Sønderby', roles: ['admin', 'super-admin'] },
];

// The metadata providers that look a title up at an outside service; the local provider reads files only.
export const ONLINE_PROVIDERS = ['musicbrainz', 'discogs', 'lastfm', 'spotify', 'tastedive', 'coverartarchive', 'tvdb', 'tmdb'];

// The server settings a capture keeps off, so that no sample name and no disc's name is sent to an
// outside service: the two automatic lookups and each online provider's switch.
export const SETTINGS_KEPT_OFF = ['metadata.auto_sync', 'lyrics.auto_fetch', ...ONLINE_PROVIDERS.map(id => `metadata.provider.${id}.enabled`)];

const albumLabel = (title, artists) => `"${title}" by ${artists.join(', ')}`;

/**
 * How the application's catalog differs from the sample library, one sentence per difference.
 *
 * `catalog` is what the application listed: `artists` and `albums` each hold the `names` or
 * `entries` it returned and the `total` it reported.
 */
export function catalogProblems(manifest, catalog) {
  const problems = [];
  for (const [kind, listed] of [['artists', catalog.artists.names], ['albums', catalog.albums.entries]]) {
    if (catalog[kind].total > listed.length) {
      problems.push(`The catalog holds ${catalog[kind].total} ${kind} and the application listed only ${listed.length} of them.`);
    }
  }

  const sampleArtists = new Set(manifest.artists);
  const listedArtists = new Set(catalog.artists.names);
  for (const name of listedArtists.difference(sampleArtists)) {
    problems.push(`The catalog holds an artist the sample library does not: ${name}.`);
  }
  for (const name of sampleArtists.difference(listedArtists)) {
    problems.push(`The catalog lacks the sample artist ${name}.`);
  }

  const sampleAlbums = new Set(manifest.albums.map(album => albumLabel(album.title, [album.artist])));
  const listedAlbums = new Set(catalog.albums.entries.map(album => albumLabel(album.title, album.artists)));
  for (const album of listedAlbums.difference(sampleAlbums)) {
    problems.push(`The catalog holds an album the sample library does not: ${album}.`);
  }
  for (const album of sampleAlbums.difference(listedAlbums)) {
    problems.push(`The catalog lacks the sample album ${album}.`);
  }
  return problems;
}

/** How the application's accounts, as `app:user:list --json` prints them, differ from the sample accounts. */
export function accountProblems(users) {
  const problems = [];
  for (const user of users) {
    const sample = SAMPLE_ACCOUNTS.find(account => account.email === user.email);
    if (!sample) {
      problems.push(`An account that is not a sample account exists: ${user.email} (${user.name}).`);
    } else if (sample.name !== user.name) {
      problems.push(`The account ${user.email} is named "${user.name}", not "${sample.name}".`);
    }
  }
  for (const sample of SAMPLE_ACCOUNTS) {
    if (!users.some(user => user.email === sample.email)) {
      problems.push(`The sample account ${sample.email} is missing.`);
    }
  }
  return problems;
}

/** How the libraries, as `app:library:list --json` prints them, differ from the sample libraries alone. */
export function libraryProblems(libraries) {
  const present = new Set(libraries.map(library => library.slug));
  return [
    ...libraries.filter(library => !SAMPLE_LIBRARIES.includes(library.slug))
      .map(library => `A library other than the sample libraries exists: "${library.name}" (${library.slug}).`),
    ...SAMPLE_LIBRARIES.filter(slug => !present.has(slug)).map(slug => `The sample library "${slug}" is missing.`),
  ];
}

/** How the films the application lists differ from the sample films, one sentence per difference. */
export function filmProblems(films, listed) {
  const titles = new Set(films.map(film => film.title));
  const present = new Set(listed.titles);
  return [
    ...(listed.total > listed.titles.length ? [`The catalog holds ${listed.total} movies and the application listed only ${listed.titles.length} of them.`] : []),
    ...present.difference(titles).values().map(title => `The catalog holds a movie the sample films do not: "${title}".`),
    ...titles.difference(present).values().map(title => `The catalog lacks the sample film "${title}".`),
  ];
}

// The library of magazines that the reading scene shows, beside the sample libraries, which stay as they are.
export const READING_LIBRARY = 'magazines';
export const READING_ACCOUNTS = SAMPLE_ACCOUNTS.map((account, index) => (index === 0 ? { ...account, libraries: [...account.libraries, READING_LIBRARY] } : account));

// The library of free books that the books scene shows, to the second listener alone.
export const BOOKS_LIBRARY = 'free-books';
export const BOOKS_ACCOUNTS = SAMPLE_ACCOUNTS.map(account => (account.email === SECOND_LISTENER ? { ...account, libraries: [...account.libraries, BOOKS_LIBRARY] } : account));

// The books of that library, each with the address it came from. Their texts are in the public domain.
// The edition of the last one has the license CC BY-SA 3.0, so its picture needs a credit.
export const FREE_BOOKS = [
  { title: 'Flatland', source: 'https://standardebooks.org/ebooks/edwin-a-abbott/flatland' },
  { title: 'The Adventures of Sherlock Holmes', source: 'https://standardebooks.org/ebooks/arthur-conan-doyle/the-adventures-of-sherlock-holmes' },
  { title: 'War and Peace', source: 'https://standardebooks.org/ebooks/leo-tolstoy/war-and-peace/louise-maude_aylmer-maude' },
  { title: 'Frankenstein; or, The modern Prometheus', source: 'https://www.gutenberg.org/ebooks/84' },
  { title: "Le Fantôme de l'Opéra", source: 'https://www.gutenberg.org/ebooks/62215' },
  { title: 'Pride and Prejudice', source: 'https://www.gutenberg.org/ebooks/1342' },
  { title: 'Samlede Værker, Andet Bind', source: 'https://www.gutenberg.org/ebooks/24747' },
  { title: 'Skizzen einer Fußreise durch Oesterreich, Steiermark, Kärnthen, Salzburg, Berchtesgaden, Tirol und Baiern nach Wien,', source: 'https://www.gutenberg.org/ebooks/78026' },
  { title: 'The Gold Horns', source: 'https://www.gutenberg.org/ebooks/29124' },
  { title: 'To verdener', source: 'https://www.gutenberg.org/ebooks/41045' },
  { title: 'Ved Vejen', source: 'https://www.gutenberg.org/ebooks/13175' },
  { title: '羅生門', source: 'https://www.gutenberg.org/ebooks/1982' },
  { title: '草枕', source: 'https://github.com/IDPF/epub3-samples/tree/main/30/kusamakura-japanese-vertical-writing' },
];

/**
 * How the libraries differ from the sample libraries and the one for reading that a scene shows.
 * Other libraries for reading may be there too.
 */
export function readingLibraryProblems(libraries, shown = READING_LIBRARY) {
  return [
    ...libraryProblems(libraries.filter(({ type }) => type !== 'publication' && type !== 'book')),
    ...(libraries.some(({ slug }) => slug === shown) ? [] : [`The library "${shown}" is missing.`]),
  ];
}

/** How the books that the listener sees differ from the free books, one sentence per difference. */
export function bookProblems({ titles, total }) {
  const free = new Set(FREE_BOOKS.map(({ title }) => title));
  const present = new Set(titles);
  return [
    ...(total > titles.length ? [`The listener sees ${total} books and the application listed only ${titles.length} of them.`] : []),
    ...present.difference(free).values().map(title => `The listener sees a book that is not one of the free books: "${title}".`),
    ...free.difference(present).values().map(title => `The free book "${title}" is missing.`),
  ];
}

// The slug and container path of the only library a disc capture's preview may have: a movie
// library whose folder holds one movie's disc backups, mounted read-only from dev.local.json.
export const DISC_LIBRARY = { slug: 'movies', type: 'movie', path: '/media/movies' };

// The accounts of a disc capture: the listener, granted the movie library, and the administrator,
// who sees every library and lets the preview's development super administrator be deleted.
export const DISC_ACCOUNTS = [{ ...SAMPLE_ACCOUNTS[0], libraries: [DISC_LIBRARY.slug] }, SAMPLE_ACCOUNTS.at(-1)];

/** How the accounts differ from the disc capture's accounts alone. */
export function discAccountProblems(users) {
  const problems = [];
  for (const user of users) {
    const own = DISC_ACCOUNTS.find(account => account.email === user.email);
    if (!own) {
      problems.push(`An account that is not the disc capture's account exists: ${user.email} (${user.name}).`);
    } else if (own.name !== user.name) {
      problems.push(`The account ${user.email} is named "${user.name}", not "${own.name}".`);
    }
  }
  for (const own of DISC_ACCOUNTS.filter(account => !users.some(user => user.email === account.email))) {
    problems.push(`The account ${own.email} is missing.`);
  }
  return problems;
}

/** How the libraries, as `app:library:list --json` prints them, differ from the one movie library. */
export function discLibraryProblems(libraries) {
  const problems = libraries
    .filter(library => library.slug !== DISC_LIBRARY.slug)
    .map(library => `A library other than the movie library exists: "${library.name}" (${library.slug}).`);
  const movies = libraries.find(library => library.slug === DISC_LIBRARY.slug);
  if (!movies) {
    problems.push(`The movie library "${DISC_LIBRARY.slug}" is missing.`);
  } else {
    for (const field of ['type', 'path']) {
      if (movies[field] !== undefined && movies[field] !== DISC_LIBRARY[field]) {
        problems.push(`The movie library's ${field} is ${movies[field]}, not ${DISC_LIBRARY[field]}.`);
      }
    }
  }
  return problems;
}

/**
 * How the movie catalog differs from what a disc capture needs. `movies` holds the `titles` the
 * application listed, the `total` it reported and how many of the wanted movie's versions open a
 * disc menu, `discVersions`. Each disc backup of the library's folder is a movie of its own when
 * no provider names it, so the catalog may hold one per backup; the wanted one must be listed.
 */
export function discCatalogProblems({ titles, total, discVersions }, wanted) {
  const problems = [];
  if (total > titles.length) {
    problems.push(`The catalog holds ${total} movies and the application listed only ${titles.length} of them.`);
  }
  if (!titles.includes(wanted)) {
    problems.push(`The catalog lacks the movie "${wanted}".`);
  } else if (discVersions < 1) {
    problems.push(`The movie "${wanted}" has no disc version.`);
  }
  return problems;
}

/** The value of a setting in the table `app:settings:list` prints, as the JSON literal it shows, or null. */
export function settingValue(table, key) {
  return table.split('\n').map(line => line.trim().split(/\s{2,}/)).find(([name]) => name === key)?.[1] ?? null;
}

/** The settings among `values`, keyed by setting, that are not off. */
export function settingProblems(values) {
  return SETTINGS_KEPT_OFF
    .filter(key => values[key] !== 'false')
    .map(key => `The setting ${key} is ${values[key] ?? 'unreadable'}; a capture needs it off.`);
}

/** The scans and background jobs that have not finished, from `app:monitor:status --json` and the library list. */
export function pendingWorkProblems(status, libraries) {
  const problems = ['queued', 'running']
    .filter(state => (status.counts[state] ?? 0) > 0)
    .map(state => `${status.counts[state]} background job(s) are ${state}.`);
  for (const library of libraries.filter(({ scanStatus }) => scanStatus === 'scanning')) {
    problems.push(`The library "${library.name}" is being scanned.`);
  }
  return problems;
}

/** The cover requests that stop a picture of the whole window, each as its address and outcome. */
export function coverFailures(failed) {
  return [...failed].map(([address, outcome]) => `${address} ${outcome}`);
}

// The largest a picture file may be, which the site build requires as well.
export const FILE_BYTES = 500_000;

/**
 * The name of one file of a picture. The `full` view exists in the captured width and in half of
 * it; a `tablet` and a `phone` view are crops for narrow pages.
 */
export function fileName(name, view, theme, half = false) {
  return `${name}${view === 'full' ? '' : `-${view}`}${theme === 'light' ? '-light' : ''}${half ? '-half' : ''}.webp`;
}

// The smallest size, in CSS pixels, at which text in a picture may stand on a page.
const READABLE = 9;
// The narrowest a view is shown, in CSS pixels, on the pages the site serves it to: a phone crop on
// a 390 px phone, a tablet crop from a 641 px page and a whole window from a 994 px page.
const NARROWEST = { phone: 342, tablet: 577, full: 930 };

// The widest crop of a step that names none, by view.
const CROP_WIDTHS = { phone: 416, tablet: 768 };

/** The crops a picture needs for narrow pages, each with the width in which its smallest text can be read there. */
export function narrowViews(width, text) {
  return Object.entries(CROP_WIDTHS)
    .filter(([view]) => text !== null && text * NARROWEST[view] / width < READABLE)
    .map(([view, widest]) => [view, Math.min(widest, 2 * Math.floor(text * NARROWEST[view] / READABLE / 2))]);
}

/**
 * Why text in a picture would be too small to read, one phrase per view, from the `width` and the
 * smallest `text` of each view in the application's own pixels. A page that has no crop for its
 * width shows the next wider view.
 */
export function textProblems(views) {
  const shownDownTo = {
    phone: NARROWEST.phone,
    tablet: views.phone ? NARROWEST.tablet : NARROWEST.phone,
    full: views.tablet ? NARROWEST.full : views.phone ? NARROWEST.tablet : NARROWEST.phone,
  };
  return Object.entries(views).flatMap(([view, { width, text }]) => {
    const size = text * Math.min(1, shownDownTo[view] / width);
    return size >= READABLE ? [] : [`its ${view} view is ${width} px wide with ${text} px text, which a narrow page shows at ${size.toFixed(1)} px`];
  });
}

/**
 * The record of one picture: which scene took it, of which application commit, when, the smallest
 * text in each view and the hash of every file. `files` maps a file's name to its bytes.
 */
export function recordEntry({ scene, commit, date, text, files }) {
  const sha256 = bytes => createHash('sha256').update(bytes).digest('hex');
  return { scene, commit, date, text, files: Object.fromEntries(Object.entries(files).map(([file, bytes]) => [file, sha256(bytes)])) };
}

/** The records with the new entries put in, ordered by picture name; records of other pictures are kept. */
export function mergeRecords(existing, entries) {
  const merged = { ...existing, ...entries };
  return Object.fromEntries(Object.keys(merged).toSorted().map(name => [name, merged[name]]));
}

const escapeHtml = text => String(text).replace(/[&<>"]/g, character => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[character]);

/**
 * A page that shows every picture for review, each view in the appearances it was captured in and
 * at the size a visitor sees at most.
 *
 * Each picture has a `name`, a `scene` and the `sizes` of its views in pixels, and `address` gives
 * a file's path relative to the page.
 */
export function contactSheet(pictures, address) {
  const figure = (picture, view, theme) => {
    const { width, height } = picture.sizes[view];
    return `<figure><img src="${escapeHtml(address(fileName(picture.name, view, theme)))}" width="${width / 2}" height="${height / 2}" alt="${escapeHtml(picture.name)}, ${view}, ${theme}"><figcaption>${view}, ${theme}: ${width} × ${height} px, shown at ${width / 2} × ${height / 2}</figcaption></figure>`;
  };
  const sections = pictures.map(picture => `<section>
  <h2>${escapeHtml(picture.name)}</h2>
  <p>${escapeHtml(picture.scene)} scene</p>
  <div class="pair">${Object.entries(picture.views).flatMap(([view, shots]) => Object.keys(shots).map(theme => figure(picture, view, theme))).join('')}</div>
</section>`);
  return `<!doctype html>
<html lang="en">
<meta charset="utf-8">
<title>Captured pictures</title>
<style>
  body { margin: 2rem; background: #808080; color: #fff; font: 14px/1.4 system-ui, sans-serif; }
  section { margin-bottom: 3rem; }
  h2 { margin: 0; font-size: 1.25rem; }
  p { margin: 0.25rem 0 0.75rem; }
  .pair { display: flex; flex-wrap: wrap; gap: 1rem; align-items: flex-start; }
  figure { margin: 0; }
  img { display: block; }
</style>
<h1>Captured pictures</h1>
${sections.join('\n')}
</html>
`;
}
