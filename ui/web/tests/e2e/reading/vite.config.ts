import { defineConfig } from 'vite'
import { fixtureServer } from './fixture-server'

export default defineConfig(fixtureServer('reading', 5189))
