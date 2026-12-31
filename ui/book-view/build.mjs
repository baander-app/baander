// Builds the page that the desktop and Android apps load. With --check, compares it with the files of the last build.
import { readFile, mkdir, writeFile } from 'node:fs/promises'
import { build } from 'esbuild'

const root = import.meta.dirname
const { outputFiles: [script] } = await build({
  absWorkingDir: root,
  entryPoints: ['host/host.ts'],
  outfile: 'dist/host.js',
  bundle: true,
  format: 'iife',
  // The oldest browser view that the apps run in.
  target: 'chrome133',
  charset: 'utf8',
  legalComments: 'none',
  banner: { js: '// Built from ui/book-view by `yarn build`. Do not edit.' },
  write: false,
})
const files = {
  'dist/host.html': await readFile(`${root}/host/host.html`),
  'dist/host.js': Buffer.from(script.contents),
}

if (process.argv.includes('--check')) {
  const stale = []
  for (const [name, contents] of Object.entries(files)) {
    const built = await readFile(`${root}/${name}`).catch(() => null)
    if (!built?.equals(contents)) stale.push(name)
  }
  if (stale.length > 0) {
    console.error(`Out of date: ${stale.join(', ')}. Run \`yarn build\` in ui/book-view and commit the result.`)
    process.exit(1)
  }
} else {
  await mkdir(`${root}/dist`, { recursive: true })
  for (const [name, contents] of Object.entries(files)) await writeFile(`${root}/${name}`, contents)
}
