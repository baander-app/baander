// Retakes the website's pictures of the desktop and TV app from a built Qt client and a preview:
//
//   node ui/site/scripts/capture/qt-client.mjs --base-url <preview url> --client <path to baander>
//        [--libraries <directory>:…] [--account <address>] [--accounts <file>] [--preview <worktree>]
//        [--trust <certificate>] [--scene desktop|tv] [--out <directory>] [--revision <commit>]
//
// The preview holds the sample libraries and accounts of capture.mjs, which must have run once. The
// client comes from --client or BAANDER_QT_CLIENT, and is built from the commit that the record
// names. The account's password is read from BAANDER_CAPTURE_PASSWORD, or from --accounts, by
// default the file capture.mjs keeps the sample accounts' passwords in. TV mode shows only what an
// account was granted, so its account is a listener. --preview names the checkout the preview was
// started from, when it is another one than this.
//
// The client runs in a desktop session of its own, without a screen: a KWin, a D-Bus and a PipeWire
// with a silent output, all in bubblewrap, which hides the system bus and every device but the
// graphics card. Its home directory is made for the run and removed after it. So the run reads and
// writes no settings, keys, notifications or sound of the person who starts it, and sends no
// television a wake message.
//
// The client is operated as a screen reader does it, by the roles and names its interface has for
// AT-SPI, and with keys and a pointer that KWin's fake input protocol sends. Nothing in the client
// is patched. It needs KWin 6.8, bubblewrap, dbus-daemon, busctl, PipeWire with WirePlumber, ffmpeg
// and, for TV mode, Playwright's Chromium, in which the sign-in code is approved.
import { spawn } from 'node:child_process';
import { access, mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { connect } from 'node:net';
import { homedir, tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { setTimeout as wait } from 'node:timers/promises';
import { parseArgs } from 'node:util';
import { chromium } from '@playwright/test';
import { leave, openWindow, signIn } from './application.mjs';
import { LISTENER, NotReady, textProblems } from './checks.mjs';
import { BIG_BUCK_BUNNY } from './film-manifest.mjs';
import { buildManifest } from './library-manifest.mjs';
import { ROOT, SCRATCH, destination, newestCommit, requireEncoder, run, writePictures } from './pictures.mjs';

// ---------------------------------------------------------------------------------------------
// Input: a client of the Wayland protocol that knows one interface, org_kde_kwin_fake_input.

export const KEYS = {
  Return: 0xff0d, Tab: 0xff09, Escape: 0xff1b, Home: 0xff50, Left: 0xff51, Up: 0xff52, Right: 0xff53, Down: 0xff54, Control: 0xffe3,
};

// The connection's objects. KWin wants each new one to have the next number.
const DISPLAY = 1;
const REGISTRY = 2;
const FAKE_INPUT = 3;
const CALLBACK = 4;
const FAKE_INPUT_VERSION = 6;

/** One request: the object, the size and the opcode, then the arguments, each a number, a string or a `fixed`. */
export function wireMessage(object, opcode, ...values) {
  const body = values.map((value) => {
    if (typeof value === 'string') {
      const text = Buffer.from(`${value}\0`);
      const padded = Buffer.alloc(4 + Math.ceil(text.length / 4) * 4);
      padded.writeUInt32LE(text.length);
      text.copy(padded, 4);
      return padded;
    }
    const number = Buffer.alloc(4);
    if (typeof value === 'object') number.writeInt32LE(Math.round(value.fixed * 256));
    else number.writeUInt32LE(value);
    return number;
  });
  const header = Buffer.alloc(8);
  header.writeUInt32LE(object);
  header.writeUInt32LE(((8 + body.reduce((size, part) => size + part.length, 0)) * 0x10000) + opcode, 4);
  return Buffer.concat([header, ...body]);
}

/** The complete events at the start of `bytes`, and the bytes that remain. */
export function wireEvents(bytes) {
  const events = [];
  let at = 0;
  while (bytes.length - at >= 8) {
    const size = bytes.readUInt16LE(at + 6);
    if (bytes.length - at < size) break;
    events.push({ object: bytes.readUInt32LE(at), opcode: bytes.readUInt16LE(at + 4), body: bytes.subarray(at + 8, at + size) });
    at += size;
  }
  return { events, rest: bytes.subarray(at) };
}

/** The X11 keysym of a key's name or of one character. */
export function keysym(key) {
  if (KEYS[key]) return KEYS[key];
  const point = key.codePointAt(0);
  return point < 0x100 ? point : 0x01000000 + point;
}

async function connectInput(socketPath) {
  const socket = connect(socketPath);
  await new Promise((done, failed) => { socket.once('connect', done).once('error', failed); });
  const send = (...message) => socket.write(wireMessage(...message));
  let rest = Buffer.alloc(0);
  const bound = new Promise((done, failed) => {
    socket.on('error', failed).on('data', (chunk) => {
      const read = wireEvents(Buffer.concat([rest, chunk]));
      rest = read.rest;
      for (const { object, opcode, body } of read.events) {
        if (object === DISPLAY && opcode === 0) failed(new Error(`KWin refused the input: ${body.subarray(12, 11 + body.readUInt32LE(8))}`));
        if (object === REGISTRY && opcode === 0) {
          const name = body.subarray(8, 7 + body.readUInt32LE(4)).toString();
          if (name === 'org_kde_kwin_fake_input') {
            send(REGISTRY, 0, body.readUInt32LE(0), name, FAKE_INPUT_VERSION, FAKE_INPUT);
            send(FAKE_INPUT, 0, 'Website pictures', 'Operates the client that is photographed');
            send(DISPLAY, 0, CALLBACK);
          }
        }
        if (object === CALLBACK) done();
      }
    });
  });
  send(DISPLAY, 1, REGISTRY);
  await bound;
  const key = async (sym, pressed) => {
    send(FAKE_INPUT, 12, sym, pressed ? 1 : 0);
    await wait(12);
  };
  return {
    /** Presses a key, with the ones before it held: `press('Control', 'k')`. */
    press: async (...keys) => {
      const syms = keys.map(keysym);
      for (const sym of syms) await key(sym, true);
      for (const sym of syms.toReversed()) await key(sym, false);
    },
    type: async (text) => {
      for (const character of text) {
        await key(keysym(character), true);
        await key(keysym(character), false);
      }
    },
    move: async (x, y) => {
      send(FAKE_INPUT, 9, { fixed: x }, { fixed: y });
      await wait(40);
    },
    close: () => socket.destroy(),
  };
}

// ---------------------------------------------------------------------------------------------
// Reading the interface: the accessible tree the client offers a screen reader on the session's bus.

const ROOT_PATH = '/org/a11y/atspi/accessible/root';

/** The nodes of the tree that `test` accepts, in the order they are read out. */
export function nodesWhere(node, test) {
  return [...(test(node) ? [node] : []), ...node.children.flatMap(child => nodesWhere(child, test))];
}

/** Whether a node is what `wanted` describes: its `role`, its exact `name`, or a pattern its name matches. */
export function describes({ role, name }, node) {
  return (role === undefined || node.role === role)
    && (name === undefined || (name instanceof RegExp ? name.test(node.name) : node.name === name));
}

const described = ({ role = 'item', name = '' }) => `${role} ${name instanceof RegExp ? name : `"${name}"`}`;

function screenReader(bus) {
  let service;
  const call = (path, name, method, ...values) => bus(service, path, name, method, ...values);
  // The client's connection for AT-SPI has no well-known name; it is the one that serves the tree.
  const findService = async () => {
    const [names] = await bus('org.freedesktop.DBus', '/org/freedesktop/DBus', 'org.freedesktop.DBus', 'ListNames');
    for (const name of names.filter(each => each.startsWith(':')).toReversed()) {
      try {
        await bus(name, ROOT_PATH, 'org.a11y.atspi.Accessible', 'GetRoleName');
        service = name;
        return;
      } catch {
        // Another program's connection.
      }
    }
    throw new Error('The client has not opened its accessible tree yet.');
  };
  const read = async (path) => {
    const [[role], [{ data: name }], [children], [[x, y, width, height]]] = await Promise.all([
      call(path, 'org.a11y.atspi.Accessible', 'GetRoleName'),
      call(path, 'org.freedesktop.DBus.Properties', 'Get', 'ss', 'org.a11y.atspi.Accessible', 'Name'),
      call(path, 'org.a11y.atspi.Accessible', 'GetChildren'),
      call(path, 'org.a11y.atspi.Component', 'GetExtents', 'u', '1').catch(() => [[0, 0, 0, 0]]),
    ]);
    // What is out of sight has no size, and neither has anything in it.
    if (path !== ROOT_PATH && (width === 0 || height === 0)) return null;
    const node = { path, role, name, box: { x, y, width, height }, children: [] };
    // An item that goes away while the tree is read has no place in it.
    const read_ = await Promise.all(children.map(([, child]) => read(child).catch(() => null)));
    node.children = read_.filter(child => child !== null);
    return node;
  };
  const tree = async () => {
    if (!service) await findService();
    return read(ROOT_PATH);
  };
  const all = async wanted => nodesWhere(await tree(), node => describes(wanted, node));
  const find = async (wanted, patience = 20000) => {
    const end = Date.now() + patience;
    for (;;) {
      const [node] = await all(wanted).catch((error) => {
        if (Date.now() > end) throw error;
        return [];
      });
      if (node) return node;
      if (Date.now() > end) throw new Error(`The client does not show ${described(wanted)}.`);
      await wait(200);
    }
  };
  return {
    tree,
    all,
    find,
    gone: async (wanted, patience = 20000) => {
      const end = Date.now() + patience;
      while ((await all(wanted)).length > 0) {
        if (Date.now() > end) throw new Error(`The client still shows ${described(wanted)}.`);
        await wait(200);
      }
    },
    /** Presses what is described, or a node that was read before. */
    press: async (wanted) => {
      const { path } = wanted.path ? wanted : await find(wanted);
      const [actions] = await call(path, 'org.a11y.atspi.Action', 'GetActions');
      const index = actions.findIndex(([name]) => name === 'Press');
      if (index < 0) throw new Error(`${described(wanted)} cannot be pressed.`);
      await call(path, 'org.a11y.atspi.Action', 'DoAction', 'i', String(index));
    },
  };
}

// ---------------------------------------------------------------------------------------------
// The private desktop session.

const DBUS_CONFIG = socket => `<!DOCTYPE busconfig PUBLIC "-//freedesktop//DTD D-Bus Bus Configuration 1.0//EN" "http://www.freedesktop.org/standards/dbus/1.0/busconfig.dtd">
<busconfig><type>session</type><listen>unix:path=${socket}</listen><auth>EXTERNAL</auth>
<policy context="default"><allow send_destination="*" eavesdrop="true"/><allow eavesdrop="true"/><allow own="*"/></policy></busconfig>
`;

const exists = path => access(path).then(() => true, () => false);

async function until(ready, what, patience = 15000) {
  const end = Date.now() + patience;
  while (!await ready()) {
    if (Date.now() > end) throw new Error(`${what} did not start.`);
    await wait(50);
  }
}

/**
 * Starts the client in a session of its own whose only screen has the `size`, in the client's
 * pixels, and the `scale`. The client opens maximized. `settings` are the lines of its settings
 * file.
 */
export async function openSession({ client, libraries, server, trust, size, scale, settings }) {
  const home = await mkdtemp(join(tmpdir(), 'baander-qt-'));
  const runtime = join(home, 'run');
  await mkdir(runtime, { mode: 0o700 });
  await mkdir(join(home, 'config/baander'), { recursive: true });
  await writeFile(join(home, 'config/baander/desktop.ini'), ['[General]', ...settings, '[window]', 'maximized=true', ''].join('\n'));
  await writeFile(join(home, 'config/baander/box.conf'), `server_url=${server}\n`);
  // KWin's --scale makes a virtual output larger and leaves its scale at 1. This file sets the scale.
  await writeFile(join(home, 'config/kwinoutputconfig.json'), JSON.stringify([
    { name: 'outputs', data: [{ connectorName: 'Virtual-0', scale }] },
    { name: 'setups', data: [{ lidClosed: false, outputs: [{ enabled: true, outputIndex: 0, position: { x: 0, y: 0 }, priority: 0, replicationSource: '' }] }] },
  ]));
  const busSocket = join(runtime, 'bus');
  await writeFile(join(home, 'bus.conf'), DBUS_CONFIG(busSocket));

  const environment = {
    PATH: '/usr/bin:/bin', LANG: 'en_US.UTF-8', TZ: 'UTC', HOME: home,
    XDG_CONFIG_HOME: join(home, 'config'), XDG_DATA_HOME: join(home, 'data'), XDG_CACHE_HOME: join(home, 'cache'),
    XDG_STATE_HOME: join(home, 'state'), XDG_RUNTIME_DIR: runtime, XDG_CURRENT_DESKTOP: 'KDE',
    DBUS_SESSION_BUS_ADDRESS: `unix:path=${busSocket}`,
  };
  const children = [];
  const start = (command, args, extra = {}) => {
    const child = spawn('bwrap', [
      '--dev-bind', '/', '/', '--dev', '/dev', '--dev-bind-try', '/dev/dri', '/dev/dri', '--proc', '/proc',
      '--tmpfs', '/tmp/.X11-unix', '--tmpfs', '/run/dbus', '--die-with-parent', command, ...args,
    ], { env: { ...environment, ...extra }, stdio: ['ignore', 'pipe', 'pipe'] });
    child.printed = '';
    for (const stream of [child.stdout, child.stderr]) stream.on('data', (chunk) => { child.printed = `${child.printed}${chunk}`.slice(-20000); });
    child.ended = new Promise(done => child.on('exit', done));
    children.push(child);
    return child;
  };
  const close = async () => {
    for (const child of children.toReversed()) {
      child.kill('SIGTERM');
      const stopped = await Promise.race([child.ended.then(() => true), wait(8000, false)]);
      if (!stopped) child.kill('SIGKILL');
    }
    await rm(home, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
  };

  try {
    start('dbus-daemon', [`--config-file=${join(home, 'bus.conf')}`, '--nofork', '--nopidfile']);
    await until(() => exists(busSocket), 'The session bus');
    // A player without an output would stand still, so there is one, which nobody hears.
    start('pipewire', []);
    await until(() => exists(join(runtime, 'pipewire-0')), 'PipeWire');
    start('wireplumber', []);
    start('pw-cli', ['create-node', 'adapter', '{ factory.name=support.null-audio-sink node.name=silent media.class=Audio/Sink object.linger=true audio.position=[FL FR] }']);
    const compositor = start('kwin_wayland', [
      '--virtual', '--width', String(size.width * scale), '--height', String(size.height * scale), '--socket', 'wayland-pictures',
      '--no-lockscreen', '--no-global-shortcuts', '--no-kactivities',
    ], { KWIN_WAYLAND_NO_PERMISSION_CHECKS: '1', KWIN_SCREENSHOT_NO_PERMISSION_CHECKS: '1' });
    await until(() => exists(join(runtime, 'wayland-pictures')), 'KWin').catch((error) => {
      throw new Error(`${error.message}\n${compositor.printed}`);
    });

    const app = start(client, ['--mode', 'desktop'], {
      WAYLAND_DISPLAY: 'wayland-pictures', QT_QPA_PLATFORM: 'wayland', QT_LINUX_ACCESSIBILITY_ALWAYS_ON: '1',
      AT_SPI_BUS_ADDRESS: environment.DBUS_SESSION_BUS_ADDRESS, BAANDER_KEY_STORAGE: 'file', BAANDER_SERVER_URL: server,
      ...(libraries ? { LD_LIBRARY_PATH: libraries } : {}), ...(trust ? { SSL_CERT_FILE: trust } : {}),
    });
    const bus = async (service, path, name, method, ...values) => {
      const { stdout } = await run('busctl', [
        `--address=${environment.DBUS_SESSION_BUS_ADDRESS}`, '--json=short', '--timeout=20', 'call', service, path, name, method, ...values,
      ], { maxBuffer: 2 ** 24 });
      return stdout.trim() === '' ? [] : JSON.parse(stdout).data;
    };
    const input = await connectInput(join(runtime, 'wayland-pictures'));
    const screen = screenReader(bus);
    return {
      app, home, address: environment.DBUS_SESSION_BUS_ADDRESS, bus, input, screen, scale,
      shot: () => captureScreen(environment.DBUS_SESSION_BUS_ADDRESS),
      close: async () => {
        // A client that is stopped without quitting keeps hold of the account's playback for a while.
        await bus('org.mpris.MediaPlayer2.baander', '/org/mpris/MediaPlayer2', 'org.mpris.MediaPlayer2', 'Quit').catch(() => {});
        await Promise.race([app.ended, wait(10000)]);
        input.close();
        await close();
      },
    };
  } catch (error) {
    await close();
    throw error;
  }
}

/** The pixels of the session's screen, without the pointer, as KWin composes them: four bytes each, red first. */
async function captureScreen(address) {
  // KWin writes the pixels into the file descriptor it is given while the call already returns.
  const child = spawn('busctl', [
    `--address=${address}`, '--json=short', 'call', 'org.kde.KWin.ScreenShot2', '/org/kde/KWin/ScreenShot2', 'org.kde.KWin.ScreenShot2',
    'CaptureWorkspace', 'a{sv}h', '1', 'native-resolution', 'b', 'true', '3',
  ], { stdio: ['ignore', 'pipe', 'pipe', 'pipe'] });
  const collect = async (stream) => {
    const parts = [];
    for await (const part of stream) parts.push(part);
    return Buffer.concat(parts);
  };
  const [answer, complaint, pixels] = await Promise.all([child.stdout, child.stderr, child.stdio[3]].map(collect));
  if (answer.length === 0) throw new Error(`KWin took no picture: ${complaint}`);
  const [{ width, height, stride, format }] = JSON.parse(answer).data;
  if (stride.data !== width.data * 4 || pixels.length !== stride.data * height.data) {
    throw new Error(`KWin sent ${pixels.length} bytes for ${width.data} × ${height.data} px.`);
  }
  return { width: width.data, height: height.data, format: format.data, pixels };
}

// ---------------------------------------------------------------------------------------------
// What a run does with the client.

/** The system's colours, which the client follows. The account's own theme stays as it is, also in the other windows of the account. */
const SYSTEM_COLORS = {
  dark: { window: '20,22,24', text: '252,252,252' },
  light: { window: '239,240,241', text: '35,38,41' },
};

async function chooseSystemTheme(session, theme) {
  const { window, text } = SYSTEM_COLORS[theme];
  await writeFile(join(session.home, 'config/kdeglobals'), ['Window', 'View', 'Button'].map(part => (
    `[Colors:${part}]\nBackgroundNormal=${window}\nForegroundNormal=${text}\n`
  )).join(''));
  await run('busctl', [`--address=${session.address}`, 'emit', '/KGlobalSettings', 'org.kde.KGlobalSettings', 'notifyChange', 'ii', '0', '0']);
  await until(async () => {
    const { pixels } = await session.shot();
    // The green of the first pixel, which is the title bar's.
    return (pixels[1] > 127) === (theme === 'light');
  }, `The ${theme} theme`);
  // Colours that fade have finished well within this time.
  await wait(500);
}

/** What the client tells the desktop about its playback. */
function mediaPlayer(session) {
  const call = (name, method, ...values) => session.bus('org.mpris.MediaPlayer2.baander', '/org/mpris/MediaPlayer2', name, method, ...values);
  const property = async name => (await call('org.freedesktop.DBus.Properties', 'Get', 'ss', 'org.mpris.MediaPlayer2.Player', name))[0].data;
  const now = async () => {
    const metadata = await property('Metadata');
    return { title: metadata['xesam:title']?.data, track: metadata['mpris:trackid']?.data, status: await property('PlaybackStatus'), position: await property('Position') / 1e6 };
  };
  const plays = async (title, from = 0) => until(async () => {
    const playing = await now().catch(() => ({}));
    return playing.status === 'Playing' && playing.title === title && playing.position >= from;
  }, `"${title}"`, 90000);
  return {
    now,
    plays,
    // A film that is still opening does not take the first request.
    seek: seconds => until(async () => {
      const { track } = await now();
      await call('org.mpris.MediaPlayer2.Player', 'SetPosition', 'ox', track, String(Math.round(seconds * 1e6)));
      await wait(600);
      return Math.abs((await now()).position - seconds) < 3;
    }, `Playback at ${seconds} s`, 30000),
    pause: () => call('org.mpris.MediaPlayer2.Player', 'Pause'),
  };
}

/** Signs in on the client's own login page, which opens with the cursor in its first field. */
async function signInToClient({ screen, input }, { email, password }) {
  await screen.find({ role: 'push button', name: 'Log in' });
  await input.type(email);
  await input.press('Tab');
  await input.type(password);
  await input.press('Return');
  await screen.find({ role: 'link', name: 'Albums' }).catch(async (error) => {
    const [refusal] = await screen.all({ role: 'alert message' });
    throw refusal ? new Error(`The client could not sign in: ${refusal.name}`) : error;
  });
}

/** Ends the hold that another device keeps on the account's playback after it went away, with the client's own "Play here anyway". */
async function playHere({ screen, input }) {
  await screen.press({ role: 'push button', name: 'Playback destination' });
  await screen.find({ role: 'popup menu', name: 'Playback destination' });
  await wait(500);
  const held = (await screen.all({ role: 'push button', name: 'Play here anyway' })).length > 0;
  if (held) await screen.press({ role: 'push button', name: 'Play here anyway' });
  else await input.press('Escape');
  await screen.gone({ role: 'popup menu' });
}

/** Marks the account's notifications as read: each approval of a television leaves it one. */
async function readNotifications({ screen }) {
  const unread = { role: 'push button', name: /unread notification/ };
  if ((await screen.all(unread)).length === 0) return;
  await screen.press(unread);
  await screen.press({ role: 'push button', name: 'Mark all read' });
  await screen.gone(unread);
  await screen.press({ role: 'push button', name: 'Notifications' });
}

/** Moves the pointer off the window's controls, so that nothing is drawn hovered. */
const restPointer = ({ input }, { width, height }) => input.move(width - 1, height - 1);

/** Why the window cannot be photographed as it is: one phrase for each thing in it that no picture shows. */
export function unfinished(tree) {
  const reasons = [
    [{ role: 'dialog' }, 'a dialog lies over the page'],
    [{ role: 'alert message', name: /\S/ }, 'the page shows a notice'],
    [{ role: 'notification' }, 'a notice lies over the page'],
    [{ role: 'animation', name: 'Loading' }, 'something is still loading'],
    [{ name: /unread notification/ }, 'the account has unread notifications'],
    [{ name: /^Open the party/ }, 'the account is in a party'],
    [{ name: /\S@\S/ }, 'an email address is in view'],
  ];
  return reasons.filter(([wanted]) => nodesWhere(tree, node => describes(wanted, node)).length > 0).map(([, reason]) => reason);
}

/** A part of a picture of the screen as PNG. The rectangle is in the client's pixels. */
async function png({ width, height, pixels }, scale, part) {
  const crop = part ? ['-vf', `crop=${[part.width, part.height, part.x, part.y].map(each => each * scale).join(':')}`] : [];
  const child = spawn('ffmpeg', [
    '-v', 'error', '-f', 'rawvideo', '-pix_fmt', 'rgb0', '-s', `${width}x${height}`, '-i', 'pipe:0', ...crop, '-pix_fmt', 'rgb24', '-c:v', 'png', '-f', 'image2pipe', 'pipe:1',
  ], { stdio: ['pipe', 'pipe', 'inherit'] });
  child.stdin.on('error', () => {}).end(pixels);
  const parts = [];
  for await (const chunk of child.stdout) parts.push(chunk);
  return Buffer.concat(parts);
}

/**
 * Takes one picture in each theme. `views` holds the crops for narrow pages by view, and `text` the
 * size of the smallest text in every view: the client does not say it, so it is the smallest type
 * role that its page uses. A page that is not `readable` has no accessible tree to check, as in TV
 * mode, where the tree is that of the desktop window behind it.
 */
async function takePicture(session, { name, scene, film = false, readable = true, themes, views = {}, text, before }) {
  const picture = { name, scene, film, views: {}, sizes: {}, text };
  const parts = { full: null, ...views };
  for (const theme of themes) {
    if (themes.length > 1) await chooseSystemTheme(session, theme);
    await before?.();
    const shot = await session.shot();
    const [reason] = readable ? unfinished(await session.screen.tree()) : [];
    if (reason) throw new NotReady(reason);
    for (const [view, part] of Object.entries(parts)) {
      const { width, height } = part ?? { width: shot.width / session.scale, height: shot.height / session.scale };
      picture.sizes[view] = { width: width * session.scale, height: height * session.scale };
      (picture.views[view] ??= {})[theme] = await png(shot, session.scale, part);
    }
  }
  const [tooSmall] = textProblems(Object.fromEntries(Object.entries(picture.sizes).map(([view, { width }]) => [view, { width: width / session.scale, text: text[view] }])));
  if (tooSmall) throw new NotReady(tooSmall);
  return picture;
}

const WINDOW = { width: 1136, height: 710 };
const TELEVISION = { width: 1920, height: 1080 };

// The album that plays: each of its songs has synced lyrics. The television shows this line of the first.
const ALBUM = { title: 'Glass Harbour', artist: 'Mira Solberg' };
const LINE = 'And wish on every one before they fall';
// Where the desktop's song stands, in seconds.
const SONG_SECOND = 100;
// The second of Big Buck Bunny where the rabbit looks up from an apple; it stands there for five seconds.
const FILM_SECOND = 95;

/** The second at which a line of a song's synced lyrics begins. */
export function lineStart(lyrics, line) {
  const [, minutes, seconds] = lyrics.split('\n').find(each => each.endsWith(`]${line}`)).match(/^\[(\d+):([\d.]+)\]/);
  return Number(minutes) * 60 + Number(seconds);
}

const song = () => buildManifest().albums.find(({ title }) => title === ALBUM.title).tracks[0];

/** Plays the album with the "Play" of its page. */
async function playAlbum({ screen }) {
  await screen.press({ role: 'link', name: 'Albums' });
  await screen.press({ role: 'list item', name: new RegExp(`^${ALBUM.title}, ${ALBUM.artist}`) });
  await screen.find({ role: 'heading', name: ALBUM.title });
  await wait(1000);
  await screen.press({ role: 'push button', name: 'Play' });
}

async function photographDesktop(options, account, take) {
  const session = await openSession({
    ...options, size: WINDOW, scale: 2, settings: ['followsSystemTheme=true'],
  });
  const { screen, input } = session;
  const player = mediaPlayer(session);
  try {
    await signInToClient(session, account);
    await playHere(session);
    await readNotifications(session);
    await chooseSystemTheme(session, 'dark');
    await playAlbum(session);
    await player.plays(song().title);
    await player.seek(SONG_SECOND);
    const [panel] = await screen.all({ role: 'push button', name: 'Close panel' });
    if (panel) await screen.press({ role: 'push button', name: 'Close panel' });
    await screen.press({ role: 'link', name: 'Albums' });
    await screen.find({ role: 'heading', name: 'Albums' });
    await restPointer(session, WINDOW);
    await wait(2000);
    await take(() => takePicture(session, {
      name: 'desktop-app', scene: 'desktop', themes: ['dark', 'light'], text: { full: 12, tablet: 12, phone: 12 },
      views: { tablet: { x: 224, y: 0, width: 768, height: 710 }, phone: { x: 236, y: 140, width: 376, height: 478 } },
    }));
    await player.pause();

    await screen.press({ role: 'push button', name: 'Movies' });
    await screen.press({ role: 'link', name: 'All Movies' });
    await screen.press({ role: 'list item', name: new RegExp(`^${BIG_BUCK_BUNNY.title}`) });
    await screen.find({ role: 'heading', name: BIG_BUCK_BUNNY.title });
    await screen.press({ role: 'push button', name: /^(Play|Resume)$/ });
    await screen.find({ role: 'slider', name: 'Position' });
    await player.seek(FILM_SECOND);
    const showControls = async () => {
      await input.move(568, 300);
      await input.move(576, 320);
      await wait(400);
    };
    // A film that was begun before says where it goes on.
    await showControls();
    const [dismiss] = await screen.all({ role: 'push button', name: 'Dismiss resume notice' });
    if (dismiss) await screen.press(dismiss);
    await take(() => takePicture(session, {
      name: 'desktop-app-film', scene: 'desktop', film: true, themes: ['dark', 'light'], text: { full: 12, tablet: 12, phone: 12 },
      // Both themes show the same moment, and the controls hide shortly after the pointer rests.
      before: async () => {
        await player.seek(FILM_SECOND);
        await showControls();
      },
      views: { tablet: { x: 0, y: 0, width: 736, height: 710 }, phone: { x: 240, y: 88, width: 456, height: 622 } },
    }));
    await screen.press({ role: 'push button', name: 'Back' });
  } finally {
    await session.close();
  }
}

/** The code of the newest sign-in that waits for an approval, which TV mode shows without an accessible name for it. */
async function pendingCode(preview) {
  const sql = 'SELECT user_code FROM oauth_device_codes WHERE NOT approved ORDER BY created_at DESC LIMIT 1';
  const { stdout } = await run('make', ['--no-print-directory', 'exec', `cmd=php bin/console dbal:run-sql '${sql}'`], { cwd: preview });
  return stdout.match(/\b[A-Z0-9]{4}-[A-Z0-9]{4}\b/)?.[0] ?? null;
}

/** Approves a television's sign-in in the web app, as its QR code asks for on a phone. */
async function approveSignIn(address, account) {
  const browser = await chromium.launch({ args: ['--mute-audio'] });
  try {
    const { page } = await openWindow(browser, new URL(address).origin);
    await signIn(page, account);
    await page.goto(address);
    await page.getByRole('button', { name: 'Approve', exact: true }).click();
    await page.getByText('Your device is connected', { exact: false }).waitFor();
    await leave(page);
  } finally {
    await browser.close();
  }
}

async function photographTelevision(options, account, take) {
  // The client becomes a surface over the whole screen only when TV mode is chosen in it. Started
  // in TV mode, it is a window with a title bar.
  const session = await openSession({ ...options, size: TELEVISION, scale: 1, settings: ['followsSystemTheme=true'] });
  const { screen, input } = session;
  const player = mediaPlayer(session);
  const press = async (...keys) => {
    for (const key of keys) {
      await input.press(key);
      await wait(600);
    }
  };
  try {
    await signInToClient(session, account);
    await playHere(session);
    // What was played last is the first cover of the television's home page. A song counts once it has begun.
    await playAlbum(session);
    await player.plays(song().title, 4);
    await player.pause();
    await screen.press({ role: 'push button', name: 'Menu' });
    await screen.press({ role: 'menu item', name: 'Switch to TV Mode' });
    await screen.press({ role: 'push button', name: 'Switch' });
    // The client has asked for its code by now, and asks for one already when it starts.
    await wait(2000);
    await approveSignIn(`${options.server}/device?user_code=${await pendingCode(options.preview)}`, account);
    // The QR code is the one white area of TV mode, and its margin begins here.
    await until(async () => {
      const { width, pixels } = await session.shot();
      return pixels[(376 * width + 770) * 4 + 1] < 128;
    }, 'The list of members', 40000);
    await wait(1500);
    // The member, the first cover of the home page, and "Play" on the album's page.
    await press('Return');
    await wait(3000);
    await press('Right', 'Return');
    await wait(2500);
    await press('Return');
    const { title, lyrics } = song();
    await player.plays(title, lineStart(lyrics.text, LINE) + 1.2);
    await take(() => takePicture(session, {
      name: 'tv-mode', scene: 'tv', readable: false, themes: ['dark'], text: { full: 24, tablet: 24, phone: 26 },
      // Beside the menu; on a phone the cover with the lyrics.
      views: { tablet: { x: 364, y: 64, width: 1456, height: 940 }, phone: { x: 372, y: 180, width: 968, height: 820 } },
    }));
    await player.pause();
  } finally {
    await session.close();
  }
}

const SCENES = { desktop: photographDesktop, tv: photographTelevision };

async function main() {
  const { values } = parseArgs({
    options: Object.fromEntries(['base-url', 'client', 'libraries', 'preview', 'trust', 'account', 'accounts', 'scene', 'out', 'revision'].map(name => [name, { type: 'string' }])),
  });
  const client = values.client ?? process.env.BAANDER_QT_CLIENT;
  const scenes = values.scene ? [values.scene] : Object.keys(SCENES);
  if (!values['base-url'] || !client || scenes.some(scene => !SCENES[scene])) {
    throw new Error(`Usage: node ui/site/scripts/capture/qt-client.mjs --base-url <preview url> --client <path to baander> [--libraries <directory>:…] [--preview <worktree>] [--trust <certificate>] [--account <address>] [--accounts <file>] [--scene ${Object.keys(SCENES).join('|')}] [--out <directory>] [--revision <commit>]`);
  }
  await requireEncoder();
  const commit = await newestCommit(['ui/qt', 'packages/baander-client-core'], values.revision);
  const email = values.account ?? LISTENER;
  const password = process.env.BAANDER_CAPTURE_PASSWORD
    ?? JSON.parse(await readFile(values.accounts ?? join(SCRATCH, 'accounts.json'), 'utf8'))[email];
  if (!password) throw new Error(`No password for ${email} is known.`);

  // The preview's certificate is signed by the host's own authority, which only a set-up host trusts.
  const authority = values.trust ?? join(process.env.XDG_STATE_HOME ?? join(homedir(), '.local/state'), 'baander/development/host-setup/ca/rootCA.pem');
  const options = {
    client: resolve(client), libraries: values.libraries, server: new URL(values['base-url']).origin, preview: resolve(values.preview ?? ROOT), trust: await exists(authority) ? authority : undefined,
  };
  const refused = [];
  const take = async (picture) => {
    try {
      // Each is written at once, so that a step that fails later takes none away.
      refused.push(...await writePictures([await picture()], destination(values.out), commit));
    } catch (error) {
      if (!(error instanceof NotReady)) throw error;
      refused.push(error.message);
    }
  };
  for (const scene of scenes) {
    console.log(`Scene: ${scene}`);
    await SCENES[scene](options, { email, password }, take).catch(error => refused.push(`${scene}: ${error.message}`));
  }
  if (refused.length > 0) throw new Error(`Not taken:\n${refused.map(reason => `  ${reason}`).join('\n')}`);
}

if (import.meta.main) {
  try {
    await main();
  } catch (error) {
    console.error(error.message);
    process.exitCode = 1;
  }
}
