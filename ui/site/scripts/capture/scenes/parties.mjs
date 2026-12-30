// The pictures of the watch parties page, taken in the host's window and in a friend's. Three
// sample accounts meet in a party room: they watch Big Buck Bunny together, then share a jam, and
// one of them opens the room's link while the next party runs. The steps follow the page's guide:
// start from the menu of a film or a song, invite by name, join from the link, press Start. The
// room, the films, the songs and who adds them are stated here. The scene ends every party it
// starts and deletes the room with its recaps, so a later run begins as this one did.
import {
  WINDOW, albumCard, cropAround, detailsPanel, openAlbums, openMovie, restPointer, scrollToTop,
} from '../application.mjs';
import { GUESTS, NotReady, SECOND_LISTENER } from '../checks.mjs';
import { BIG_BUCK_BUNNY } from '../film-manifest.mjs';

const [HOST, FRIEND] = GUESTS;
const OTHER_FRIEND = SECOND_LISTENER;
const INVITED = ['Verner Toft', 'Kaj Mortensen'];
const EVERYBODY = INVITED.length + 1;
const ROOM = 'Friday night in';

// With four waiting films the panel scrolls far enough to show the people, the queue and the controls together.
const QUEUED_FILMS = { [FRIEND]: ['Midwinter Tram', 'The Lighthouse Census'], [OTHER_FRIEND]: ['Umbrella Weather', 'Cactus Frequency'] };
// The rabbit watches a butterfly leave to the right: the seconds of the film the picture may be
// taken in, and where the party is sent before, so that everybody plays in step again by then.
const MOMENT = { from: 480, to: 480.7, seek: 464 };
// One song each: more would not fit in the panel beside the people.
const FIRST_SONG = { album: 'Low Tide Radio', title: 'Driftwood Transmitter' };
const QUEUED_SONGS = { [FRIEND]: { album: 'Paper Satellites', title: 'Tin Can Telephone' }, [OTHER_FRIEND]: { album: 'Sunday Engine', title: 'Marigold Hour' } };
// The covers beside the jam: the first of the two columns the picture shows, the last column, and the end of the second row.
const COVERS = ['Glass Harbour', 'Golden Static', 'Overgrown'];
// The film of the party that runs when the room's page is photographed.
const NEXT_FILM = 'The Orchard Machine';

// The widths of the panel beside the page: narrow enough for two columns of covers beside it, and
// so wide that the room's page is readable on a phone. Each account gets the width it had back.
const PANEL = { jam: 300, room: 440 };
const usualWidth = {};

// The addresses of the room and of the watch party, read from the host's window as the scene goes on.
const links = {};

const region = (page, name) => page.getByRole('region', { name, exact: true });
const partyTab = page => page.getByRole('tab', { name: 'Party', exact: true });

/** Chooses an entry of the menu on a film's page. */
async function chooseForFilm(page, title, entry) {
  await openMovie(page, title);
  await page.getByRole('button', { name: `Options for ${title}`, exact: true }).click();
  await page.getByRole('menuitem', { name: entry, exact: true }).click();
}

/** Chooses an entry of the context menu of a song on its album's page. */
async function chooseForSong(page, { album, title }, entry) {
  await page.goto('/music');
  if (entry === 'Add to party') await partyTab(page).waitFor();
  await openAlbums(page);
  await albumCard(page, album).click();
  await detailsPanel(page).getByRole('img', { name: album, exact: true }).waitFor();
  await detailsPanel(page).getByRole('button', { name: 'Open', exact: true }).click();
  await page.waitForURL(url => /^\/music\/albums\/[^/]+$/.test(url.pathname));
  await page.locator('main').getByText(title, { exact: true }).click({ button: 'right' });
  await page.getByRole('menuitem', { name: entry, exact: true }).click();
}

/** Waits until the application says that a film or song joined the party's queue, and until that notice is gone. */
async function added(page) {
  const notice = page.locator('[data-sonner-toast]').filter({ hasText: 'Added to the party.' }).first();
  await notice.waitFor();
  await notice.waitFor({ state: 'hidden', timeout: 15000 });
}

/** Starts a party in the room from the dialog that a menu's "in a room" entry opens, and returns the room's address. */
async function startInRoom(page) {
  await page.getByRole('button', { name: `Start in ${ROOM}`, exact: true }).click();
  await region(page, 'Ready check').waitFor();
  return page.getByRole('link', { name: ROOM, exact: true }).getAttribute('href');
}

async function invite(page, name) {
  const search = region(page, 'Invite').getByRole('searchbox', { name: 'Find people by name', exact: true });
  await search.fill(name);
  const person = region(page, 'Invite').getByRole('list', { name: 'Find people by name', exact: true }).getByRole('listitem').filter({ hasText: name });
  await person.getByRole('button', { name: 'Invite', exact: true }).click();
  await person.getByRole('button', { name: 'Invited', exact: true }).waitFor();
  await search.fill('');
}

/** Opens the link of a party or of the room, as somebody who was sent it does, and joins. */
async function joinFrom(page, link) {
  await page.goto(link);
  await page.getByRole('button', { name: 'Join', exact: true }).click();
  await region(page, 'Queue').waitFor();
}

/** Starts playback once every member has loaded the first item. */
async function startForEverybody(page) {
  const check = region(page, 'Ready check');
  await check.getByText(`${EVERYBODY} of ${EVERYBODY} ready`, { exact: true }).waitFor({ timeout: 60000 });
  await check.getByRole('button', { name: 'Start', exact: true }).click();
  await check.waitFor({ state: 'hidden' });
}

/** Waits until the panel says of every member that they play in step. */
const everybodyInStep = page => region(page, 'People').getByText('In sync', { exact: true }).nth(EVERYBODY - 1).waitFor({ timeout: 60000 });

async function endParty(page) {
  await region(page, 'Controls').getByRole('button', { name: 'End party', exact: true }).click();
  await page.getByRole('dialog').or(page.getByRole('alertdialog')).filter({ hasText: 'End the party?' })
    .getByRole('button', { name: 'End party', exact: true }).click();
  await region(page, 'The party has ended.').getByRole('button', { name: 'Close', exact: true }).click();
}

/**
 * Scrolls the party panel until a section begins this many pixels below the top of what the panel
 * shows. Headless Chromium does not scroll it by the mouse wheel in full screen.
 */
async function scrollPanelTo(page, name, gap) {
  const reached = await region(page, name).evaluate((section, wanted) => {
    let panel = section.parentElement;
    while (!/auto|scroll/.test(getComputedStyle(panel).overflowY)) panel = panel.parentElement;
    const below = () => Math.round(section.getBoundingClientRect().top - panel.getBoundingClientRect().top);
    panel.scrollBy(0, below() - wanted);
    return below();
  }, gap);
  if (Math.abs(reached - gap) > 1) throw new Error(`The party panel shows its section ${name} ${reached} px below its top, not ${gap}.`);
}

/** Drags the edge of the panel beside the page until the panel is this wide, and returns how wide it was. */
async function widenPanel(page, width) {
  const panel = page.locator('aside').filter({ has: page.getByRole('tab', { name: 'Queue', exact: true }) });
  // A page that has just opened gives the panel the account's own width once it has read it.
  await page.waitForTimeout(1500);
  const { x, width: before } = await panel.boundingBox();
  await page.mouse.move(x + 1, 300);
  await page.mouse.down();
  await page.mouse.move(x + 1 + before - width, 300, { steps: 5 });
  await page.mouse.up();
  await restPointer(page);
  if (Math.round((await panel.boundingBox()).width) !== width) throw new Error(`The panel beside the page did not become ${width} px wide.`);
  return before;
}

/** Seeks the party's film with one press on its timeline. */
async function seekFilm(page, seconds) {
  const thumb = page.getByRole('slider', { name: 'Seek video', exact: true });
  const { x, y, width, height } = await page.locator('[data-slot="slider"]').filter({ has: thumb }).boundingBox();
  await page.mouse.click(x + width * seconds / Number(await thumb.getAttribute('aria-valuemax')), y + height / 2);
  // The title does nothing when pressed; the press takes the focus mark off the timeline.
  await page.getByRole('heading', { name: BIG_BUCK_BUNNY.title, level: 1 }).click();
  await restPointer(page);
}

/**
 * Sends the party to shortly before the moment and waits for the moment with everybody in step.
 * The film plays on, so the picture shows the party as it is: running. A busy preview may bring
 * the friends back in step too late; it has the film ready when the party is sent back again.
 */
async function reachMoment({ page }) {
  for (let tries = 0; tries < 6; tries += 1) {
    await seekFilm(page, MOMENT.seek);
    // The members report how far they are off only once the seek is over.
    await page.waitForFunction(({ seek, from }) => {
      const { currentTime } = document.querySelector('video');
      return currentTime > seek + 6 && currentTime < from;
    }, MOMENT, { timeout: 60000 });
    await everybodyInStep(page);
    const moment = await page.waitForFunction(({ from, to }) => {
      const { currentTime } = document.querySelector('video');
      return currentTime >= from && (currentTime <= to ? 'shown' : 'missed');
    }, MOMENT, { timeout: 60000 });
    if (await moment.jsonValue() === 'shown') return;
  }
  throw new NotReady('the film was past its moment each time before everybody was in step');
}

/** Ends a party the host is still in and deletes the room, whether this run made them or one that stopped half-way. */
async function tidy(page) {
  await page.goto('/party/rooms');
  await page.getByRole('heading', { name: 'Party rooms', exact: true, level: 1 }).waitFor();
  await page.waitForTimeout(1500);
  if (await partyTab(page).isVisible()) {
    await partyTab(page).click();
    await region(page, 'Controls').or(region(page, 'The party has ended.')).first().waitFor();
    if (await region(page, 'Controls').isVisible()) await endParty(page);
  }
  const remove = page.getByRole('button', { name: `Delete ${ROOM}`, exact: true });
  while (await remove.count() > 0) {
    const rooms = await remove.count();
    await remove.first().click();
    await page.getByRole('dialog').getByRole('button', { name: 'Delete room', exact: true }).click();
    await page.getByRole('dialog').waitFor({ state: 'hidden' });
    await page.waitForFunction(([label, before]) => document.querySelectorAll(`[aria-label="${label}"]`).length < before, [`Delete ${ROOM}`, rooms]);
  }
}

/** Marks an account's notifications read, which its pictures in other scenes would count beside the bell. */
async function readNotifications(page) {
  const bell = page.getByRole('button', { name: /^\d+ unread notifications?$/ });
  if (!await bell.isVisible()) return;
  await bell.click();
  await page.getByRole('button', { name: 'Mark all read', exact: true }).click();
  await page.keyboard.press('Escape');
  await page.getByRole('button', { name: 'Notifications', exact: true }).waitFor();
}

const joinAndQueueFilms = account => ({
  title: `Join as ${account} and queue two films`,
  account,
  run: async ({ page }) => {
    await joinFrom(page, links.party);
    for (const film of QUEUED_FILMS[account]) {
      await page.goto('/movies/browse');
      // The menu offers the party only once the application has read which one the account is in.
      await partyTab(page).waitFor();
      await chooseForFilm(page, film, 'Add to party');
      await added(page);
    }
    // From here on the friend watches on the party's page, not in the small picture beside another one.
    await page.goto(links.party);
    await region(page, 'Queue').waitFor();
  },
});

const joinAndQueueSong = account => ({
  title: `Join the jam from the room's link as ${account} and queue a song`,
  account,
  run: async ({ page }) => {
    await joinFrom(page, links.room);
    await chooseForSong(page, QUEUED_SONGS[account], 'Add to party');
    await added(page);
  },
});

const readInvitations = account => ({
  title: `Read the notifications of ${account}`,
  account,
  run: ({ page }) => readNotifications(page),
});

const fromRight = width => () => ({ x: WINDOW.width - width, y: 0, width, height: WINDOW.height });

export default {
  name: 'parties',
  account: HOST,
  steps: [
    {
      title: 'Create the party room',
      run: async ({ page }) => {
        await tidy(page);
        await page.getByRole('textbox', { name: 'Room name', exact: true }).fill(ROOM);
        await page.getByRole('button', { name: 'Create room', exact: true }).click();
        await page.getByRole('link', { name: ROOM, exact: true }).waitFor();
      },
    },
    {
      title: 'Start a watch party in it and invite two friends',
      run: async ({ page }) => {
        await chooseForFilm(page, BIG_BUCK_BUNNY.title, 'Start a watch party in a room…');
        links.room = await startInRoom(page);
        await page.waitForURL(url => /^\/party\/[^/]+$/.test(url.pathname));
        links.party = new URL(page.url()).pathname;
        for (const name of INVITED) await invite(page, name);
      },
    },
    joinAndQueueFilms(FRIEND),
    joinAndQueueFilms(OTHER_FRIEND),
    {
      title: 'Start the film and show it on the full screen',
      run: async ({ page }) => {
        await startForEverybody(page);
        await page.getByRole('button', { name: 'Full screen', exact: true }).click();
        await page.getByRole('button', { name: 'Exit full screen', exact: true }).waitFor();
        await scrollPanelTo(page, 'People', 18);
      },
    },
    {
      // The host's window: the film, and beside it the people, the queue and the host's controls.
      picture: 'parties',
      kind: 'window',
      film: true,
      overlay: 'dialog',
      before: reachMoment,
      tablet: fromRight(768),
      phone: fromRight(456),
    },
    {
      title: 'End the watch party and start a jam in the room',
      run: async ({ page }) => {
        await page.getByRole('button', { name: 'Exit full screen', exact: true }).click();
        await endParty(page);
        await chooseForSong(page, FIRST_SONG, 'Start a jam in a room…');
        await startInRoom(page);
      },
    },
    joinAndQueueSong(FRIEND),
    joinAndQueueSong(OTHER_FRIEND),
    {
      title: 'Start the jam and look through the albums',
      run: async ({ page }) => {
        await startForEverybody(page);
        await openAlbums(page);
        await partyTab(page).click();
        usualWidth[HOST] = await widenPanel(page, PANEL.jam);
        await scrollToTop(page);
        for (const album of COVERS) await albumCard(page, album).waitFor();
        await everybodyInStep(page);
        // At this height the queue ends with the second row of covers, and the host's controls begin below the picture.
        await scrollPanelTo(page, 'People', 42);
      },
    },
    {
      // Two columns of covers, and beside them the people and the songs of the jam.
      picture: 'parties-jam',
      kind: 'crop',
      margin: 8,
      before: ({ page }) => everybodyInStep(page),
      region: ({ page }) => [albumCard(page, COVERS[0]), albumCard(page, COVERS[2]), region(page, 'People'), region(page, 'Queue')],
      phone: ({ page }) => cropAround([albumCard(page, COVERS[1]), albumCard(page, COVERS[2]), region(page, 'People'), region(page, 'Queue')], { margin: 8 }),
    },
    {
      title: 'End the jam and start the next watch party in the room',
      run: async ({ page }) => {
        await widenPanel(page, usualWidth[HOST]);
        await endParty(page);
        await chooseForFilm(page, NEXT_FILM, 'Start a watch party in a room…');
        await startInRoom(page);
      },
    },
    {
      title: "Open the room's link as a friend",
      account: OTHER_FRIEND,
      run: async ({ page }) => {
        await page.goto(links.room);
        await page.getByRole('button', { name: 'Join', exact: true }).waitFor();
        await region(page, 'Past parties').getByText('Jam', { exact: true }).waitFor();
        usualWidth[OTHER_FRIEND] = await widenPanel(page, PANEL.room);
      },
    },
    {
      // The room's name and owner, the party that is on with its Join button, and the parties before it.
      picture: 'parties-room',
      kind: 'crop',
      account: OTHER_FRIEND,
      margin: 16,
      region: ({ page }) => [page.getByRole('heading', { name: ROOM, exact: true, level: 1 }), region(page, 'Past parties')],
    },
    {
      title: 'Give the panel its width back',
      account: OTHER_FRIEND,
      run: ({ page }) => widenPanel(page, usualWidth[OTHER_FRIEND]),
    },
    {
      title: 'End the party and delete the room',
      run: ({ page }) => tidy(page),
    },
    readInvitations(HOST),
    readInvitations(FRIEND),
    readInvitations(OTHER_FRIEND),
  ],
};
