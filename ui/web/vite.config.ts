import { defineConfig } from 'vite';
import { configDefaults } from 'vitest/config';
import react from '@vitejs/plugin-react';
import symfonyPlugin from 'vite-plugin-symfony';
import { build } from 'esbuild';
import { resolve } from 'node:path';
import { mkdirSync } from 'node:fs';

const WORKER_SRC = resolve(import.meta.dirname, 'src/features/player/services/auth-stream-worker.ts');
const WORKER_DEST = resolve(import.meta.dirname, '../../public/auth-stream-worker.js');
const devOrigin = process.env.BAANDER_DEV_ORIGIN
  ? new URL(process.env.BAANDER_DEV_ORIGIN)
  : undefined;

if (devOrigin && (devOrigin.protocol !== 'https:' || devOrigin.username || devOrigin.password
  || devOrigin.pathname !== '/' || devOrigin.search || devOrigin.hash || devOrigin.port)) {
  throw new Error('BAANDER_DEV_ORIGIN must be an HTTPS origin on port 443.');
}

function compileWorker() {
  mkdirSync(resolve(import.meta.dirname, '../../public'), { recursive: true });
  return build({
    entryPoints: [WORKER_SRC],
    outfile: WORKER_DEST,
    bundle: false,
    format: 'iife',
    target: 'es2020',
    write: true,
    logLevel: 'silent',
  });
}

function copyServiceWorker(): import('vite').Plugin {
  return {
    name: 'copy-service-worker',
    buildEnd() {
      return compileWorker().then(() => undefined);
    },
    async configureServer(server) {
      await compileWorker();
      server.watcher.on('change', (file) => {
        if (file === WORKER_SRC) {
          compileWorker().catch(error => server.config.logger.error(String(error)));
        }
      });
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
    globalSetup: ['./tests/locked-packages.ts'],
    setupFiles: ['./tests/setup.ts'],
  },
});
