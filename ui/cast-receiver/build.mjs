import { cpSync, mkdirSync, rmSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { argv } from 'node:process'
import { fileURLToPath } from 'node:url'

const root = dirname(fileURLToPath(import.meta.url))
const dist = resolve(root, argv[2] ?? 'dist')
rmSync(dist, { recursive: true, force: true })
mkdirSync(dist, { recursive: true })
for (const file of ['index.html', 'main.js', 'receiver.js']) {
  cpSync(resolve(root, 'src', file), resolve(dist, file))
}
console.log(`Built cast receiver assets in ${dist}`)
