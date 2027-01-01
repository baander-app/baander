import { fileURLToPath } from 'node:url'
import { build } from 'esbuild'

const WEB_APP = fileURLToPath(new URL('../../..', import.meta.url))

/** The service worker as the build of the app bundles it, for a fixture's server to answer. */
export async function bundleServiceWorker(): Promise<string> {
  const { outputFiles } = await build({
    absWorkingDir: WEB_APP,
    entryPoints: ['src/features/player/services/service-worker.ts'],
    tsconfig: `${WEB_APP}/tsconfig.worker.json`,
    bundle: true,
    write: false,
    format: 'iife',
    target: 'es2020',
  })

  return outputFiles[0]!.text
}
