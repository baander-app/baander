import { readFileSync } from 'node:fs'

/**
 * Packages that Yarn installed and `yarn.lock` does not name. The lock also names the optional
 * packages of other platforms, so the reverse difference says nothing.
 */
export function packagesOutsideLock(lock: string, installState: string): string[] {
  const locked = new Set(Array.from(lock.matchAll(/^ {2}resolution: "(.+)"$/gm), match => match[1]))
  return Array.from(installState.matchAll(/^"(.+)":$/gm), match => match[1].replace(/@virtual:[0-9a-f]+#/, '@'))
    .filter(name => !locked.has(name))
}

/** Vitest's global setup: a hard-linked `node_modules` keeps the versions of another checkout. */
export default function setup(): void {
  const read = (path: string) => readFileSync(new URL(`../${path}`, import.meta.url), 'utf8')
  const outside = packagesOutsideLock(read('yarn.lock'), read('node_modules/.yarn-state.yml'))
  if (outside.length > 0) {
    throw new Error(`node_modules does not match yarn.lock (${outside.slice(0, 5).join(', ')}); run yarn install --immutable in ui/web first.`)
  }
}
