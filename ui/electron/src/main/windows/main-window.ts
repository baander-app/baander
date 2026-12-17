import { BrowserWindow, app, dialog } from 'electron';
import { isShown } from './window-visibility';
import { join } from 'node:path';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import { mainLog } from '../log';
import { secureAppWindow } from '../security/harden';
import { createRendererTrust } from '../security/renderer-trust';
import { getThemeMoodSync } from '../../shared/config-store';

let mainWindow: BrowserWindow | null = null;

// __dirname for ESM bundles
const __dirname = dirname(fileURLToPath(import.meta.url));

function attachLoadGuards(win: BrowserWindow, label: string) {
  // Crash the app if the page fails to load, but first show an alert
  win.webContents.on('did-fail-load', (_e, errorCode, errorDescription, validatedURL) => {
    mainLog.error(`[fatal] ${label} failed to load`, { errorCode, errorDescription, validatedURL });
    try {
      dialog.showMessageBoxSync(win, {
        type: 'error',
        title: `${label} failed to load`,
        message: `${label} failed to load`,
        detail: `Error ${errorCode}: ${errorDescription}\nURL: ${validatedURL || 'n/a'}`,
      });
    } catch {}
    app.exit(1);
  });

  // Also surface preload script errors
  win.webContents.on('preload-error', (_e, preloadPath, error) => {
    mainLog.error(`[fatal] ${label} preload error`, { preloadPath, error });
    try {
      dialog.showMessageBoxSync(win, {
        type: 'error',
        title: `${label} preload failed`,
        message: `${label} preload script error`,
        detail: `Preload: ${preloadPath}\n${(error && (error.stack || error.message)) || String(error)}`,
      });
    } catch {}
    app.exit(1);
  });

  // Surface renderer crashes and OOMs
  win.webContents.on('render-process-gone', (_e, details) => {
    mainLog.error(`[fatal] ${label} renderer gone`, details);
    try {
      dialog.showMessageBoxSync(win, {
        type: 'error',
        title: `${label} crashed`,
        message: `${label} renderer process terminated`,
        detail: `Reason: ${details.reason}\nExit code: ${details.exitCode}\n${details.reason === 'oom' ? 'Out of memory.' : ''}`,
      });
    } catch {}
    app.exit(1);
  });

  // Warn when the page becomes unresponsive
  win.on('unresponsive', () => {
    mainLog.error(`[fatal] ${label} became unresponsive`);
    try {
      dialog.showMessageBoxSync(win, {
        type: 'error',
        title: `${label} unresponsive`,
        message: `${label} is not responding`,
        detail: 'Please wait or restart the application.',
      });
    } catch {}
  });

  // Crash the app if it doesn't finish loading in time, but first show an alert
  const watchdog = setTimeout(() => {
    mainLog.error(`[fatal] ${label} did not finish loading in time`);
    try {
      dialog.showMessageBoxSync(win, {
        type: 'error',
        title: `${label} timeout`,
        message: `${label} did not finish loading in time`,
        detail: 'Please reinstall or contact support if this persists.',
      });
    } catch {}
    app.exit(1);
  }, 20000);

  win.webContents.once('did-finish-load', () => clearTimeout(watchdog));
}

export function createMainWindow(onLoaded?: (window: BrowserWindow) => void) {
  if (mainWindow && !mainWindow.isDestroyed()) {
    const window = mainWindow;
    if (onLoaded) {
      if (window.webContents.isLoadingMainFrame()) window.webContents.once('did-finish-load', () => onLoaded(window));
      else onLoaded(window);
    }
    return window;
  }

  mainWindow = new BrowserWindow({
    // do not remove fixes blurry text for some users
    // see: https://github.com/electron/electron/blob/main/docs/faq.md#the-font-looks-blurry-what-is-this-and-what-can-i-do
    backgroundColor: { dark: '#000000', warm: '#faf5ee', cool: '#f0f4f8', balanced: '#f5f5f5' }[getThemeMoodSync()] || '#000000',
    width: 1200,
    height: 800,
    show: false,
    // Custom titlebar: macOS preserves native traffic lights, Windows/Linux uses frameless
    titleBarStyle: process.platform === 'darwin' ? 'hidden' : undefined,
    ...(process.platform !== 'darwin' ? { frame: false } : {}),
    webPreferences: {
      preload: app.isPackaged
        ? join(__dirname, 'preload.cjs')  // Production: same directory (flattened)
        : join(__dirname, '../preload/preload.cjs'),  // go up from dist/main to dist, then preload/
      contextIsolation: true,
      nodeIntegration: false,
      sandbox: true,
      backgroundThrottling: false,
      // Exposes HTMLMediaElement.audioTracks, so the offline player can switch between a file's audio tracks.
      enableBlinkFeatures: 'AudioVideoTracks',
    },
  });

  const rendererDirectory = app.isPackaged ? app.getAppPath() : join(__dirname, '../renderer');
  const trust = createRendererTrust({
    devServerUrl: process.env.VITE_DEV_SERVER_URL,
    mainFilePath: join(rendererDirectory, 'index.html'),
    configFilePath: join(rendererDirectory, 'config/index.html'),
  });
  secureAppWindow(mainWindow, trust);

  attachLoadGuards(mainWindow, 'Main window');
  const window = mainWindow;
  window.on('maximize', () => window.webContents.send('baander:window:maximized-change', true));
  window.on('unmaximize', () => window.webContents.send('baander:window:maximized-change', false));
  // Background throttling is off for playback, so the page cannot tell a hidden or minimised window apart.
  const sendVisibility = () => {
    if (window.isDestroyed() || window.webContents.isDestroyed()) return;
    window.webContents.send('baander:window:visibility-change', isShown(window));
  };
  window.on('show', sendVisibility);
  window.on('hide', sendVisibility);
  window.on('minimize', sendVisibility);
  window.on('restore', sendVisibility);
  if (onLoaded) window.webContents.once('did-finish-load', () => onLoaded(window));

  const loadDescription = process.env.VITE_DEV_SERVER_URL ? 'dev server URL' : 'built index.html';
  mainWindow.loadURL(trust.mainUrl).catch(err => {
    mainLog.error(`[fatal] Failed to load ${loadDescription}`, err);
    try {
      dialog.showMessageBoxSync(mainWindow!, {
        type: 'error',
        title: 'Main window failed',
        message: `Failed to load ${loadDescription}`,
        detail: String(err),
      });
    } catch {}
    app.exit(1);
  });

  mainWindow.once('ready-to-show', () => mainWindow?.show());
  mainWindow.on('closed', () => (mainWindow = null));

  return mainWindow;
}


export function getMainWindow() {
  return mainWindow;
}
