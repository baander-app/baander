import assert from 'node:assert/strict';
import { execFile, spawn } from 'node:child_process';
import { createServer } from 'node:http';
import { createRequire } from 'node:module';
import { mkdir, mkdtemp, readdir, readFile, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, resolve, extname, sep } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { promisify } from 'node:util';

const desktop = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const webRequire = createRequire(resolve(desktop, '../web/package.json'));
const { _electron: electron, expect } = webRequire('@playwright/test');
const scratch = await mkdtemp(resolve(tmpdir(), 'baander-desktop-smoke-'));
const screenSize = { width: 1280, height: 800 };
let display, application, api, ui;
try {
  display = spawn('Xvfb', ['-displayfd', '1', '-screen', '0', `${screenSize.width}x${screenSize.height}x24`, '-nolisten', 'tcp'], {
    stdio: ['ignore', 'pipe', 'pipe'],
  });
  const displayNumber = await new Promise((resolveDisplay, reject) => {
    display.stdout.once('data', data => resolveDisplay(data.toString().trim()));
    display.once('error', reject);
    display.once('exit', code => reject(new Error(`Xvfb exited: ${code}`)));
  });
  const rendererRoot = resolve(desktop, 'dist/renderer');
  const assets = await readdir(resolve(rendererRoot, 'assets'));
  assert.ok(assets.some(name => /^geist-latin-wght-normal-.+\.woff2$/.test(name)), 'the renderer bundles Geist');
  assert.ok(assets.some(name => /^geist-mono-latin-wght-normal-.+\.woff2$/.test(name)), 'the renderer bundles Geist Mono');
  assert.deepEqual(assets.filter(name => /^(inter|jetbrains-mono|kanit|pretendard)-/i.test(name)), [], 'the renderer bundles no replaced font');
  // A downloaded file with two audio tracks: a 440 Hz tone in English and a 2 kHz tone in Danish.
  const downloads = resolve(scratch, 'downloads');
  const twoTracks = resolve(downloads, 'two-tracks.mp4');
  await mkdir(downloads);
  await promisify(execFile)('ffmpeg', [
    '-v', 'error',
    '-f', 'lavfi', '-i', 'testsrc2=size=160x90:rate=24:duration=6',
    '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000:duration=6',
    '-f', 'lavfi', '-i', 'sine=frequency=2000:sample_rate=48000:duration=6',
    '-map', '0:v', '-map', '1:a', '-map', '2:a',
    '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '64k',
    '-metadata:s:a:0', 'language=eng', '-metadata:s:a:1', 'language=dan',
    '-disposition:a:0', 'default', '-disposition:a:1', '0',
    '-movflags', '+faststart', twoTracks,
  ]);
  const twoTracksBytes = await readFile(twoTracks);
  let apiCalls = 0;
  api = createServer((request, response) => {
    apiCalls++;
    if (request.url === '/two-tracks.mp4') {
      response.setHeader('Content-Type', 'video/mp4');
      response.end(twoTracksBytes);
      return;
    }
    response.setHeader('Content-Type', 'application/json');
    response.end(JSON.stringify({ smoke: true }));
  });
  ui = createServer(async (request, response) => {
    const url = new URL(request.url, 'http://desktop.baander.app');
    const target = resolve(rendererRoot, `.${!extname(url.pathname) ? '/index.html' : url.pathname}`);
    if (!target.startsWith(rendererRoot + sep)) { response.writeHead(403).end(); return; }
    try {
      const types = { '.html': 'text/html', '.js': 'text/javascript', '.css': 'text/css', '.wasm': 'application/wasm' };
      response.setHeader('Content-Type', types[extname(target)] ?? 'application/octet-stream');
      response.end(await readFile(target));
    } catch { response.writeHead(404).end(); }
  });
  await Promise.all([new Promise(r => api.listen(0, '127.0.0.1', r)), new Promise(r => ui.listen(0, '127.0.0.1', r))]);
  const apiUrl = `http://127.0.0.1:${api.address().port}`;
  // Bundle the web client's DSP loader with the base the renderer was built with, as Vite does.
  const builtBase = (await readFile(resolve(rendererRoot, 'index.html'), 'utf8'))
    .match(/<script type="module"[^>]* src="([^"]*)assets\//)?.[1];
  assert.equal(builtBase, './', 'the desktop renderer is built with a relative base');
  const dspLoaderSource = (await webRequire('esbuild').build({
    bundle: true,
    write: false,
    platform: 'browser',
    format: 'esm',
    entryPoints: [resolve(desktop, '../web/src/features/player/services/wasm-loader.ts')],
    define: { 'import.meta.env': JSON.stringify({ BASE_URL: builtBase }) },
  })).outputFiles[0].text;
  const uiUrl = `http://127.0.0.1:${ui.address().port}`;
  // The shipped main process serves no download yet, so the harness serves the fixture through the same handler.
  const mediaProtocol = resolve(scratch, 'media-protocol.mjs');
  await webRequire('esbuild').build({
    bundle: true,
    platform: 'node',
    format: 'esm',
    external: ['electron'],
    entryPoints: [resolve(desktop, 'src/main/protocols/baander-media.ts')],
    outfile: mediaProtocol,
  });
  const entry = resolve(scratch, 'main.mjs');
  await writeFile(entry, `
import { app, dialog, protocol, session } from 'electron';
import { createMediaHandler } from ${JSON.stringify(pathToFileURL(mediaProtocol).href)};
const fail = error => { console.error(error); app.exit(1); };
process.on('unhandledRejection', fail);
process.on('uncaughtException', fail);
dialog.showErrorBox = (title, content) => fail(new Error(title + ': ' + content));
dialog.showMessageBoxSync = (_window, options) => { console.error(options); return 0; };
app.setPath('userData', process.env.BAANDER_SMOKE_DATA);
app.setAsDefaultProtocolClient = () => false;
app.whenReady().then(() => session.defaultSession.webRequest.onBeforeRequest((details, callback) => {
  const url = new URL(details.url);
  const network = url.protocol === 'http:' || url.protocol === 'https:';
  callback({ cancel: network && !${JSON.stringify([apiUrl, uiUrl])}.includes(url.origin) });
}));
globalThis.serveSmokeDownload = (downloadId, file) => {
  const handler = createMediaHandler({ fileFor: async id => (id === downloadId ? file : undefined) });
  globalThis.smokeMediaStatuses = [];
  protocol.unhandle('baander-media');
  protocol.handle('baander-media', async request => {
    const response = await handler(request);
    globalThis.smokeMediaStatuses.push(response.status);
    return response;
  });
};
await import(${JSON.stringify(pathToFileURL(resolve(desktop, 'dist/main/index.js')).href)});
`);

  async function appPage(main) {
    let result;
    await expect.poll(() => {
      result = application.windows().find(page => {
        const url = page.url();
        return (url.startsWith(pathToFileURL(rendererRoot).href) || url.startsWith(uiUrl))
          && url.includes('/config/index.html') !== main;
      });
      return Boolean(result);
    }, { timeout: 15000 }).toBe(true).catch(error => { console.error('windows:', application.windows().map(page => page.url())); throw error; });
    return result;
  }

  async function expectLoadedFonts(page, families) {
    await expect.poll(() => page.evaluate(async () => {
      await document.fonts.ready;
      return [...document.fonts].filter(face => face.status === 'loaded').map(face => face.family.replace(/^["']|["']$/g, ''));
    }), { timeout: 10000 }).toEqual(expect.arrayContaining(families));
  }

  async function exerciseDiscovery(page) {
    const advertisedUrl = `${apiUrl}/music/" data-injected="yes`;
    const announcement = {
      name: '<img src="x" onerror="window.discoveryInjected = true">',
      url: advertisedUrl,
      encrypted: false,
      address: '<img src="x" onerror="window.discoveryInjected = true">',
      version: '<img src="x" onerror="window.discoveryInjected = true">',
      apiVersion: '1',
      timestamp: '2026-10-19T00:00:00Z',
      lastSeen: 1,
    };
    const send = server => application.evaluate(({ BrowserWindow }, value) => {
      const config = BrowserWindow.getAllWindows().find(window => window.webContents.getURL().includes('/config/index.html'));
      config.webContents.send('baander:discovery:server-found', value);
    }, server);
    await send(announcement);
    const row = page.locator('.server-item').first();
    await row.waitFor();
    assert.equal(await page.locator('#serversList img').count(), 0, 'discovery metadata must not create HTML elements');
    assert.equal(await page.locator('[data-injected]').count(), 0, 'advertised URL must not create attributes');
    assert.equal(await page.evaluate(() => window.discoveryInjected), undefined);
    assert.equal(await row.locator('.server-name').textContent(), announcement.name);
    assert.equal(await row.locator('.server-url').textContent(), advertisedUrl);
    assert.equal(await row.locator('.server-address').textContent(), `Announced by ${announcement.address}`);
    assert.equal(await row.locator('.server-meta').textContent(), `v${announcement.version}`);
    assert.equal(await row.locator('.server-unencrypted').count(), 1, 'a plain HTTP server is marked unencrypted');
    await row.click();
    assert.equal(await page.locator('#serverUrl').inputValue(), advertisedUrl);
    assert.equal(await page.evaluate(() => window.BaanderElectron.config.getServerUrl()), '', 'selecting a row must not save configuration');

    await send({ ...announcement, name: 'Local Baander', url: `${apiUrl}/music`, address: '127.0.0.1', version: '1.0' });
    await expect(page.locator('.server-item')).toHaveCount(2);
    await page.locator('.server-item').last().click();
    assert.equal(await page.locator('#serverUrl').inputValue(), `${apiUrl}/music`);
    await send(announcement);
    await expect(page.locator('.server-item')).toHaveCount(2);

    // Clear the list through its scan button without sending UDP broadcasts.
    await application.evaluate(({ ipcMain }) => {
      ipcMain.removeHandler('baander:discovery:start-scan');
      ipcMain.handle('baander:discovery:start-scan', () => ({ success: true }));
    });
    await page.locator('#discoverBtn').click();
    await expect(page.locator('.server-item')).toHaveCount(0);
    assert.equal(await page.locator('.no-servers').textContent(), 'No servers found on your network');
    await send({ ...announcement, name: 'Local Baander', url: apiUrl, address: '127.0.0.1', version: '1.0' });
    await page.locator('.server-item').click();
    assert.equal(await page.locator('#serverUrl').inputValue(), apiUrl);
    assert.equal(await page.locator('.server-item .server-address').textContent(), 'Announced by 127.0.0.1');
  }

  // The web client's own DSP loader runs in the renderer exactly as the application calls it. Without the
  // file-access switch it must load every WebAssembly module and worklet from the renderer's directory.
  async function expectDspAssetsLoad(page) {
    const loaded = await page.evaluate(async (source) => {
      const moduleUrl = URL.createObjectURL(new Blob([source], { type: 'text/javascript' }));
      const loader = await import(moduleUrl);
      URL.revokeObjectURL(moduleUrl);
      const modules = await Promise.all([loader.getLoudness(), loader.getDynamics(), loader.getSpectralFeatures()]);
      const fft = await fetch(loader.getWasmUrl('fft2048.wasm'));
      if (!fft.ok) throw new Error(`fft2048.wasm answered ${fft.status}`);
      await WebAssembly.compile(await fft.arrayBuffer());
      const worklets = ['wasm-spectrum.js', 'magic-soup-processor.js'];
      const context = new AudioContext();
      try {
        for (const worklet of worklets) await context.audioWorklet.addModule(loader.getAudioWorkletUrl(worklet));
      } finally {
        await context.close();
      }
      return {
        initializers: modules.map(api => typeof api.init),
        urls: [loader.getWasmUrl('fft2048.wasm'), ...worklets.map(loader.getAudioWorkletUrl)]
          .map(url => new URL(url, document.baseURI).href),
      };
    }, dspLoaderSource);
    assert.deepEqual(loaded.initializers, ['function', 'function', 'function']);
    const rendererUrl = page.url().startsWith('file:') ? pathToFileURL(rendererRoot).href : uiUrl;
    assert.deepEqual(loaded.urls, [
      `${rendererUrl}/dsp/fft2048.wasm`,
      `${rendererUrl}/audio-worklets/wasm-spectrum.js`,
      `${rendererUrl}/audio-worklets/magic-soup-processor.js`,
    ]);
  }

  // Xvfb offers Chromium no GPU, so it runs unaccelerated either way. app.disableHardwareAcceleration()
  // adds the disable-gpu switch, which tells the two starts apart.
  async function expectHardwareAcceleration(enabled) {
    const runtime = await application.evaluate(({ app, screen }) => ({
      disableGpu: app.commandLine.hasSwitch('disable-gpu'),
      accelerated: app.isHardwareAccelerationEnabled(),
      screen: screen.getPrimaryDisplay().size,
    }));
    assert.deepEqual(runtime.screen, screenSize, 'the app runs on the Xvfb screen');
    assert.equal(runtime.disableGpu, !enabled, enabled ? 'no start flag turns the GPU off' : 'the setting turns the GPU off');
    if (!enabled) assert.equal(runtime.accelerated, false);
  }

  async function exerciseOfflineMedia(page) {
    const downloadId = 'SmokeTwoAudioTracks01';
    await application.evaluate((_electron, file) => globalThis.serveSmokeDownload(...file), [downloadId, { folder: downloads, path: twoTracks }]);
    // A loaded page keeps the scheme handlers it started with; the reload picks up the fixture's.
    await page.reload();
    await page.locator('input[type=email]').waitFor();
    const scheme = await page.evaluate(async url => {
      const video = document.createElement('video');
      video.muted = true;
      video.src = url;
      await new Promise((resolveLoad, reject) => {
        video.onloadedmetadata = resolveLoad;
        video.onerror = () => reject(new Error(`media error ${video.error?.code}: ${video.error?.message}`));
      });
      await video.play();
      await new Promise(resolvePlay => setTimeout(resolvePlay, 300));
      video.pause();
      return {
        languages: [...video.audioTracks].map(track => track.language),
        played: video.currentTime > 0,
      };
    }, `baander-media://download/${downloadId}`);
    assert.deepEqual(scheme, { languages: ['eng', 'dan'], played: true });
    assert.ok((await application.evaluate(() => globalThis.smokeMediaStatuses)).includes(206), 'the media element reads the file in ranges');

    // Media from another origin reaches Web Audio as silence, so the audible check plays the same bytes from a blob.
    const switched = await page.evaluate(async url => {
      const video = document.createElement('video');
      video.src = URL.createObjectURL(await (await fetch(url)).blob());
      await new Promise((resolveLoad, reject) => {
        video.onloadedmetadata = resolveLoad;
        video.onerror = () => reject(new Error(`media error ${video.error?.code}`));
      });
      const context = new AudioContext();
      const analyser = context.createAnalyser();
      analyser.fftSize = 4096;
      analyser.smoothingTimeConstant = 0;
      context.createMediaElementSource(video).connect(analyser);
      const bins = new Float32Array(analyser.frequencyBinCount);
      const loudest = async () => {
        await new Promise(resolveWait => setTimeout(resolveWait, 700));
        analyser.getFloatFrequencyData(bins);
        const level = hertz => bins[Math.round(hertz / (context.sampleRate / analyser.fftSize))];
        return level(440) > level(2000) ? 440 : 2000;
      };
      let changes = 0;
      video.audioTracks.onchange = () => changes++;
      try {
        await video.play();
        const before = await loudest();
        video.audioTracks[1].enabled = true;
        video.audioTracks[0].enabled = false;
        const after = await loudest();
        return { before, after, changes, enabled: [...video.audioTracks].map(track => track.enabled) };
      } finally {
        video.pause();
        await context.close();
      }
    }, `${apiUrl}/two-tracks.mp4`);
    assert.deepEqual(switched, { before: 440, after: 2000, changes: 1, enabled: [false, true] });
  }

  async function expectSandboxedWindows() {
    const sandboxed = await application.evaluate(({ BrowserWindow }) => BrowserWindow.getAllWindows()
      .map(window => window.webContents.getLastWebPreferences()?.sandbox));
    assert.ok(sandboxed.length > 0);
    assert.deepEqual(sandboxed.filter(value => value !== true), [], 'every application window runs sandboxed');
  }

  // Chromium prefers Wayland to DISPLAY when the session advertises it, which would open the windows on the
  // developer's desktop, so the session variables stay out.
  async function launchApp(userData, mode) {
    const env = { ...process.env, DISPLAY: `:${displayNumber}`, BAANDER_SMOKE_DATA: userData };
    for (const name of ['ELECTRON_RUN_AS_NODE', 'VITE_DEV_SERVER_URL', 'WAYLAND_DISPLAY', 'XDG_SESSION_TYPE']) delete env[name];
    if (mode === 'development') env.VITE_DEV_SERVER_URL = uiUrl;
    application = await electron.launch({ executablePath: resolve(desktop, 'node_modules/electron/dist/electron'), args: ['--no-sandbox', entry], env, timeout: 30000 });
  }

  async function exerciseStartupFailure(mode) {
    const userData = resolve(scratch, `${mode}-broken`);
    await mkdir(userData, { recursive: true });
    await writeFile(resolve(userData, 'config.json'), JSON.stringify({ serverUrl: 'not a server url' }));
    await launchApp(userData, mode);
    const page = await appPage(true);
    const alert = page.getByRole('alert');
    await expect(alert.getByRole('heading', { name: 'Bånder could not start' })).toBeVisible();
    assert.equal(await page.locator('input[type=email]').count(), 0, 'the web client must not load');
    assert.equal(await page.locator('meta[http-equiv="Content-Security-Policy"]').count(), 0);
    await alert.getByRole('button', { name: 'Configure server' }).click();
    const config = await appPage(false);
    await config.waitForFunction(() => Boolean(window.BaanderElectron?.config));
    await expect.poll(() => page.isClosed()).toBe(true);
    await application.close();
    application = undefined;
  }

  async function launch(mode, configured) {
    await launchApp(resolve(scratch, mode), mode);
    const page = await appPage(configured);
    await page.waitForFunction(() => Boolean(window.BaanderElectron?.config), null, { timeout: 10000 });
    if (!configured) {
      assert.match(page.url(), /config\/index.html$/);
      await exerciseDiscovery(page);
      assert.match(await page.evaluate(() => getComputedStyle(document.body).fontFamily), /^"Geist Variable",/);
      assert.equal(await page.evaluate(() => getComputedStyle(document.documentElement).colorScheme), 'light');
      assert.match(await page.locator('.server-url').evaluate(element => getComputedStyle(element).fontFamily), /^"Geist Mono Variable",/);
      await expectLoadedFonts(page, ['Geist Variable', 'Geist Mono Variable']);
      await page.evaluate(async server => {
        if (!await window.BaanderElectron.config.setServerUrl(server)) throw new Error('Save failed');
      }, apiUrl);
      await page.evaluate(() => window.BaanderElectron.config.finishSetup());
      const main = await appPage(true);
      await main.waitForFunction(() => Boolean(window.BaanderWindow));
      await expect.poll(() => page.isClosed()).toBe(true);
      return main;
    }
    assert.doesNotMatch(page.url(), /config\/index.html$/);
    return page;
  }

  async function exercise(page, accelerated = true) {
    await page.locator('input[type=email]').waitFor();
    await expectLoadedFonts(page, ['Geist Variable']);
    await expectSandboxedWindows();
    await expectHardwareAcceleration(accelerated);
    assert.equal(await page.evaluate(() => window.BaanderElectron.config.getHardwareAcceleration()), accelerated);
    assert.match(
      await page.locator('meta[http-equiv="Content-Security-Policy"]').getAttribute('content'),
      new RegExp(`connect-src [^;]* ${apiUrl.replaceAll('.', '\\.')} `),
    );
    await expectDspAssetsLoad(page);
    await exerciseOfflineMedia(page);
    if (page.url().startsWith('file:')) assert.match(page.url(), /index\.html#\/login/);
    assert.equal(await page.evaluate(() => window.BaanderElectron.config.getServerUrl()), apiUrl);
    assert.equal(await page.evaluate(server => fetch(`${server}/smoke`).then(r => r.json()).then(r => r.smoke), apiUrl), true);
    const before = page.url();
    await page.evaluate(target => { window.location.href = target; }, `${apiUrl}/untrusted`);
    await page.waitForTimeout(100);
    assert.equal(page.url(), before, 'untrusted navigation must stay on app UI');
    const count = application.windows().length;
    await page.evaluate(target => { window.open(target); }, `${apiUrl}/popup`);
    await page.waitForTimeout(100);
    assert.equal(application.windows().length, count, 'renderer popup must be denied');
    await page.evaluate(() => window.BaanderWindow.maximize());
    assert.equal(typeof await page.evaluate(() => window.BaanderWindow.isMaximized()), 'boolean');
    await page.evaluate(() => window.BaanderWindow.maximize());
    assert.equal(typeof await page.evaluate(() => window.BaanderWindow.isMaximized()), 'boolean');
    await page.reload();
    await page.locator('input[type=email]').waitFor();
    assert.equal(await page.evaluate(() => window.BaanderElectron.config.getServerUrl()), apiUrl);
  }

  for (const mode of ['built', 'development']) {
    let page = await launch(mode, false);
    await exercise(page);
    await application.close();
    application = undefined;
    page = await launch(mode, true);
    await exercise(page);
    assert.equal(await page.evaluate(() => window.BaanderElectron.config.setHardwareAcceleration(false)), true);
    await expectHardwareAcceleration(true);
    await application.close();
    application = undefined;
    page = await launch(mode, true);
    await exercise(page, false);
    await application.close();
    application = undefined;
    await exerciseStartupFailure(mode);
    console.log(`${mode}: literal discovery metadata/selection, Geist in both windows, setup handoff, configured startup on the Xvfb screen, sandboxed windows, no disable-gpu switch, hardware acceleration off at the start after the setting turns it off, content policy, the web client's DSP loader, two-track playback from baander-media: in ranges with an audible track switch, API access, reload, blocked navigation/popup, titlebar controls and the startup error view passed`);
  }
  assert.ok(apiCalls >= 4);
} finally {
  await Promise.allSettled([
    application?.close(),
    api && new Promise(resolveClose => api.close(resolveClose)),
    ui && new Promise(resolveClose => ui.close(resolveClose)),
  ]);
  display?.kill();
  await rm(scratch, { recursive: true, force: true });
}
