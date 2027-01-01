import { defineConfig } from 'vite';
import { configDefaults } from 'vitest/config';
import react from '@vitejs/plugin-react';
import symfonyPlugin from 'vite-plugin-symfony';
import { build } from 'esbuild';
import { resolve } from 'node:path';
import { mkdirSync } from 'node:fs';
import { writeFile } from 'node:fs/promises';
import { promisify } from 'node:util';
import { brotliCompress, constants, gzip } from 'node:zlib';

const WORKER_SRC = resolve(import.meta.dirname, 'src/features/player/services/service-worker.ts');
const WORKER_DEST = resolve(import.meta.dirname, '../../public/auth-stream-worker.js');
const devOrigin = process.env.BAANDER_DEV_ORIGIN
  ? new URL(process.env.BAANDER_DEV_ORIGIN)
  : undefined;

if (devOrigin && (devOrigin.protocol !== 'https:' || devOrigin.username || devOrigin.password
  || devOrigin.pathname !== '/' || devOrigin.search || devOrigin.hash || devOrigin.port)) {
  throw new Error('BAANDER_DEV_ORIGIN must be an HTTPS origin on port 443.');
}

/** Bundles the service worker, and answers the absolute paths of the sources in it. */
async function compileWorker(): Promise<string[]> {
  mkdirSync(resolve(import.meta.dirname, '../../public'), { recursive: true });
  const { metafile } = await build({
    absWorkingDir: import.meta.dirname,
    entryPoints: [WORKER_SRC],
    outfile: WORKER_DEST,
    tsconfig: resolve(import.meta.dirname, 'tsconfig.worker.json'),
    bundle: true,
    metafile: true,
    format: 'iife',
    target: 'es2020',
    write: true,
    logLevel: 'silent',
  });

  return Object.keys(metafile.inputs).map(path => resolve(import.meta.dirname, path));
}

function copyServiceWorker(): import('vite').Plugin {
  return {
    name: 'copy-service-worker',
    buildEnd() {
      return compileWorker().then(() => undefined);
    },
    async configureServer(server) {
      let sources = new Set<string>();
      const compile = async () => {
        sources = new Set(await compileWorker());
        server.watcher.add([...sources]);
      };
      await compile();
      server.watcher.on('change', (file) => {
        if (sources.has(file)) {
          compile().catch(error => server.config.logger.error(String(error)));
        }
      });
    },
  };
}

const COMPRESSIBLE = /^assets\/.+\.(?:js|css|svg|json|wasm)$/;
/** Below this size a compressed copy saves less than the packet it travels in. */
const SMALLEST_COMPRESSED_BYTES = 1024;

/**
 * Writes a Brotli and a gzip copy beside each compressible asset. The web server sends the copy the
 * browser accepts, so no request pays for the compression and every gateway passes it through.
 */
function storeCompressedAssets(): import('vite').Plugin {
  const brotli = promisify(brotliCompress);
  const gzipped = promisify(gzip);

  return {
    name: 'store-compressed-assets',
    apply: 'build',
    async writeBundle({ dir }, bundle) {
      if (!dir) return;
      await Promise.all(Object.values(bundle)
        .filter(file => COMPRESSIBLE.test(file.fileName))
        .map(file => ({ path: resolve(dir, file.fileName), content: Buffer.from(file.type === 'chunk' ? file.code : file.source) }))
        .filter(({ content }) => content.length >= SMALLEST_COMPRESSED_BYTES)
        .flatMap(({ path, content }) => [
          brotli(content, { params: {
            [constants.BROTLI_PARAM_QUALITY]: constants.BROTLI_MAX_QUALITY,
            [constants.BROTLI_PARAM_SIZE_HINT]: content.length,
          } }).then(compressed => writeFile(`${path}.br`, compressed)),
          gzipped(content, { level: constants.Z_BEST_COMPRESSION }).then(compressed => writeFile(`${path}.gz`, compressed)),
        ]));
    },
  };
}

export default defineConfig({
  base: '/',
  plugins: [react(),
    symfonyPlugin({
      viteDevServerHostname: 'localhost',
      originOverride: devOrigin?.origin,
    }),
    copyServiceWorker(),
    storeCompressedAssets(),
  ],
  resolve: {
    alias: {
      '@': resolve(import.meta.dirname, 'src'),
      '@/shared': resolve(import.meta.dirname, 'src/shared'),
    },
  },
  build: {
    outDir: resolve(import.meta.dirname, '../../public'),
    emptyOutDir: false,
    rollupOptions: {
      input: {
        app: './src/main.tsx',
      },
    },
  },
  server: {
    host: '0.0.0.0',
    cors: true,
    port: 5174,
    strictPort: true,
    ...(devOrigin && {
      allowedHosts: [devOrigin.hostname],
      origin: devOrigin.origin,
      hmr: {
        protocol: 'wss',
        host: devOrigin.hostname,
        clientPort: 443,
        path: '/__vite_hmr',
      },
    }),
  },
  test: {
    exclude: [...configDefaults.exclude, 'tests/e2e/**'],
    coverage: {
      reporter: ['text', 'html', 'json-summary', 'clover'],
    },
    globals: true,
    environment: 'jsdom',
    env: {
      // Outside production builds styled-components appends each rule to its <style> element as a
      // text node, and jsdom reparses the whole element on every insertion, so a first render
      // costs time quadratic in its rule count. Production's CSSOM injection inserts one rule per
      // CSSStyleSheet.insertRule call instead.
      SC_DISABLE_SPEEDY: 'false',
    },
    // Ends a test that hangs. A busy machine needs several times as long for the same test.
    testTimeout: 30_000,
    globalSetup: ['./tests/locked-packages.ts'],
    setupFiles: ['./tests/setup.ts'],
  },
});
