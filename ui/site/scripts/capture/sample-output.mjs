// The output directory of a sample generator: a list of what an earlier run wrote, so that the next
// run replaces its own files and refuses a directory that holds anybody else's.
import { mkdir, readdir, readFile, rm, writeFile } from 'node:fs/promises';
import { join, relative } from 'node:path';

const MARKER = '.sample-library.json';

async function filesIn(directory) {
  const entries = await readdir(directory, { recursive: true, withFileTypes: true }).catch((error) => {
    if (error.code === 'ENOENT') return [];
    throw error;
  });
  return entries.filter(entry => !entry.isDirectory()).map(entry => relative(directory, join(entry.parentPath, entry.name)));
}

/** The files, relative to the directory, that earlier runs wrote; a file of another origin stops the run. */
export async function ownFiles(output) {
  const present = await filesIn(output);
  const own = present.includes(MARKER) ? JSON.parse(await readFile(join(output, MARKER), 'utf8')).files : [];
  const foreign = present.filter(file => file !== MARKER && !own.includes(file));
  if (foreign.length > 0) {
    throw new Error(`Refusing to write into ${output}: it holds ${foreign.length} file(s) this script did not create, such as ${foreign[0]}.`);
  }
  return own;
}

/** Removes the files of an earlier run, or stops when the directory holds anything else. */
export async function clearEarlierRun(output) {
  await Promise.all((await ownFiles(output)).map(file => rm(join(output, file), { force: true })));
}

/** Lists the files of this run before they are written, so an interrupted run is recognised as well. */
export async function announceFiles(output, files) {
  await mkdir(output, { recursive: true });
  await writeFile(join(output, MARKER), `${JSON.stringify({ files }, null, 2)}\n`);
}
