// The pictures of the equalizer page, taken as a listener. The steps follow the page's guide:
// play a song, open the equalizer, start from a preset and save a profile. Every setting the
// pictures show is set here to a stated value, and the two device profiles are found by name
// before they are created, so a later run photographs the same state.
import {
  answerTo, bringIntoView, card, clearQueue, closeSidePanel, isPlaying, pausePlayback, playSong, playerBar, requireStored, scrollToTop, setSlider,
  upperLeft, windowPart,
} from '../application.mjs';
import { PLAYER_LISTENER } from '../checks.mjs';

// The track of constant tones, one on each band of the equalizer, so the analyser stands still.
const SONG = { album: 'Midnight Transit', title: 'Standing Wave' };
const PROFILES = [{ name: 'Headphones', icon: 'headphones' }, { name: 'Living room speakers', icon: 'speakers' }];
// An output the listener names, and gets the first profile for.
const OUTPUT = 'Desk headphones';
const PRESET = 'ROCK';
// The band changed between the two compared versions, and the gain it is given.
const CHANGED_BAND = { label: '1K', gain: 3 };
// The filters of the parametric view, and the one whose values it shows.
const FILTERS = [{ frequency: 55, gain: 9 }, { frequency: 240, gain: -5 }, { frequency: 800, gain: -9 }, { frequency: 2600, gain: 6 }, { frequency: 9000, gain: 12 }];
const SELECTED_FILTER = 2;

const analyser = page => page.getByRole('region', { name: 'Input analyzer', exact: true });
const profile = (page, name) => card(page, 'EQ Profiles').getByRole('group', { name, exact: true });
const pressed = async button => await button.getAttribute('aria-pressed') === 'true';

// The cards of each view.
const outputProfile = page => [
  card(page, 'EQ Profiles').getByText('Output name', { exact: true }),
  card(page, 'EQ Profiles').getByRole('button', { name: 'Assign profile', exact: true }),
];
// Where the page's heading ends, with a crop's margin added: it stays in place while the cards scroll under it.
const HEADING_ENDS = 120;

/** Centres the elements in the window, or sets them right below the heading when it would cover them. */
async function bringBelowHeading(page, ...locators) {
  await bringIntoView(page, ...locators);
  const top = Math.min(...(await Promise.all(locators.map(locator => locator.boundingBox()))).map(({ y }) => y));
  if (top < HEADING_ENDS) await page.mouse.wheel(0, Math.floor(top - HEADING_ENDS));
  await page.waitForTimeout(150);
}

const compareCards = page => [card(page, 'Equalizer'), card(page, 'A/B Compare')];
// The graph with the card's heading above it and the line that says how to change it below.
const curveCards = page => [
  card(page, 'Equalizer').locator('[data-slot="card-title"]').locator('xpath=..'),
  card(page, 'Equalizer').getByText(/^Drag points or use arrow keys/),
];
// The card from its heading to the loudness target; the whole card is taller than the window has room for.
const dynamicsCards = page => [
  card(page, 'Processing').locator('[data-slot="card-title"]').locator('xpath=..'),
  card(page, 'Processing').getByRole('combobox'),
];

// One module of the Processing card: the button with its name, which opens its controls, and the
// button beside it that bypasses or enables it.
function processingModule(page, name) {
  const open = card(page, 'Processing').getByRole('button', { name, exact: true });
  return { open, bypass: open.locator('xpath=..').getByTitle(/^(Bypass|Enable)$/) };
}

async function setModuleEnabled(page, name, enabled) {
  const { bypass } = processingModule(page, name);
  if (await bypass.getAttribute('title') !== (enabled ? 'Bypass' : 'Enable')) await bypass.click();
}

export default {
  name: 'equalizer',
  account: PLAYER_LISTENER,
  steps: [
    {
      title: 'Play a song',
      run: ({ page }) => playSong(page, SONG),
    },
    {
      title: 'Open the equalizer',
      run: async ({ page }) => {
        await playerBar(page).getByRole('button', { name: 'Playback destination', exact: true }).click();
        await page.getByRole('menuitem', { name: 'Equalizer', exact: true }).click();
        await page.waitForURL(url => url.pathname === '/equalizer');
        // The window has read the account's profiles before; the card says so when there are none.
        const profiles = card(page, 'EQ Profiles');
        await profiles.getByText(/^No profiles yet/).or(profiles.getByRole('button', { name: 'Save', exact: true })).first().waitFor();
        // The equalizer's cards stand side by side only when the panel beside the page is closed.
        await closeSidePanel(page);
        const spectrum = analyser(page).getByRole('button', { name: 'Spectrum', exact: true });
        if (!await pressed(spectrum)) await spectrum.click();
      },
    },
    {
      title: 'Name a profile for each device',
      run: async ({ page }) => {
        const profiles = card(page, 'EQ Profiles');
        for (const { name, icon } of PROFILES) {
          if (await profile(page, name).count() > 0) continue;
          await profiles.getByRole('button', { name: '+ New', exact: true }).click();
          await profiles.getByPlaceholder('Profile name').fill(name);
          await profiles.getByTitle(icon, { exact: true }).click();
          // When the server refuses a profile, the application keeps it in this window only, where no later run would find it.
          const created = answerTo(page, 'POST', /^\/api\/user\/eq-profiles\/$/);
          await profiles.getByRole('button', { name: 'Create', exact: true }).click();
          await requireStored(created, `the profile ${name}`);
          await profile(page, name).waitFor();
        }
      },
    },
    {
      title: 'Set the processing',
      run: async ({ page }) => {
        const processing = card(page, 'Processing');
        // The compressor and the master gain show their controls; the card with every module open is taller than the window.
        if (await processing.getByRole('slider', { name: 'Thresh', exact: true }).count() === 0) {
          await processingModule(page, 'Compressor').open.click();
        }
        const normalize = processing.getByRole('button', { name: 'Normalize', exact: true });
        if (await normalize.count() === 0) await processingModule(page, 'Master Gain').open.click();
        await setModuleEnabled(page, 'Compressor', true);
        for (const name of ['Stereo Width', 'Crossfeed', 'Loudness']) {
          await setModuleEnabled(page, name, false);
        }
        // The loudness target can be chosen only while normalization is on.
        if (await processing.getByRole('combobox').isDisabled()) await normalize.click();
        await setSlider(processing.getByRole('slider', { name: 'Gain', exact: true }), 0, processing.getByText('Processing', { exact: true }));
      },
    },
    {
      title: 'Start from a preset',
      run: ({ page }) => card(page, 'Presets').getByRole('button', { name: PRESET, exact: true }).click(),
    },
    {
      // The top of the page: the analyser, the presets and the device profiles. The ten bands lie
      // below what a window of this size shows; equalizer-compare has them.
      picture: 'equalizer-window',
      kind: 'window',
      phone: windowPart(240, 100, 416, 500),
      tablet: windowPart(224, 0, 768, 710),
      before: async ({ page }) => {
        await scrollToTop(page);
        // The analyser draws only while a track plays.
        if (!await isPlaying(page, SONG.title)) throw new Error(`${SONG.title} is not playing.`);
        const spectrum = analyser(page).getByRole('img', { name: 'Input spectrum with configured EQ response', exact: true });
        // The track has ten tones, so a drawn spectrum has at least ten bars.
        await page.waitForFunction(drawn => [...drawn.children].filter(bar => parseFloat(bar.style.height) > 0).length >= 10, await spectrum.elementHandle());
      },
    },
    {
      title: 'Compare two versions',
      run: async ({ page }) => {
        // Without the player bar the window has room for both cards.
        await pausePlayback(page);
        await clearQueue(page);
        // An earlier run left the account in the parametric view.
        await card(page, 'Equalizer').getByRole('button', { name: 'Simple', exact: true }).click();
        const compare = card(page, 'A/B Compare');
        await compare.getByRole('button', { name: 'Slot A', exact: true }).click();
        const band = page.getByRole('slider', { name: `${CHANGED_BAND.label}Hz equalizer band`, exact: true });
        await setSlider(band, CHANGED_BAND.gain, card(page, 'Equalizer').getByText('Equalizer', { exact: true }));
        await compare.getByRole('button', { name: 'Slot B', exact: true }).click();
      },
    },
    {
      title: 'Save a profile',
      run: async ({ page }) => {
        for (const { name } of PROFILES) {
          const saved = answerTo(page, 'PUT', /^\/api\/user\/eq-profiles\/[^/]+$/);
          await profile(page, name).getByRole('button', { name: 'Save', exact: true }).click();
          await requireStored(saved, `the settings of the profile ${name}`);
        }
      },
    },
    {
      picture: 'equalizer-compare',
      kind: 'crop',
      region: ({ page }) => compareCards(page),
      phone: ({ page }) => upperLeft(card(page, 'Equalizer'), 416, 330),
      before: ({ page }) => bringBelowHeading(page, ...compareCards(page)),
    },
    {
      title: 'Choose the profile for an output',
      run: async ({ page }) => {
        const profiles = card(page, 'EQ Profiles');
        await profiles.getByLabel('Output name', { exact: true }).fill(OUTPUT);
        await profiles.getByRole('button', { name: 'Use named output', exact: true }).click();
        await profiles.getByText(`Current output: ${OUTPUT}`, { exact: true }).waitFor();
        await profiles.getByLabel('Output profile', { exact: true }).selectOption({ label: PROFILES[0].name });
      },
    },
    {
      // From the name of the output to the button that gives it the profile, which is not pressed.
      picture: 'equalizer-device-profiles',
      kind: 'crop',
      margin: 12,
      region: ({ page }) => outputProfile(page),
      before: ({ page }) => bringBelowHeading(page, ...outputProfile(page)),
    },
    {
      title: 'Open the parametric view',
      run: async ({ page }) => {
        const equalizer = card(page, 'Equalizer');
        await equalizer.getByRole('button', { name: 'Parametric', exact: true }).click();
        for (const [index, { frequency, gain }] of FILTERS.entries()) {
          const filter = equalizer.getByRole('group', { name: `Filter ${index + 1}`, exact: true });
          if (await filter.count() === 0) await equalizer.getByRole('button', { name: 'Add filter', exact: true }).click();
          for (const [label, value] of [['Frequency (Hz)', frequency], ['Gain (dB)', gain]]) {
            await filter.getByLabel(label, { exact: true }).fill(String(value));
            await filter.getByLabel(label, { exact: true }).press('Enter');
          }
        }
        // Pressing a point selects its filter, which shows the filter's frequency, gain and Q.
        await equalizer.getByRole('slider', { name: new RegExp(`^Band ${SELECTED_FILTER}:`) }).click();
      },
    },
    {
      picture: 'equalizer-curve',
      kind: 'crop',
      margin: 12,
      region: ({ page }) => curveCards(page),
      phone: ({ page }) => upperLeft(card(page, 'Equalizer'), 416, 336),
      before: ({ page }) => bringBelowHeading(page, ...curveCards(page)),
    },
    {
      picture: 'equalizer-dynamics',
      kind: 'crop',
      margin: 8,
      region: ({ page }) => dynamicsCards(page),
      before: ({ page }) => bringBelowHeading(page, ...dynamicsCards(page)),
    },
  ],
};
