const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { performance } = require('node:perf_hooks');
const { chromium } = require('../../../../ui/web/node_modules/playwright');

async function waitForColor(page, x, y, color, timeout = 3000, height = 360) {
  await page.waitForFunction(({ x, y, color, height }) => {
    const frame = document.querySelector('#frame');
    if (!frame.complete || frame.naturalWidth !== 640 || frame.naturalHeight !== height) return false;
    const canvas = document.createElement('canvas');
    canvas.width = frame.naturalWidth;
    canvas.height = frame.naturalHeight;
    const context = canvas.getContext('2d');
    context.drawImage(frame, 0, 0);
    const [red, green, blue] = context.getImageData(x, y, 1, 1).data;
    if (color === 'yellow') return red > 170 && green > 170 && blue < 115;
    if (color === 'gold') return red > 215 && green > 165 && green < 234 && blue > 25 && blue < 115;
    if (color === 'red') return red > 200 && green < 70 && blue < 70;
    if (color === 'green') return green > 200 && red < 70 && blue < 70;
    if (color === 'blue') return blue > 200 && red < 70 && green < 70;
    const [greenRed, greenGreen, greenBlue] = context.getImageData(300, 100, 1, 1).data;
    const [redRed, redGreen, redBlue] = context.getImageData(500, 100, 1, 1).data;
    return red > 140 && green > 140 && blue > 140
      && greenGreen > 140 && greenRed < 50 && greenBlue < 50
      && redRed > 140 && redGreen < 50 && redBlue < 50;
  }, { x, y, color, height }, { timeout });
}

async function press(page, key) {
  const started = performance.now();
  const [response] = await Promise.all([
    page.waitForResponse(item => item.url().endsWith('/key')),
    page.keyboard.press(key),
  ]);
  assert.ok(response.ok(), `Bridge rejected ${key}: HTTP ${response.status()}`);
  return started;
}

async function readState(page) {
  return page.evaluate(async () => (await fetch('state')).json());
}

async function verifyHdmv(page, output) {
  await waitForColor(page, 310, 231, 'yellow', 8000);
  await page.screenshot({ path: path.join(output, 'root-verified.png') });
  const selection = await press(page, 'ArrowDown');
  await waitForColor(page, 310, 242, 'yellow', 8000);
  const selectionMs = Math.round(performance.now() - selection);
  await page.screenshot({ path: path.join(output, 'selected-verified.png') });

  const activation = await press(page, 'Enter');
  await waitForColor(page, 40, 100, 'color-bars', 8000);
  const activationMs = Math.round(performance.now() - activation);
  await page.screenshot({ path: path.join(output, 'content-verified.png') });
  assert.ok(activationMs < 3500, `Authored title activation took ${activationMs}ms`);
  const state = await readState(page);
  assert.match(state.title, /Currently playing title 2\/4/);
  console.log(JSON.stringify({ kind: 'hdmv', selectionMs, activationMs }));
}

async function verifyPopup(page, output) {
  await waitForColor(page, 64, 42, 'red', 6000);
  const reachedFirstScene = performance.now();
  await press(page, 'Enter');
  await waitForColor(page, 155, 316, 'gold');
  await press(page, 'ArrowRight');
  await waitForColor(page, 223, 316, 'gold');
  await press(page, 'Enter');
  await waitForColor(page, 277, 307, 'gold');
  await press(page, 'ArrowRight');
  await waitForColor(page, 325, 307, 'gold');
  await press(page, 'ArrowRight');
  await waitForColor(page, 367, 307, 'gold');
  await waitForColor(page, 64, 42, 'red', 1000);

  const activation = performance.now();
  await press(page, 'Enter');
  // Four seconds of green content separate this red frame from the blue scene.
  await waitForColor(page, 64, 42, 'blue');
  const activationMs = Math.round(performance.now() - activation);
  const state = await readState(page);
  const actualTime = Number(state.get_time.trim());
  assert.match(state.chapter, /Currently playing chapter 2\/3/);
  assert.ok(actualTime >= 7 && actualTime < 12, `Scene played at reported ${actualTime}`);
  await page.screenshot({ path: path.join(output, 'scene-verified.png') });
  console.log(JSON.stringify({
    kind: 'popup',
    activationMs,
    elapsedMs: Math.round(performance.now() - reachedFirstScene),
    actualTime,
  }));
}

async function verifyDvdChapter(page, output) {
  await waitForColor(page, 200, 222, 'yellow', 8000, 480);
  await page.screenshot({ path: path.join(output, 'root-verified.png') });
  await press(page, 'ArrowDown');
  await waitForColor(page, 200, 342, 'yellow', 3000, 480);
  await press(page, 'ArrowDown');
  await waitForColor(page, 200, 462, 'yellow', 3000, 480);
  await page.screenshot({ path: path.join(output, 'scene-selection-verified.png') });

  const activation = await press(page, 'Enter');
  await waitForColor(page, 100, 100, 'green', 3000, 480);
  const activationMs = Math.round(performance.now() - activation);
  const state = await readState(page);
  assert.match(state.title, /Currently playing title 2\/3/);
  assert.match(state.chapter, /Currently playing chapter 1\/2/);
  const actualTime = Number(state.get_time.trim());
  assert.ok(actualTime >= 3 && actualTime < 8, `DVD scene played at reported ${actualTime}`);
  await page.screenshot({ path: path.join(output, 'scene-verified.png') });
  console.log(JSON.stringify({ kind: 'dvd-chapter', activationMs, actualTime }));
}

async function main() {
  const format = process.env.DISC_PROBE_FORMAT || 'hdmv';
  const url = process.env.DISC_PROBE_URL;
  const output = process.env.DISC_PROBE_OUTPUT;
  assert.ok(['hdmv', 'popup', 'dvd-chapter'].includes(format), 'DISC_PROBE_FORMAT must be hdmv, popup or dvd-chapter');
  assert.ok(url, 'DISC_PROBE_URL must point to the private bridge');
  assert.ok(output, 'DISC_PROBE_OUTPUT must name a screenshot directory');
  fs.mkdirSync(output, { recursive: true });
  const browser = await chromium.launch({ executablePath: process.env.DISC_PROBE_CHROMIUM });
  let page;
  try {
    page = await browser.newPage({ viewport: { width: 720, height: 560 } });
    await page.goto(url);
    if (format === 'hdmv') await verifyHdmv(page, output);
    else if (format === 'popup') await verifyPopup(page, output);
    else await verifyDvdChapter(page, output);
  } catch (error) {
    if (page) await page.screenshot({ path: path.join(output, 'unexpected.png') });
    throw error;
  } finally {
    await browser.close();
  }
}

main().catch(error => {
  console.error(error);
  process.exitCode = 1;
});
