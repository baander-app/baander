import { expect, it } from 'vitest'
import { noteParts } from '../notes'

const addresses = (notes: string) => noteParts(notes).flatMap(({ address }) => address ?? [])

it('keeps every sign of the notes', () => {
  const notes = 'A map: https://baander.app/map?day=1&view=all.\n\n<b>Bold</b> (see https://baander.app/letters), https://baander.app'

  expect(noteParts(notes).map(({ text }) => text).join('')).toBe(notes)
  expect(addresses(notes)).toEqual(['https://baander.app/map?day=1&view=all', 'https://baander.app/letters', 'https://baander.app'])
})

it('makes a link of a web address only', () => {
  expect(addresses('javascript:alert(1) data:text/html,x ftp://baander.app mail@baander.app https:// www.baander.app')).toEqual([])
  expect(addresses('"https://baander.app/x"onclick="alert(1)"')).toEqual(['https://baander.app/x'])
})

it('is one text without an address', () => {
  expect(noteParts('Two neighbours walk.')).toEqual([{ text: 'Two neighbours walk.' }])
  expect(noteParts('')).toEqual([])
})
