// @vitest-environment node
import { existsSync, readFileSync } from 'node:fs'
import { expect, it } from 'vitest'

const file = (path: string) => new URL(`../../../${path}`, import.meta.url)
const page = readFileSync(file('templates/spa.html.twig'), 'utf8')
const linked = (rel: string) => new RegExp(`<link rel="${rel}"[^>]* href="([^"]+)"`).exec(page)?.[1]

it('links the manifest and the icons that the server has', () => {
  expect(linked('manifest')).toBe('/manifest.webmanifest')
  for (const rel of ['icon', 'apple-touch-icon', 'manifest']) expect(existsSync(file(`public${linked(rel)}`)), rel).toBe(true)
})

it('can be added to the Home Screen, where Apple asks for an app without the controls of the browser', () => {
  const manifest = JSON.parse(readFileSync(file('public/manifest.webmanifest'), 'utf8')) as {
    icons: { src: string; purpose?: string }[]
  }

  expect(manifest).toMatchObject({ id: '/', name: 'Bånder', start_url: '/', scope: '/', display: 'standalone' })
  expect(manifest.icons.map(({ purpose }) => purpose)).toContain('maskable')
  for (const { src } of manifest.icons) expect(existsSync(file(`public${src}`)), src).toBe(true)
})
