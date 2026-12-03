// Authors the synthetic HDMV, BD-J, BD-J probe and HDMV pop-up Blu-ray fixtures,
// their UDF 2.50 images and a manifest into a new caller-owned directory.
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const { parseArgs } = require('node:util');
const { writeUdf250 } = require('./udf.cjs');

const SOURCE = __dirname;
const REPOSITORY = path.resolve(SOURCE, '../../../..');
const WIDTH = 1920;
const HEIGHT = 1080;
const FPS = 23.976;
const FRAME_RATE = '24000/1001';
// A 240-frame menu loop lasts 10.01 s, under the fixture runtime's 11-second title threshold.
const MENU_FRAMES = 240;
const CHAPTERS = [0, 4, 8];
const PLAYLIST = { MENU: 0, FEATURE: 1, BONUS: 2 };
const OBJECT = { FIRST_PLAY: 0, MENU: 1, FEATURE: 2, BONUS: 3 };
const USAGE = 'Usage: node tests/Fixtures/DiscMenus/bluray/generate.cjs --scratch DIR --disc-forge DIR '
  + '--cookbook DIR --bdj-jar JAR --tsmuxer FILE';

function run(command, args) {
  execFileSync(command, args.map(String), { stdio: 'inherit' });
}

function ffmpeg(...args) {
  run('ffmpeg', ['-hide_banner', '-loglevel', 'error', '-y', ...args]);
}

function digest(file) {
  return crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
}

function options() {
  const names = ['scratch', 'disc-forge', 'cookbook', 'bdj-jar', 'tsmuxer'];
  const { values } = parseArgs({ options: Object.fromEntries(names.map((name) => [name, { type: 'string' }])) });
  const resolved = {};
  for (const name of names) {
    if (!values[name] || !path.isAbsolute(values[name])) throw new Error(`--${name} needs an absolute path\n${USAGE}`);
    resolved[name] = path.resolve(values[name]);
  }
  const inRepository = path.relative(REPOSITORY, resolved.scratch);
  if (inRepository !== '..' && !inRepository.startsWith(`..${path.sep}`)) throw new Error('--scratch must be outside the repository');
  if (fs.existsSync(resolved.scratch)) throw new Error('--scratch must be a new directory');
  return resolved;
}

function generateMedia(root) {
  const media = path.join(root, 'media');
  fs.mkdirSync(media);
  for (const [name, pattern] of [['main', 'testsrc2'], ['bonus', 'smptebars']]) {
    const marker = name === 'main'
      ? ['-vf', [['0xff0000', 'lt(t,4)'], ['0x00ff00', 'gte(t,4)*lt(t,8)'], ['0x0000ff', 'gte(t,8)']]
        .map(([color, when]) => `drawbox=x=96:y=72:w=192:h=108:color=${color}:t=fill:enable='${when}'`).join(',')]
      : [];
    ffmpeg(
      '-f', 'lavfi', '-i', `${pattern}=size=${WIDTH}x${HEIGHT}:rate=${FRAME_RATE}`,
      '-t', '12', ...marker, '-c:v', 'libx264', '-preset', 'ultrafast',
      '-profile:v', 'high', '-level', '4.1', '-pix_fmt', 'yuv420p',
      '-x264-params', 'keyint=24:min-keyint=1:bframes=0',
      '-f', 'h264', path.join(media, `${name}.264`),
    );
  }
  for (const [language, frequency] of [['deu', 440], ['eng', 660]]) {
    ffmpeg(
      '-f', 'lavfi', '-i', `sine=frequency=${frequency}:sample_rate=48000`,
      '-t', '12', '-ac', '2', '-c:a', 'ac3', '-b:a', '192k', path.join(media, `${language}.ac3`),
    );
  }
  fs.writeFileSync(path.join(media, 'eng.srt'), '1\n00:00:01,000 --> 00:00:04,000\nORIGINAL FIXTURE SUBTITLE\n');
  return media;
}

function loadDiscForge(source) {
  const core = path.join(source, 'src/core');
  const canvas = require(path.join(source, 'node_modules/@napi-rs/canvas'));
  canvas.GlobalFonts.registerFromPath(path.join(source, 'assets/fonts/Inter-Bold.otf'), 'Inter');
  return {
    canvas,
    ig: require(path.join(core, 'bd/ig')),
    hdmv: require(path.join(core, 'bd/hdmv')),
    navigation: require(path.join(core, 'bd/navigation')),
    author: require(path.join(core, 'bd/author')),
    project: require(path.join(core, 'project')),
    probe: require(path.join(core, 'probe')),
    pipeline: require(path.join(core, 'pipeline')),
    util: require(path.join(core, 'util')),
  };
}

function draw(forge, width, height, paint) {
  const canvas = forge.canvas.createCanvas(width, height);
  const context = canvas.getContext('2d');
  paint(context);
  return { canvas, data: context.getImageData(0, 0, width, height).data, width, height };
}

const STATES = {
  normal: { fill: '#26324a', text: '#dce3f0' },
  selected: { fill: '#f5c518', text: '#111111' },
  activated: { fill: '#3cb371', text: '#ffffff' },
};

function buttonImage(forge, width, height, label, state) {
  return draw(forge, width, height, (context) => {
    context.fillStyle = STATES[state].fill;
    context.fillRect(0, 0, width, height);
    context.fillStyle = STATES[state].text;
    context.font = `700 ${Math.min(22, height - 8)}px Inter`;
    context.textAlign = 'center';
    context.textBaseline = 'middle';
    context.fillText(label, width / 2, height / 2 + 1);
  });
}

// Pages 0, 1 and 2 hold the main, chapter and language buttons. Button ids are
// page-local; `nav` names the neighbours as [up, down, left, right]. The runtime's
// fixture check expects the main and chapter button corners.
function menuPages(forge) {
  const { cmd, gpr } = forge.hdmv;
  const page = (index, button) => [cmd.setButtonPage({ page: index, button })];
  const main = [
    ['PLAY', [cmd.jumpTitle(1)]],
    ['COLOUR BARS', [cmd.jumpTitle(2)]],
    ['CHAPTERS', page(1, 1)],
    ['LANGUAGES', page(2, 1)],
  ].map(([label, commands], index) => ({
    label, commands, x: 810, y: 691 + 32 * index, width: 300, height: 28,
    nav: [(index + 3) % 4 + 1, (index + 1) % 4 + 1, index + 1, index + 1],
  }));
  const chapters = [
    ...CHAPTERS.map((_, index) => ({
      label: `CHAPTER ${index + 1}`, x: 390 + 420 * index, y: 611, width: 300, height: 96,
      commands: [cmd.move(gpr(0), index), cmd.jumpTitle(1)],
      nav: [4, 4, (index + 2) % 3 + 1, (index + 1) % 3 + 1],
    })),
    { label: 'BACK', x: 810, y: 741, width: 300, height: 28, commands: page(0, 3), nav: [2, 2, 4, 4] },
  ];
  const languages = [
    { label: 'DEUTSCH', x: 580, y: 564, commands: [cmd.move(gpr(1), 1)], nav: [5, 2, 3, 3] },
    { label: 'ENGLISH', x: 580, y: 659, commands: [cmd.move(gpr(1), 2)], nav: [1, 5, 4, 4] },
    { label: 'SUBTITLES OFF', x: 1040, y: 564, commands: [cmd.move(gpr(2), 0)], nav: [6, 4, 1, 1] },
    { label: 'ENGLISH SUBTITLES', x: 1040, y: 659, commands: [cmd.move(gpr(2), 1)], nav: [3, 6, 2, 2] },
    { label: 'BACK', x: 600, y: 789, commands: page(0, 4), nav: [2, 1, 6, 6] },
    { label: 'PLAY', x: 1020, y: 789, commands: [cmd.jumpTitle(1)], nav: [4, 3, 5, 5] },
  ].map((button) => ({ ...button, width: 300, height: 40 }));
  return [main, chapters, languages].map((buttons, id) => ({
    id,
    // 0xFFFF keeps the button the menu object selected when the looping playlist restarts the page.
    defaultButton: id === 0 ? 0xffff : 1,
    buttons: buttons.map((button, index) => ({
      id: index + 1,
      x: button.x,
      y: button.y,
      up: button.nav[0],
      down: button.nav[1],
      left: button.nav[2],
      right: button.nav[3],
      commands: button.commands,
      ...Object.fromEntries(Object.keys(STATES).map((state) => [state, buttonImage(forge, button.width, button.height, button.label, state)])),
    })),
  }));
}

function segment(type, payload) {
  const header = Buffer.alloc(3);
  header[0] = type;
  header.writeUInt16BE(payload.length, 1);
  return Buffer.concat([header, payload]);
}

function supFrame(seconds, payload) {
  const header = Buffer.alloc(10);
  header.write('PG', 0, 'latin1');
  header.writeUInt32BE(Math.round(seconds * 90000), 2);
  header.writeUInt32BE(Math.round(seconds * 90000), 6);
  return Buffer.concat([header, payload]);
}

// One presentation graphics epoch shows `text` from `start` to `end` seconds as a
// bottom-centred bitmap: PCS, WDS, PDS, ODS and END, then an empty composition.
function subtitleSup(forge, text, start, end) {
  const image = draw(forge, 1200, 90, (context) => {
    context.font = '700 56px Inter';
    context.textAlign = 'center';
    context.textBaseline = 'middle';
    context.lineWidth = 8;
    context.strokeStyle = '#000000';
    context.strokeText(text, 600, 46);
    context.fillStyle = '#ffffff';
    context.fillText(text, 600, 46);
  });
  const x = (WIDTH - image.width) / 2;
  const y = HEIGHT - image.height - 60;
  const { palette, indexed } = forge.ig.quantize([image]);
  const rle = forge.ig.rleEncode(indexed[0], image.width, image.height);
  const composition = (number, state, objects) => {
    const pcs = Buffer.alloc(11 + objects * 8);
    pcs.writeUInt16BE(WIDTH, 0);
    pcs.writeUInt16BE(HEIGHT, 2);
    pcs[4] = forge.ig.frameRateCode(FPS) << 4;
    pcs.writeUInt16BE(number, 5);
    pcs[7] = state;
    pcs[10] = objects;
    if (objects) {
      pcs.writeUInt16BE(x, 15);
      pcs.writeUInt16BE(y, 17);
    }
    return segment(0x16, pcs);
  };
  const window = Buffer.alloc(10);
  window[0] = 1;
  window.writeUInt16BE(x, 2);
  window.writeUInt16BE(y, 4);
  window.writeUInt16BE(image.width, 6);
  window.writeUInt16BE(image.height, 8);
  const pds = Buffer.concat([
    Buffer.from([0, 0]),
    ...palette.map((colour, index) => {
      const { Y, Cb, Cr } = forge.ig.rgbToYCbCr(colour.r, colour.g, colour.b, true);
      return Buffer.from([index, Y, Cr, Cb, colour.a]);
    }),
    Buffer.from([forge.ig.TRANSPARENT, 16, 128, 128, 0]),
  ]);
  const object = Buffer.alloc(11);
  object[3] = 0xc0;
  object.writeUIntBE(rle.length + 4, 4, 3);
  object.writeUInt16BE(image.width, 7);
  object.writeUInt16BE(image.height, 9);
  const ods = Buffer.concat([object, rle]);
  if (ods.length > 0xffff) throw new Error('The subtitle bitmap needs more than one object segment');
  return Buffer.concat([
    supFrame(start, composition(0, 0x80, 1)),
    supFrame(start, segment(0x17, window)),
    supFrame(start, segment(0x14, pds)),
    supFrame(start, segment(0x15, ods)),
    supFrame(start, segment(0x80, Buffer.alloc(0))),
    supFrame(end, composition(1, 0x00, 0)),
    supFrame(end, segment(0x17, window)),
    supFrame(end, segment(0x80, Buffer.alloc(0))),
  ]);
}

function menuBackground(forge, file) {
  const background = draw(forge, WIDTH, HEIGHT, (context) => {
    const gradient = context.createLinearGradient(0, 0, 0, HEIGHT);
    gradient.addColorStop(0, '#0b1324');
    gradient.addColorStop(1, '#1d2b4a');
    context.fillStyle = gradient;
    context.fillRect(0, 0, WIDTH, HEIGHT);
    context.fillStyle = '#ffffff';
    context.textAlign = 'center';
    context.font = '700 96px Inter';
    context.fillText('BAANDER HD MENU', WIDTH / 2, 360);
    context.font = '700 36px Inter';
    context.fillStyle = '#9fb0d0';
    context.fillText('ORIGINAL SYNTHETIC FIXTURE', WIDTH / 2, 440);
  });
  fs.writeFileSync(file, background.canvas.toBuffer('image/png'));
}

async function generateHdmv(root, media, forge, tsmuxer) {
  const { cmd, gpr } = forge.hdmv;
  const disc = path.join(root, 'hdmv');
  const work = path.join(root, 'hdmv-work');
  fs.mkdirSync(disc);
  fs.mkdirSync(work);
  const context = new forge.util.JobContext({ onLog: console.log });
  const tools = { ffmpeg: 'ffmpeg', ffprobe: 'ffprobe', tsmuxer };
  const label = 'BAANDER_HD_MENU';
  const quoted = (file) => `"${file}"`;
  const video = (file) => `V_MPEG4/ISO/AVC, ${quoted(file)}, insertSEI, contSPS, fps=${FPS}`;

  const background = path.join(work, 'menu.png');
  menuBackground(forge, background);
  // The runtime's fixture check requires a menu clip that spans more than one cell chunk.
  const menuVideo = path.join(work, 'menu.264');
  ffmpeg(
    '-loop', '1', '-framerate', FRAME_RATE, '-i', background, '-frames:v', MENU_FRAMES,
    '-c:v', 'libx264', '-preset', 'veryfast', '-tune', 'stillimage', '-profile:v', 'high', '-level', '4.1',
    '-b:v', '2000k', '-pix_fmt', 'yuv420p',
    '-x264-params', 'bluray-compat=1:keyint=24:min-keyint=1:open-gop=0:vbv-maxrate=30000:vbv-bufsize=30000:nal-hrd=vbr:slices=4:aud=1',
    '-f', 'h264', menuVideo,
  );
  const menuAudio = path.join(work, 'menu.ac3');
  ffmpeg('-f', 'lavfi', '-i', 'anullsrc=r=48000:cl=stereo', '-t', MENU_FRAMES * 1001 / 24000, '-c:a', 'ac3', '-b:a', '192k', menuAudio);
  const graphics = forge.ig.buildDisplaySet({ width: WIDTH, height: HEIGHT, fps: FPS, popup: false, pages: menuPages(forge) });
  const menuGraphics = path.join(work, 'menu-ig.sup');
  fs.writeFileSync(menuGraphics, forge.ig.toSup(graphics, 0.02).sup);
  await forge.author.muxClip(context, tools, disc, work, PLAYLIST.MENU, [
    video(menuVideo),
    `A_AC3, ${quoted(menuAudio)}, lang=und`,
    `S_HDMV/PGS, ${quoted(menuGraphics)}, fps=${FPS}, lang=und`,
  ], { label });
  forge.author.convertIgTrack(disc, PLAYLIST.MENU);

  const subtitles = path.join(work, 'eng.sup');
  fs.writeFileSync(subtitles, subtitleSup(forge, 'ORIGINAL FIXTURE SUBTITLE', 1, 4));
  await forge.author.muxClip(context, tools, disc, work, PLAYLIST.FEATURE, [
    video(path.join(media, 'main.264')),
    ...['deu', 'eng'].map((language) => `A_AC3, ${quoted(path.join(media, `${language}.ac3`))}, lang=${language}`),
    `S_HDMV/PGS, ${quoted(subtitles)}, fps=${FPS}, lang=eng`,
  ], { chapters: CHAPTERS, label });
  await forge.author.muxClip(context, tools, disc, work, PLAYLIST.BONUS, [video(path.join(media, 'bonus.264'))], { label });

  // GPR0 holds the feature's start mark, GPR1 its audio stream and GPR2 whether
  // its subtitle stream shows; the language page sets the last two. The feature
  // object moves the mark to GPR3 and clears GPR0 before playing, so a menu call
  // that leaves the feature cannot carry a chapter choice into the next Play. A
  // SetStream operand carries the audio flag in bit 31 and its stream in bits
  // 16-27, and the subtitle flag in bit 15, its display flag in bit 14 and its
  // stream in bits 0-11.
  const setStream = (operand) => {
    const command = cmd.setStream({});
    command.writeUInt32BE(operand >>> 0, 4);
    return command;
  };
  const feature = [
    cmd.eq(gpr(1), 1), setStream(0x80000000 | (1 << 16)),
    cmd.eq(gpr(1), 2), setStream(0x80000000 | (2 << 16)),
    cmd.eq(gpr(2), 0), setStream(0x8000 | 1),
    cmd.eq(gpr(2), 1), setStream(0x8000 | 0x4000 | 1),
    cmd.move(gpr(3), gpr(0)),
    cmd.move(gpr(0), 0),
    cmd.playPLatMK(PLAYLIST.FEATURE, gpr(3)),
    cmd.jumpObject(OBJECT.MENU),
  ];
  forge.navigation.writeNavigation(path.join(disc, 'BDMV'), {
    firstPlayObject: OBJECT.FIRST_PLAY,
    topMenuObject: OBJECT.MENU,
    titleObjects: [OBJECT.FEATURE, OBJECT.BONUS],
  }, [
    {
      commands: [cmd.move(gpr(0), 0), cmd.move(gpr(1), 1), cmd.move(gpr(2), 0), cmd.jumpObject(OBJECT.MENU)],
      menuCallMask: true,
      titleSearchMask: true,
    },
    { commands: [cmd.setButtonPage({ page: 0, button: 1 }), cmd.playPL(PLAYLIST.MENU), cmd.goto(1)] },
    { commands: feature, resume: true },
    { commands: [cmd.playPL(PLAYLIST.BONUS), cmd.jumpObject(OBJECT.MENU)], resume: true },
  ]);
  fs.rmSync(work, { recursive: true });
}

function generateBdj(root, cookbook, apiJar) {
  const classes = path.join(root, 'bdj-classes');
  fs.mkdirSync(classes);
  run('javac', ['--release', '8', '-cp', apiJar, '-d', classes, path.join(SOURCE, 'GunBunnyXlet.java')]);
  const disc = path.join(root, 'bdj');
  fs.cpSync(path.join(root, 'hdmv'), disc, { recursive: true });
  fs.copyFileSync(path.join(cookbook, 'release-notes/LICENSE.html'), path.join(disc, 'HD-COOKBOOK-LICENSE.html'));
  const bdmv = path.join(disc, 'BDMV');
  fs.mkdirSync(path.join(bdmv, 'JAR'), { recursive: true });
  fs.mkdirSync(path.join(bdmv, 'BDJO'), { recursive: true });
  run('jar', ['cf', path.join(bdmv, 'JAR/00000.jar'), '-C', classes, '.']);
  fs.copyFileSync(path.join(cookbook, 'DiscCreationTools/bdjo/samples/00000.bdjo'), path.join(bdmv, 'BDJO/00000.bdjo'));
  // Interactive BD-J entries follow the Cookbook Bridgehead disc's index layout:
  // first play, top menu and the one title all start BD-J object 00000.
  const entry = Buffer.concat([Buffer.from('800000008000', 'hex'), Buffer.from('00000\0', 'latin1')]);
  const titles = Buffer.alloc(2);
  titles.writeUInt16BE(1);
  const body = Buffer.concat([entry, entry, titles, entry]);
  const appInfo = Buffer.concat([u32(34), Buffer.alloc(34)]);
  const index = Buffer.concat([
    Buffer.from('INDX0200', 'latin1'), u32(40 + appInfo.length), u32(0), Buffer.alloc(24),
    appInfo, u32(body.length), body,
  ]);
  fs.writeFileSync(path.join(bdmv, 'index.bdmv'), index);
  fs.copyFileSync(path.join(bdmv, 'index.bdmv'), path.join(bdmv, 'BACKUP/index.bdmv'));
  fs.cpSync(path.join(bdmv, 'BDJO'), path.join(bdmv, 'BACKUP/BDJO'), { recursive: true });
}

// The probe disc is the BD-J disc with another JAR. Its BDJO names GunBunnyXlet,
// so a generated entry class of that name extends ProbeXlet. The JAR carries the
// probe's native library, which ProbeXlet writes into the scratch and loads.
function generateBdjProbe(root, apiJar) {
  const work = path.join(root, 'bdj-probe-work');
  const classes = path.join(work, 'classes');
  fs.mkdirSync(classes, { recursive: true });
  const entry = path.join(work, 'GunBunnyXlet.java');
  fs.writeFileSync(entry, 'package com.hdcookbook.gunbunny;\n\npublic class GunBunnyXlet extends ProbeXlet {\n}\n');
  run('javac', ['--release', '8', '-cp', apiJar, '-d', classes, path.join(SOURCE, 'ProbeXlet.java'), entry]);
  run('cc', ['-shared', '-fPIC', '-O2', '-Wall', '-Wextra', '-Werror', '-o', path.join(classes, 'libbaanderprobe.so'),
    path.join(SOURCE, 'probe_native.c')]);
  const disc = path.join(root, 'bdj-probe');
  fs.cpSync(path.join(root, 'bdj'), disc, { recursive: true });
  const jar = path.join(disc, 'BDMV/JAR/00000.jar');
  fs.rmSync(jar);
  run('jar', ['cf', jar, '-C', classes, '.']);
  fs.rmSync(work, { recursive: true });
}

function u32(value) {
  const buffer = Buffer.alloc(4);
  buffer.writeUInt32BE(value);
  return buffer;
}

// Disc Forge Studio authors the pop-up disc itself from the HDMV feature clip; its
// numbering puts the menu pages first, so the feature is playlist 00005.
async function generatePopup(root, forge, tsmuxer) {
  const tools = { ffmpeg: 'ffmpeg', ffprobe: 'ffprobe', tsmuxer };
  const project = forge.project.defaultProject();
  project.name = 'Original HDMV Popup';
  project.format = 'bd';
  project.processing = 'passthrough';
  project.audioMode = 'copy';
  project.menu.title = 'Original Popup Fixture';
  project.menu.popup = true;
  project.menu.sceneDisplay = 'text';
  project.menu.fileDisplay = 'text';
  project.menu.skipMenu = true;
  project.output = {
    ...project.output,
    label: 'ORIGINAL_POPUP',
    folder: path.join(root, 'popup'),
    makeFolder: true,
    makeIso: false,
    overwrite: false,
  };
  const input = path.join(root, `hdmv/BDMV/STREAM/${String(PLAYLIST.FEATURE).padStart(5, '0')}.m2ts`);
  const item = forge.project.newVideoItem(await forge.probe.probe(tools, input));
  item.title = 'Original Test Pattern';
  item.chapters = { mode: 'custom', interval: 4, list: CHAPTERS };
  project.items = [item];
  const context = new forge.util.JobContext({ onLog: console.log });
  console.log(await forge.pipeline.authorProject(project, { tools, caps: {}, ctx: context }));
}

async function main() {
  const args = options();
  const required = [
    path.join(args['disc-forge'], 'src/core/pipeline.js'),
    path.join(args['disc-forge'], 'node_modules/@napi-rs/canvas/package.json'),
    path.join(args.cookbook, 'DiscCreationTools/bdjo/samples/00000.bdjo'),
    path.join(args.cookbook, 'release-notes/LICENSE.html'),
    args['bdj-jar'],
    args.tsmuxer,
  ];
  for (const file of required) {
    if (!fs.statSync(file, { throwIfNoEntry: false })?.isFile()) throw new Error(`missing local prerequisite: ${file}`);
  }
  const forge = loadDiscForge(args['disc-forge']);
  const root = args.scratch;
  fs.mkdirSync(root);
  const media = generateMedia(root);
  await generateHdmv(root, media, forge, args.tsmuxer);
  generateBdj(root, args.cookbook, args['bdj-jar']);
  generateBdjProbe(root, args['bdj-jar']);
  await generatePopup(root, forge, args.tsmuxer);
  const discs = [
    ['hdmv', 'hdmv.iso', 'BAANDER_HD_MENU'],
    ['bdj', 'bdj.iso', 'BAANDER_BDJ_INPUT'],
    ['bdj-probe', 'bdj-probe.iso', 'BAANDER_BDJ_PROBE'],
    ['popup/ORIGINAL_POPUP', 'popup.iso', 'ORIGINAL_POPUP'],
  ];
  for (const [folder, image, label] of discs) {
    writeUdf250(path.join(root, folder), path.join(root, image), { label });
  }
  const manifest = {
    local_inputs: Object.fromEntries(required.map((file) => [file, digest(file)])),
    images: Object.fromEntries(discs.map(([, image]) => [image, digest(path.join(root, image))])),
    fixtures: discs.map(([folder]) => folder),
  };
  fs.writeFileSync(path.join(root, 'fixture-manifest.json'), `${JSON.stringify(manifest, null, 2)}\n`);
  console.log(`Fixtures: ${root}`);
}

main().catch((error) => {
  console.error(error.message || error);
  process.exitCode = 1;
});
