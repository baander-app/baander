const path = require('node:path');

async function main() {
  const [source, scratch, tsmuxer] = process.argv.slice(2);
  const core = path.join(source, 'src/core');
  const projectFactory = require(path.join(core, 'project'));
  const { probe } = require(path.join(core, 'probe'));
  const { JobContext } = require(path.join(core, 'util'));
  const { authorProject } = require(path.join(core, 'pipeline'));
  const tools = { ffmpeg: 'ffmpeg', ffprobe: 'ffprobe', tsmuxer };
  const project = projectFactory.defaultProject();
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
    folder: path.join(scratch, 'popup'),
    makeFolder: true,
    makeIso: false,
    overwrite: false,
  };
  const input = path.join(scratch, 'hdmv/BDMV/STREAM/00000.m2ts');
  const item = projectFactory.newVideoItem(await probe(tools, input));
  item.title = 'Original Test Pattern';
  item.chapters = { mode: 'custom', interval: 4, list: [0, 4, 8] };
  project.items = [item];
  const context = new JobContext({ onLog: console.log });
  console.log(await authorProject(project, { tools, caps: {}, ctx: context }));
}

main().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
