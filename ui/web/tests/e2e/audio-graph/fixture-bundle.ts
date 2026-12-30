import { execFileSync } from 'node:child_process'
import { createRequire } from 'node:module'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { build } from 'esbuild'

/** One channel of 16-bit samples at 8 kHz with a tone. */
export function wave(seconds: number, frequency: number): Buffer {
  const rate = 8000
  const samples = seconds * rate
  const result = Buffer.alloc(44 + samples * 2)
  result.write('RIFF', 0)
  result.writeUInt32LE(result.length - 8, 4)
  result.write('WAVEfmt ', 8)
  result.writeUInt32LE(16, 16)
  result.writeUInt16LE(1, 20)
  result.writeUInt16LE(1, 22)
  result.writeUInt32LE(rate, 24)
  result.writeUInt32LE(rate * 2, 28)
  result.writeUInt16LE(2, 32)
  result.writeUInt16LE(16, 34)
  result.write('data', 36)
  result.writeUInt32LE(samples * 2, 40)
  for (let index = 0; index < samples; index++) {
    result.writeInt16LE(Math.round(6000 * Math.sin(2 * Math.PI * frequency * index / rate)), 44 + index * 2)
  }

  return result
}

/** Stands for the analysis worklets, which the fixtures leave out. */
export function analysisModule(pathname: string): string {
  const name = pathname.includes('spectrum') ? 'wasm-spectrum' : 'magic-soup-processor'

  return `class Analysis extends AudioWorkletProcessor {constructor(){super();this.port.onmessage=()=>this.port.postMessage({type:'ready'})}process(){return true}}registerProcessor('${name}',Analysis)`
}

/**
 * The page script for a fixture: the application's sources with its external services replaced.
 * `AUDIO_GRAPH_SOURCE_REF` takes the sources of another revision, unpacked in the temporary folder.
 */
export async function bundleFixture(entry: URL, temporary: string): Promise<string> {
  const webRoot = fileURLToPath(new URL('../../../', import.meta.url))
  let sourceRoot = resolve(webRoot, 'src')
  if (process.env.AUDIO_GRAPH_SOURCE_REF) {
    const archive = execFileSync('git', ['archive', process.env.AUDIO_GRAPH_SOURCE_REF, 'ui/web/src'], { cwd: resolve(webRoot, '../..'), maxBuffer: 32 * 1024 * 1024 })
    execFileSync('tar', ['-x', '-C', temporary], { input: archive })
    sourceRoot = resolve(temporary, 'ui/web/src')
  }
  const require = createRequire(import.meta.url)
  const bundle = await build({ bundle: true, write: false, platform: 'browser', format: 'iife',
    entryPoints: [fileURLToPath(entry)], absWorkingDir: webRoot,
    alias: { '@': sourceRoot }, nodePaths: [resolve(webRoot, 'node_modules')],
    // Vite replaces import.meta.env at build time; the IIFE bundle gets the production values.
    define: { 'import.meta.env': JSON.stringify({ MODE: 'production', BASE_URL: '/', DEV: false, PROD: true, SSR: false }) },
    plugins: [{ name: 'external-services', setup(plugin) {
      plugin.onResolve({ filter: /^(?:react(?:-dom)?|zustand|scheduler|sonner|axios|@tanstack\/(?:react-query|query-core))(?:\/.*)?$/ }, args => ({
        path: require.resolve(args.path === 'axios' ? 'axios/dist/browser/axios.cjs' : args.path),
      }))
      plugin.onResolve({ filter: /(?:activity-service|eq-reapply|wasm-loader|server-liveness)$/ }, args => ({ path: args.path, namespace: 'fixture' }))
      plugin.onLoad({ filter: /.*/, namespace: 'fixture' }, args => ({ contents: args.path.endsWith('activity-service')
        ? 'export const activityService={recordPlay(payload){(globalThis.playbackActivity??=[]).push(payload.songId)}}'
        : args.path.endsWith('eq-reapply') ? 'export function reapplyAllEqState(){}'
        // The app probes through its shared API client; the fixture asks the same endpoint with the same rule.
        : args.path.endsWith('server-liveness') ? "export async function probeServerLiveness(){try{const response=await fetch('/live',{cache:'no-store'});if(!response.ok)return 'down';const body=await response.json().catch(()=>null);return body?.draining===true?'down':'up'}catch{return 'down'}}"
        : `const api=new Proxy({}, {get:()=>()=>{}}); export const getLoudness=async()=>api,getDynamics=async()=>api,getSpectralFeatures=async()=>api; export const getWasmUrl=()=>'/analysis.wasm',getAudioWorkletUrl=file=>'/'+file;` }))
    } }],
  })

  return 'window.Worker=class {postMessage(){} terminate(){}};\n' + bundle.outputFiles[0].text
}
