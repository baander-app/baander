// Retakes the website's pictures of the application from this checkout's preview:
//
//   node ui/site/scripts/capture/capture.mjs --base-url <preview url> [--out <directory>]
//     [--scene <name>] [--revision <commit>]
//
// The preview must hold the libraries of sample-library.mjs and sample-films.mjs and nothing else;
// the disc menus scene, which runs only when named, needs a preview of one movie library of disc
// backups instead, with the preconditions of its own in checks.mjs. The script first requires that
// these are the preview's only libraries, creates the sample accounts that are missing, then checks
// the preview and refuses to take a picture while anything differs: the accounts, the libraries,
// the catalog's artists, albums and films, every setting that would look a name up at a provider,
// and unfinished scans or background jobs. Once the preview passes, it grants the listeners the
// libraries and gives the films their running times. It never resets or deletes anything, and it
// opens no screen that asks a metadata or lyrics provider about a name. A record names the newest
// commit of the application, which the checkout must hold as --revision, or HEAD, has it.
//
// A scene signs in through the login page and does what its feature page tells a visitor to do.
// A step of it may work in the window of another sample account, and a scene about several
// browsers of one account also gets a window in Firefox, which needs Playwright's Firefox.
// Each picture is taken twice from one state, in the dark theme and in the light one, and a picture
// of a whole window brings crops for narrow pages, whose text stays readable there. pictures.mjs
// writes the files to ui/site/assets/screenshots and the record of every picture, which the site
// build checks the files against, to ui/site/features/captures.json. With --out, a trial run writes
// both into that directory instead. A contact sheet of the run goes to
// var/site-capture/contact-sheet.html. It needs ffmpeg and the preview's Make target.
import { spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { join, relative } from 'node:path';
import { parseArgs } from 'node:util';
import { chromium, firefox } from '@playwright/test';
import {
  SCALE, THEMES, WINDOW, chooseTheme, cropAround, leave, openFromSidebar, openWindow, playerCoverMissing, readBooks, readCatalog, readFilms, readNotifications, signIn, smallestText,
} from './application.mjs';
import {
  BOOKS_ACCOUNTS, BOOKS_LIBRARY, DISC_ACCOUNTS, NotReady, READING_ACCOUNTS, SAMPLE_ACCOUNTS, SETTINGS_KEPT_OFF, accountProblems, bookProblems,
  catalogProblems, coverFailures,
  discAccountProblems, discCatalogProblems, discLibraryProblems, filmProblems, libraryProblems, narrowViews, pendingWorkProblems,
  readingLibraryProblems,
  settingProblems, settingValue, textProblems,
} from './checks.mjs';
import { BIG_BUCK_BUNNY, buildFilmManifest } from './film-manifest.mjs';
import { buildManifest } from './library-manifest.mjs';
import { ROOT, SCRATCH, destination, newestCommit, requireEncoder, writePictures } from './pictures.mjs';
import administration from './scenes/administration.mjs';
import books from './scenes/books.mjs';
import destinations from './scenes/destinations.mjs';
import discMenus, { MOVIE, readMovies } from './scenes/disc-menus.mjs';
import equalizer from './scenes/equalizer.mjs';
import libraries from './scenes/libraries.mjs';
import library from './scenes/library.mjs';
import movies from './scenes/movies.mjs';
import parties from './scenes/parties.mjs';
import player from './scenes/player.mjs';
import playlists from './scenes/playlists.mjs';
import reading from './scenes/reading.mjs';

const SCENES = [library, movies, parties, equalizer, player, playlists, destinations, libraries, administration, discMenus, reading, books];

// What each kind of preview must hold. A scene names its kind as `preview`; the sample library is
// the default, and a run without --scene takes the sample library's scenes. A disc scene runs only
// when it is named, against a preview whose only library is one movie's disc backups. The reading
// scene and the books scene run only when named too: their previews have a library of magazines and
// one of free books beside the sample libraries.
const PREVIEWS = {
  sample: {
    accounts: SAMPLE_ACCOUNTS,
    libraryProblems,
    accountProblems,
    catalogProblems: async (page) => {
      const films = [...buildFilmManifest().films, BIG_BUCK_BUNNY];
      const listed = await readFilms(page);
      await setRuntimes(films, listed.movies);
      return [...catalogProblems(buildManifest(), await readCatalog(page)), ...filmProblems(films, listed)];
    },
  },
  reading: {
    accounts: READING_ACCOUNTS,
    libraryProblems: libraries => readingLibraryProblems(libraries),
    accountProblems,
    catalogProblems: () => [],
  },
  books: {
    accounts: BOOKS_ACCOUNTS,
    libraryProblems: libraries => readingLibraryProblems(libraries, BOOKS_LIBRARY),
    accountProblems,
    catalogProblems: async page => bookProblems(await readBooks(page)),
  },
  disc: {
    accounts: DISC_ACCOUNTS,
    libraryProblems: discLibraryProblems,
    accountProblems: discAccountProblems,
    catalogProblems: async page => discCatalogProblems(await readMovies(page), MOVIE),
  },
};
const previewOf = scene => scene.preview ?? 'sample';
const ACCOUNTS_FILE = join(SCRATCH, 'accounts.json');
// How long a console command may take, in seconds.
const CONSOLE_TIME_LIMIT = 120;

/**
 * Runs a console command in the preview's application container and returns what it printed. A
 * command that takes longer than the time limit is stopped and reported.
 */
async function consoleCommand(words, input = '') {
  const quoted = words.map(word => (/^[\w@.:=/-]+$/.test(word) ? word : `'${word}'`));
  const child = spawn('make', ['--no-print-directory', 'exec', `cmd=php bin/console ${quoted.join(' ')}`], { cwd: ROOT, stdio: 'pipe' });
  let printed = '';
  let complaints = '';
  child.stdout.on('data', (chunk) => { printed += chunk; });
  child.stderr.on('data', (chunk) => { complaints += chunk; });
  child.stdin.end(input);
  let limit;
  const code = await new Promise((done, failed) => {
    child.on('error', failed).on('close', done);
    limit = setTimeout(() => {
      child.kill();
      // What Make started may outlive it and keep its output open, so the end of that output is not waited for.
      child.stdout.destroy();
      child.stderr.destroy();
      failed(new Error(`The console command ${words[0]} did not finish in ${CONSOLE_TIME_LIMIT} seconds and was stopped.`));
    }, CONSOLE_TIME_LIMIT * 1000);
  }).finally(() => clearTimeout(limit));
  if (code !== 0) {
    throw new Error(`The console command ${words[0]} failed (exit ${code}): ${(complaints || printed).trim()}`);
  }
  return printed;
}

const consoleJson = async words => JSON.parse(await consoleCommand([...words, '--json']));
const listUsers = () => consoleJson(['app:user:list', '--limit=100']);
const listLibraries = () => consoleJson(['app:library:list']);

/** Creates the accounts the preview lacks and returns every account's password, by address. */
async function ensureAccounts(accounts) {
  const passwords = JSON.parse(await readFile(ACCOUNTS_FILE, 'utf8').catch(() => '{}'));
  const present = new Set((await listUsers()).map(user => user.email));
  for (const account of accounts.filter(({ email }) => !present.has(email))) {
    // The password is kept before the account exists, so no account is left without one.
    passwords[account.email] = randomBytes(18).toString('base64url');
    await mkdir(SCRATCH, { recursive: true });
    await writeFile(ACCOUNTS_FILE, `${JSON.stringify(passwords, null, 2)}\n`, { mode: 0o600 });
    const elevated = account.roles.some(role => role !== 'user');
    await consoleCommand(
      ['app:user:create', account.email, account.name, '--password', ...account.roles.map(role => `--role=${role}`), ...(elevated ? ['--force'] : [])],
      passwords[account.email],
    );
    console.log(`Created the sample account ${account.email}.`);
  }
  for (const { email } of accounts) {
    if (!passwords[email]) {
      throw new Error(`No password for ${email} is kept in ${relative(ROOT, ACCOUNTS_FILE)}. Set one with app:user:reset-password and record it there.`);
    }
  }
  return passwords;
}

/**
 * Grants each sample listener the libraries. Granting twice changes nothing, so this runs on every
 * capture, which also repairs a grant that failed after its account was created.
 */
async function grantLibraries(accounts) {
  await Promise.all(accounts.flatMap(({ email, libraries = [] }) => (
    libraries.map(library => consoleCommand(['app:library:member:grant', email, library]))
  )));
}

/** Gives the sample films their running times, which the local metadata provider does not read, unless they have them. */
async function setRuntimes(films, movies) {
  const missing = movies.filter(movie => !movie.runtime).map(movie => [movie.publicId, films.find(film => film.title === movie.title)?.minutes]);
  await Promise.all(missing.filter(([, minutes]) => minutes).map(([id, minutes]) => consoleCommand(['app:movie:update', id, '--runtime', String(minutes)])));
}

/** What the console can tell is wrong with the preview. */
async function previewProblems(kind) {
  const [users, libraries, work, listed] = await Promise.all([
    listUsers(), listLibraries(), consoleJson(['app:monitor:status']), consoleCommand(['app:settings:list']),
  ]);
  const settings = SETTINGS_KEPT_OFF.map(key => [key, settingValue(listed, key)]);
  return [
    ...kind.accountProblems(users),
    ...kind.libraryProblems(libraries),
    ...settingProblems(Object.fromEntries(settings)),
    ...pendingWorkProblems(work, libraries),
  ];
}

function refuseOver(problems) {
  if (problems.length > 0) {
    throw new Error(`The preview is not ready for a capture:\n${problems.map(problem => `  ${problem}`).join('\n')}`);
  }
}

/**
 * Stops the picture when its view is not finished: something lies over the page or a cover is
 * missing. A picture of an open dialog or menu names it as its `overlay`; that one must be open
 * and the others must not.
 */
async function requireFinishedView({ page, covers }, clip, wholeWindow, overlay) {
  await page.mouse.move(0, 0);
  for (const [name, selector] of [['dialog', '[role="dialog"]'], ['menu', '[role="menu"]'], ['notice', '[data-sonner-toast]']]) {
    const wanted = name === overlay;
    await page.locator(selector).first().waitFor({ state: wanted ? 'visible' : 'hidden', timeout: 15000 }).catch(() => {
      throw new NotReady(wanted ? `the ${name} the picture is of is not open` : `a ${name} lies over the page`);
    });
  }
  for (let waited = 0; covers.pending.size > 0; waited += 100) {
    if (waited >= 15000) throw new NotReady(`a cover is still loading: ${[...covers.pending].map(request => new URL(request.url()).pathname).join(', ')}`);
    await page.waitForTimeout(100);
  }
  // The application draws a placeholder where a cover failed, and nothing on the page says where
  // that is. A window shows every cover on screen, so a failure anywhere stops it; a crop is judged
  // by the images inside it, and its scene checks the covers it expects there.
  const [failure] = coverFailures(covers.failed);
  if (wholeWindow && failure) {
    throw new NotReady(`a cover did not load: ${failure}`);
  }
  if (wholeWindow && await playerCoverMissing(page)) {
    throw new NotReady('the player bar shows no cover for the song that is playing');
  }
  const unloaded = await page.evaluate(frame => [...document.images].filter((image) => {
    const box = image.getBoundingClientRect();
    const inFrame = box.right > frame.x && box.left < frame.x + frame.width && box.bottom > frame.y && box.top < frame.y + frame.height;
    return inFrame && !(image.complete && image.naturalWidth > 0);
  }).length, clip);
  if (unloaded > 0) throw new NotReady(`${unloaded} image(s) in the frame have not loaded`);
}

const pngSize = png => ({ width: png.readUInt32BE(16), height: png.readUInt32BE(20) });

/**
 * Takes one picture in both themes from the state the window is in. A page too narrow to read the
 * whole picture in shows a crop of it: the rectangle a step's `phone` and `tablet` functions
 * return, or the picture's upper left part when the step names none. A step whose window lays its
 * parts out anew when it is narrow names a `phoneWindow` instead, and the phone view is the picture
 * taken in a window of that size, between its `enter` and its `leave` when it has them.
 */
async function takePicture(session, step, scene) {
  const { page, appearance } = session;
  const picture = { name: step.picture, scene: scene.name, film: step.film ?? false, views: {}, sizes: {}, text: {} };
  for (const theme of Object.keys(THEMES)) {
    await chooseTheme(appearance, page, theme);
    await step.before?.({ page });
    const clipIn = async size => (step.kind === 'window'
      ? { x: 0, y: 0, ...size }
      : cropAround(step.region({ page }), { underOverlay: Boolean(step.overlay), margin: step.margin ?? 0, window: size }));
    const clips = { full: await clipIn(WINDOW) };
    const text = await smallestText(page, clips.full);
    for (const [view, width] of narrowViews(clips.full.width, text)) {
      const { x, y, height } = clips.full;
      clips[view] = step[view] ? await step[view]({ page }) : { x, y, width, height: view === 'phone' ? Math.min(height, 560) : height };
    }
    await requireFinishedView(session, clips.full, step.kind === 'window', step.overlay);
    const shoot = async (view, clip) => {
      // Playwright hides the text cursor with a style of its own unless told to leave it.
      const png = await page.screenshot({ clip, caret: 'initial' });
      const size = pngSize(png);
      const earlier = picture.sizes[view] ??= size;
      if (size.width !== earlier.width || size.height !== earlier.height) {
        throw new NotReady(`its ${view} view is ${earlier.width} × ${earlier.height} px in one theme and ${size.width} × ${size.height} in the other`);
      }
      (picture.views[view] ??= {})[theme] = png;
      picture.text[view] = await smallestText(page, clip);
    };
    if (step.phoneWindow) delete clips.phone;
    for (const [view, clip] of Object.entries(clips)) await shoot(view, clip);
    if (step.phoneWindow) {
      const { width, height, enter, leave } = step.phoneWindow;
      await enter?.({ page });
      await page.setViewportSize({ width, height });
      await step.before?.({ page });
      await shoot('phone', await clipIn({ width, height }));
      await page.setViewportSize(WINDOW);
      await leave?.({ page });
    }
  }
  await chooseTheme(appearance, page, 'dark');

  for (const [view, { width, height }] of Object.entries(picture.sizes)) {
    // A window is the whole window; a crop is no wider than it and halves to whole pixels.
    const allowed = view === 'full' && step.kind === 'window'
      ? width === WINDOW.width * SCALE && height === WINDOW.height * SCALE
      : width <= WINDOW.width * SCALE && width % 2 === 0 && height % 2 === 0;
    if (!allowed) throw new NotReady(`${width} × ${height} px is not a size the ${view} view of a ${step.kind} picture may have`);
  }
  const readable = Object.entries(picture.text).filter(([, text]) => text !== null)
    .map(([view, text]) => [view, { width: picture.sizes[view].width / SCALE, text }]);
  const [tooSmall] = textProblems(Object.fromEntries(readable));
  if (tooSmall) throw new NotReady(tooSmall);
  return picture;
}

async function main() {
  const { values } = parseArgs({ options: { 'base-url': { type: 'string' }, out: { type: 'string' }, scene: { type: 'string' }, revision: { type: 'string' } } });
  const scenes = values.scene ? SCENES.filter(scene => scene.name === values.scene) : SCENES.filter(scene => previewOf(scene) === 'sample');
  if (!values['base-url'] || scenes.length === 0) {
    throw new Error(`Usage: node ui/site/scripts/capture/capture.mjs --base-url <preview url> [--out <directory>] [--scene ${SCENES.map(scene => scene.name).join('|')}]`);
  }
  await requireEncoder();
  const commit = await newestCommit(['src', 'ui/web'], values.revision);
  // A preview whose libraries are not the sample library alone gets no accounts, and a grant
  // never names a library that does not exist.
  const kind = PREVIEWS[previewOf(scenes[0])];
  refuseOver(kind.libraryProblems(await listLibraries()));
  const passwords = await ensureAccounts(kind.accounts);
  refuseOver(await previewProblems(kind));
  await grantLibraries(kind.accounts);

  const browser = await chromium.launch({ args: ['--mute-audio'] });
  const browsers = [browser];
  const pictures = [];
  const refused = [];
  try {
    // One signed-in window per account for the scenes, and a second for choosing the theme.
    const sessions = new Map();
    const sessionOf = async (email) => {
      if (!sessions.has(email)) {
        const account = { email, password: passwords[email] };
        const session = await openWindow(browser, values['base-url']);
        await signIn(session.page, account);
        await readNotifications(session.page);
        const { page: appearance } = await openWindow(browser, values['base-url'], 1);
        await signIn(appearance, account);
        await openFromSidebar(appearance, 'Settings', '/settings');
        sessions.set(email, { ...session, appearance });
      }
      return sessions.get(email);
    };
    // A scene about several browsers of one account names the other makes it needs. It gets a
    // window in each, signed in as its account through the login page, which stays open until
    // the run ends. Firefox is launched as silent as Chromium is.
    const otherBrowsersOf = async (scene) => {
      const others = {};
      for (const make of scene.otherBrowsers ?? []) {
        const other = await { firefox }[make].launch({ firefoxUserPrefs: { 'media.volume_scale': '0.0' } });
        browsers.push(other);
        ({ page: others[make] } = await openWindow(other, values['base-url']));
        await signIn(others[make], { email: scene.account, password: passwords[scene.account] });
      }
      return others;
    };

    refuseOver(await kind.catalogProblems((await sessionOf(scenes[0].account)).page));

    for (const scene of scenes) {
      const session = await sessionOf(scene.account);
      await chooseTheme(session.appearance, session.page, 'dark');
      const others = await otherBrowsersOf(scene);
      for (const step of scene.steps) {
        console.log(`${scene.name}: ${step.picture ?? step.title}`);
        // A step may name another sample account; it then works in, or is a picture of, that account's window.
        const window = step.account ? await sessionOf(step.account) : session;
        if (!step.picture) {
          await step.run({ page: window.page, others });
          continue;
        }
        try {
          pictures.push(await takePicture(window, step, scene));
        } catch (error) {
          if (!(error instanceof NotReady)) throw error;
          refused.push(`${step.picture}: ${error.message}`);
          console.error(`  not taken: ${error.message}`);
        }
      }
    }
  } catch (error) {
    // The window as the failed step left it says more than the step's error.
    const windows = browsers.flatMap(each => each.contexts()).flatMap(context => context.pages());
    await Promise.allSettled(windows.map((window, index) => window.screenshot({ path: join(SCRATCH, `failure-${scenes[0].name}-${index}.png`) })));
    throw error;
  } finally {
    // A window that cannot leave or a browser that cannot close must not take the place of the
    // error that ended the run, and every browser is asked to close whatever the others answer.
    const windows = browsers.flatMap(each => each.contexts()).flatMap(context => context.pages());
    await Promise.allSettled(windows.map(window => leave(window)));
    await Promise.allSettled(browsers.map(each => each.close()));
  }

  refused.push(...await writePictures(pictures, destination(values.out), commit));
  if (refused.length > 0) {
    throw new Error(`Not taken:\n${refused.map(reason => `  ${reason}`).join('\n')}`);
  }
}

try {
  await main();
} catch (error) {
  console.error(error.stack);
  process.exitCode = 1;
}
