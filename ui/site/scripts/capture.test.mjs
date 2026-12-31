import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import test from 'node:test';
import { awaitedLater } from './capture/application.mjs';
import {
  BOOKS_ACCOUNTS, BOOKS_LIBRARY, DISC_ACCOUNTS, FREE_BOOKS, NotReady, SAMPLE_ACCOUNTS, SAMPLE_LIBRARIES, SECOND_LISTENER, SETTINGS_KEPT_OFF,
  accountProblems, bookProblems, catalogProblems, contactSheet, coverFailures, discAccountProblems, discCatalogProblems, discLibraryProblems,
  fileName, filmProblems, libraryProblems, mergeRecords, pendingWorkProblems, readingLibraryProblems, recordEntry, settingProblems,
  settingValue, textProblems,
} from './capture/checks.mjs';
import { BIG_BUCK_BUNNY, buildFilmManifest } from './capture/film-manifest.mjs';
import { buildManifest } from './capture/library-manifest.mjs';

const manifest = buildManifest();
// The catalog as the application lists a preview that holds exactly the sample library.
const sampleCatalog = () => ({
  artists: { total: manifest.artists.length, names: [...manifest.artists] },
  albums: { total: manifest.albums.length, entries: manifest.albums.map(album => ({ title: album.title, artists: [album.artist] })) },
});
const sampleUsers = () => SAMPLE_ACCOUNTS.map(({ email, name }) => ({ email, name }));
const sampleLibraries = () => SAMPLE_LIBRARIES.map(slug => ({ name: slug, slug, scanStatus: 'completed' }));

test('a catalog that is the sample library has nothing to report', () => {
  assert.deepEqual(catalogProblems(manifest, sampleCatalog()), []);
});

test('an album and an artist the generator did not make are named', () => {
  const catalog = sampleCatalog();
  catalog.artists.names.push('Havneorkestret');
  catalog.artists.total += 1;
  catalog.albums.entries.push({ title: 'Tide Tables', artists: ['Havneorkestret'] });
  catalog.albums.total += 1;

  assert.deepEqual(catalogProblems(manifest, catalog), [
    'The catalog holds an artist the sample library does not: Havneorkestret.',
    'The catalog holds an album the sample library does not: "Tide Tables" by Havneorkestret.',
  ]);
});

test('a sample artist and a sample album the catalog lacks are named', () => {
  const catalog = sampleCatalog();
  catalog.artists.names = catalog.artists.names.filter(name => name !== 'Ruth Tranholm');
  catalog.artists.total -= 1;
  catalog.albums.entries = catalog.albums.entries.filter(album => album.title !== 'Slow Weather');
  catalog.albums.total -= 1;

  assert.deepEqual(catalogProblems(manifest, catalog), [
    'The catalog lacks the sample artist Ruth Tranholm.',
    'The catalog lacks the sample album "Slow Weather" by Ruth Tranholm.',
  ]);
});

test('a sample album under another artist is both unexpected and missing', () => {
  const catalog = sampleCatalog();
  catalog.albums.entries.find(album => album.title === 'Overgrown').artists = ['Ruth Tranholm'];

  assert.deepEqual(catalogProblems(manifest, catalog), [
    'The catalog holds an album the sample library does not: "Overgrown" by Ruth Tranholm.',
    'The catalog lacks the sample album "Overgrown" by Bregnedal.',
  ]);
});

test('a catalog larger than the application listed is refused even when the listed part matches', () => {
  const catalog = sampleCatalog();
  catalog.albums.total = 240;

  assert.deepEqual(catalogProblems(manifest, catalog), [
    `The catalog holds 240 albums and the application listed only ${manifest.albums.length} of them.`,
  ]);
});

test('the sample accounts alone pass, and an unexpected, a missing and a renamed account are named', () => {
  assert.deepEqual(accountProblems(sampleUsers()), []);

  const users = [
    { email: 'admin@baander.test', name: 'Admin User' },
    { email: 'birthe@baander.app', name: 'Birthe K.' },
    ...sampleUsers().filter(({ email }) => !['birthe@baander.app', 'grethe@baander.app'].includes(email)),
  ];
  assert.deepEqual(accountProblems(users), [
    'An account that is not a sample account exists: admin@baander.test (Admin User).',
    'The account birthe@baander.app is named "Birthe K.", not "Birthe Kjærgaard".',
    'The sample account grethe@baander.app is missing.',
  ]);
});

test('the sample libraries alone may exist, and each of them must', () => {
  assert.deepEqual(libraryProblems(sampleLibraries()), []);
  assert.deepEqual(libraryProblems([...sampleLibraries(), { name: 'Films', slug: 'films' }]), [
    'A library other than the sample libraries exists: "Films" (films).',
  ]);
  assert.deepEqual(libraryProblems(sampleLibraries().filter(({ slug }) => slug !== 'series')), ['The sample library "series" is missing.']);
  assert.deepEqual(libraryProblems([]), SAMPLE_LIBRARIES.map(slug => `The sample library "${slug}" is missing.`));
});

test('a scene about reading needs its library beside the sample libraries, and lets others for reading be there', () => {
  const libraries = [...sampleLibraries(), { name: 'Books', slug: 'books', type: 'book' }];

  assert.deepEqual(readingLibraryProblems(libraries, BOOKS_LIBRARY), ['The library "free-books" is missing.']);
  assert.deepEqual(readingLibraryProblems([...libraries, { name: 'Free books', slug: BOOKS_LIBRARY, type: 'book' }], BOOKS_LIBRARY), []);
  assert.deepEqual(readingLibraryProblems([...sampleLibraries(), { name: 'Magazines', slug: 'magazines', type: 'publication' }]), []);
  assert.deepEqual(
    readingLibraryProblems([...sampleLibraries(), { name: 'Magazines', slug: 'magazines', type: 'publication' }, { name: 'Radio plays', slug: 'plays', type: 'audiobook' }]),
    ['A library other than the sample libraries exists: "Radio plays" (plays).'],
  );
});

test('the free books are shown to the second listener alone, and a book too many, a missing one and a longer list are named', () => {
  assert.deepEqual(BOOKS_ACCOUNTS.filter(({ libraries }) => libraries?.includes(BOOKS_LIBRARY)).map(({ email }) => email), [SECOND_LISTENER]);

  const titles = FREE_BOOKS.map(({ title }) => title);
  assert.deepEqual(bookProblems({ titles, total: titles.length }), []);
  assert.deepEqual(bookProblems({ titles: [...titles.filter(title => title !== 'Flatland'), 'Fyrmesteren'], total: titles.length + 1 }), [
    `The listener sees ${titles.length + 1} books and the application listed only ${titles.length} of them.`,
    'The listener sees a book that is not one of the free books: "Fyrmesteren".',
    'The free book "Flatland" is missing.',
  ]);
});

test('a film the generator did not make, one the catalog lacks and a longer catalog are named', () => {
  const films = [...buildFilmManifest().films, BIG_BUCK_BUNNY];
  const titles = films.map(({ title }) => title);
  assert.deepEqual(filmProblems(films, { titles, total: titles.length }), []);
  assert.deepEqual(filmProblems(films, { titles: ['Somebody Else', ...titles.slice(1)], total: 40 }), [
    `The catalog holds 40 movies and the application listed only ${titles.length} of them.`,
    'The catalog holds a movie the sample films do not: "Somebody Else".',
    `The catalog lacks the sample film "${titles[0]}".`,
  ]);
});

test('the value is read from the table the settings command prints', () => {
  const table = [
    ' -------------------- ------- --------- ----------- ---------- ',
    '  Key                  Value   Default   Stored      Enforced  ',
    ' -------------------- ------- --------- ----------- ---------- ',
    '  lyrics.auto_fetch    true    false     true        yes       ',
    '  metadata.auto_sync   false   false     (default)   yes       ',
    ' -------------------- ------- --------- ----------- ---------- ',
  ].join('\n');

  assert.equal(settingValue(table, 'lyrics.auto_fetch'), 'true');
  assert.equal(settingValue(table, 'metadata.auto_sync'), 'false');
  assert.equal(settingValue(table, 'metadata.provider.tmdb.enabled'), null);
});

test('a setting that is on or cannot be read is named', () => {
  const off = Object.fromEntries(SETTINGS_KEPT_OFF.map(key => [key, 'false']));
  assert.deepEqual(settingProblems(off), []);
  assert.deepEqual(settingProblems({ ...off, 'metadata.auto_sync': undefined, 'lyrics.auto_fetch': 'true' }), [
    'The setting metadata.auto_sync is unreadable; a capture needs it off.',
    'The setting lyrics.auto_fetch is true; a capture needs it off.',
  ]);
});

test('every capture keeps the providers that ask an outside service off, and leaves the one that reads files alone', () => {
  const off = Object.fromEntries(SETTINGS_KEPT_OFF.map(key => [key, 'false']));
  for (const provider of ['musicbrainz', 'discogs', 'lastfm', 'spotify', 'tastedive', 'coverartarchive', 'tvdb', 'tmdb']) {
    const key = `metadata.provider.${provider}.enabled`;
    assert.deepEqual(settingProblems({ ...off, [key]: 'true' }), [`The setting ${key} is true; a capture needs it off.`]);
  }
  assert.deepEqual(settingProblems({ ...off, 'metadata.provider.local.enabled': 'true' }), []);
});

test('queued and running jobs and a library being scanned are named; finished and failed jobs are not', () => {
  assert.deepEqual(pendingWorkProblems({ counts: { finished: 43, failed: 2 }, running: [] }, sampleLibraries()), []);
  assert.deepEqual(
    pendingWorkProblems({ counts: { finished: 43, queued: 3, running: 1 }, running: [] }, [{ name: 'Films', slug: 'movies', scanStatus: 'scanning' }, ...sampleLibraries()]),
    ['3 background job(s) are queued.', '1 background job(s) are running.', 'The library "Films" is being scanned.'],
  );
});

test('every cover that failed stops a picture of the window, also the one of the player bar', () => {
  assert.deepEqual(coverFailures(new Map()), []);
  assert.deepEqual(coverFailures(new Map([
    ['/api/albums/uSJWFDUEzFnbd1qQoCKKv/cover', 'answered 403'],
    ['/api/artists/OiZ9LzCLTavQDBY5BPI2E/cover', 'failed: net::ERR_CONNECTION_RESET'],
  ])), [
    '/api/albums/uSJWFDUEzFnbd1qQoCKKv/cover answered 403',
    '/api/artists/OiZ9LzCLTavQDBY5BPI2E/cover failed: net::ERR_CONNECTION_RESET',
  ]);
});

test('a promise that is awaited later stays the same promise, is not reported while nothing awaits it and still rejects when awaited', async () => {
  const reported = [];
  const report = reason => reported.push(reason);
  process.on('unhandledRejection', report);
  try {
    const refusal = new Error('The window closed.');
    const promise = Promise.reject(refusal);

    assert.equal(awaitedLater(promise), promise);
    // Node reports a rejection that nothing handles once the turn it happened in is over.
    await new Promise(turn => setImmediate(turn));
    assert.deepEqual(reported, []);
    await assert.rejects(promise, refusal);
  } finally {
    process.off('unhandledRejection', report);
  }
});

test('a file is named after its picture, the view, the light appearance and the half width, in that order', () => {
  assert.equal(fileName('music', 'full', 'dark'), 'music.webp');
  assert.equal(fileName('music', 'full', 'dark', true), 'music-half.webp');
  assert.equal(fileName('music', 'full', 'light', true), 'music-light-half.webp');
  assert.equal(fileName('music', 'phone', 'dark'), 'music-phone.webp');
  assert.equal(fileName('music', 'tablet', 'light'), 'music-tablet-light.webp');
});

test('a record carries the scene, the revision, the date, the smallest text and the hash of every file', () => {
  const files = { 'music.webp': Buffer.from('dark picture'), 'music-half.webp': Buffer.from('small dark picture') };
  const sha256 = bytes => createHash('sha256').update(bytes).digest('hex');

  assert.deepEqual(recordEntry({ scene: 'equalizer', commit: 'c7c79881d', date: '2026-11-17', text: { full: 12 }, files }), {
    scene: 'equalizer',
    commit: 'c7c79881d',
    date: '2026-11-17',
    text: { full: 12 },
    files: { 'music.webp': sha256(files['music.webp']), 'music-half.webp': sha256(files['music-half.webp']) },
  });
});

test('text that a page shows under 9 px is refused, for each view down to the width another view takes over at', () => {
  // 12 px text in a 1136 px window is 9.8 px where the page shows it 930 px wide, and 3.6 px on a phone.
  const full = { width: 1136, text: 12 };
  const tablet = { width: 760, text: 12 };
  const phone = { width: 400, text: 12 };
  assert.deepEqual(textProblems({ full, tablet, phone }), []);
  assert.deepEqual(textProblems({ full, phone }), ['its full view is 1136 px wide with 12 px text, which a narrow page shows at 6.1 px']);
  assert.deepEqual(textProblems({ full }), ['its full view is 1136 px wide with 12 px text, which a narrow page shows at 3.6 px']);
  assert.deepEqual(textProblems({ full, tablet }), ['its tablet view is 760 px wide with 12 px text, which a narrow page shows at 5.4 px']);
  assert.deepEqual(textProblems({ full: { width: 1300, text: 12 }, tablet, phone: { width: 500, text: 12 } }), [
    'its full view is 1300 px wide with 12 px text, which a narrow page shows at 8.6 px',
    'its phone view is 500 px wide with 12 px text, which a narrow page shows at 8.2 px',
  ]);
  // A view narrower than its place is not enlarged.
  assert.deepEqual(textProblems({ full: { width: 300, text: 9 } }), []);
  assert.deepEqual(textProblems({ full: { width: 300, text: 8 } }), ['its full view is 300 px wide with 8 px text, which a narrow page shows at 8.0 px']);
});

test('new records replace their pictures, keep the others and are ordered by name', () => {
  const earlier = { music: { scene: 'library', note: 'kept by hand' }, 'equalizer-window': { scene: 'equalizer', date: '2026-11-01' } };
  const merged = mergeRecords(earlier, { 'equalizer-window': { scene: 'equalizer', date: '2026-11-17' }, destinations: { scene: 'playback' } });

  assert.deepEqual(Object.keys(merged), ['destinations', 'equalizer-window', 'music']);
  assert.equal(merged['equalizer-window'].date, '2026-11-17');
  assert.deepEqual(merged.music, earlier.music);
});

test('a refused picture is an error the driver tells apart from one that ends the run', () => {
  const refused = new NotReady('the Jobs tab changed between the two variants');

  assert.ok(refused instanceof Error);
  assert.equal(refused.message, 'the Jobs tab changed between the two variants');
  assert.ok(!(new Error('the run cannot go on') instanceof NotReady));
});

test('the contact sheet shows each view in its appearances with name and size, at half its pixel size', () => {
  const shots = { dark: Buffer.alloc(0), light: Buffer.alloc(0) };
  const sheet = contactSheet([
    { name: 'equalizer-curve', scene: 'equalizer', views: { full: shots, phone: { dark: shots.dark } }, sizes: { full: { width: 1728, height: 714 }, phone: { width: 780, height: 700 } } },
  ], file => `out/${file}`);

  assert.match(sheet, /<h2>equalizer-curve<\/h2>\s*<p>equalizer scene<\/p>/);
  assert.match(sheet, /<img src="out\/equalizer-curve\.webp" width="864" height="357" alt="equalizer-curve, full, dark"><figcaption>full, dark: 1728 × 714 px, shown at 864 × 357</);
  assert.match(sheet, /<img src="out\/equalizer-curve-light\.webp" width="864" height="357" alt="equalizer-curve, full, light">/);
  assert.match(sheet, /<img src="out\/equalizer-curve-phone\.webp" width="390" height="350" alt="equalizer-curve, phone, dark">/);
  assert.equal(sheet.match(/<img /g).length, 3);
});

test('the disc capture accepts its two accounts alone and names a development account', () => {
  const users = DISC_ACCOUNTS.map(({ email, name }) => ({ email, name }));
  assert.deepEqual(discAccountProblems(users), []);
  assert.deepEqual(discAccountProblems([...users, { email: 'admin@baander.test', name: 'Admin User' }]), [
    "An account that is not the disc capture's account exists: admin@baander.test (Admin User).",
  ]);
  assert.deepEqual(discAccountProblems(users.slice(1)), [`The account ${DISC_ACCOUNTS[0].email} is missing.`]);
});

test('the disc capture needs the movie library alone, of its type and at its path', () => {
  const movies = { name: 'Movies', slug: 'movies', type: 'movie', path: '/media/movies' };
  assert.deepEqual(discLibraryProblems([movies]), []);
  assert.deepEqual(discLibraryProblems([movies, { name: 'Music', slug: 'music' }]), ['A library other than the movie library exists: "Music" (music).']);
  assert.deepEqual(discLibraryProblems([{ ...movies, path: '/media/other' }]), ["The movie library's path is /media/other, not /media/movies."]);
  assert.deepEqual(discLibraryProblems([]), ['The movie library "movies" is missing.']);
});

test('the disc capture needs the photographed movie listed with a disc version', () => {
  const wanted = 'Film - Disc 1';
  assert.deepEqual(discCatalogProblems({ titles: [wanted, 'Film - Disc 2'], total: 2, discVersions: 1 }, wanted), []);
  assert.deepEqual(discCatalogProblems({ titles: ['Film - Disc 2'], total: 2, discVersions: 0 }, wanted), [
    'The catalog holds 2 movies and the application listed only 1 of them.',
    'The catalog lacks the movie "Film - Disc 1".',
  ]);
  assert.deepEqual(discCatalogProblems({ titles: [wanted], total: 1, discVersions: 0 }, wanted), ['The movie "Film - Disc 1" has no disc version.']);
});
