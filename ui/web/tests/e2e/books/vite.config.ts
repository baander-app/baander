import { defineConfig } from 'vite'
import { fixtureServer } from '../reading/fixture-server'

export default defineConfig(fixtureServer('books', 5191))
