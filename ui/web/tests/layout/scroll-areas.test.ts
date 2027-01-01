import { expect, it } from 'vitest'

const sources = import.meta.glob<string>('/src/**/*.{ts,tsx,css}', { query: '?raw', import: 'default', eager: true })
const SCROLLS = /overflow(?:-y)?:\s*(?:auto|scroll)/
const IS_POSITIONED = /position:\s*(?:relative|absolute|fixed|sticky)/

/** The rules in a file: what stands between two backticks, or between braces in a style sheet. */
function rulesOf(file: string, source: string): string[] {
  return file.endsWith('.css') ? source.match(/\{[^{}]*\}/g) ?? [] : source.match(/`(?:[^`$]|\$(?!\{)|\$\{(?:[^{}]|\{[^{}]*\})*\})*`/g) ?? []
}

/**
 * Radix puts a hidden `<select>` or `<input>` beside its controls, and texts for screen readers are hidden in the
 * same way: placed absolutely. Without a position of its own, a scroll area does not hold them. They then make the
 * whole page higher, which gets a second scrollbar.
 */
it('every scroll area holds what is placed absolutely inside it', () => {
  const open = Object.entries(sources)
    .filter(([file]) => !file.includes('__tests__'))
    .flatMap(([file, source]) => rulesOf(file, source)
      .filter(rule => SCROLLS.test(rule) && !IS_POSITIONED.test(rule))
      .map(rule => `${file}: ${rule.replace(/\s+/g, ' ').slice(0, 90)}`))

  expect(open).toEqual([])
})
