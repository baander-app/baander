import { expect, it } from 'vitest'
import { placeBar } from '../place-bar'

const STAGE = { width: 390, height: 844 }
const BAR = { width: 280, height: 50 }
const words = (left: number, top: number, height = 20) => ({ left, top, width: 60, height })

it('stands above the words, in their middle', () => {
  expect(placeBar(words(160, 400), BAR, STAGE)).toEqual({ x: 50, y: 338 })
})

it('stays inside of the stage at both sides', () => {
  expect(placeBar(words(0, 400), BAR, STAGE).x).toBe(8)
  expect(placeBar(words(330, 400), BAR, STAGE).x).toBe(102)
})

it('goes below the words where the upper bar of the reader has the room above them', () => {
  expect(placeBar(words(160, 80), BAR, STAGE).y).toBe(124)
})

it('lies over words that fill the stage', () => {
  expect(placeBar(words(160, 20, 800), BAR, STAGE).y).toBe(64)
})
