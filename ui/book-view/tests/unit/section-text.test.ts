import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { SectionText } from '../../src/section-text.ts'
import { parse, sectionOf } from './documents.ts'

interface Case {
  readonly name: string
  readonly xhtml: string
  readonly text: string
}

const cases = JSON.parse(
  readFileSync(`${import.meta.dirname}/../../../../tests/Fixtures/Books/character-count.json`, 'utf8'),
) as Case[]

const textOf = (body: string) => new SectionText(sectionOf(body).body)

describe('the characters that the server counts too', () => {
  it.each(cases)('$name', ({ xhtml, text }) => {
    const counted = new SectionText(parse(xhtml).body)

    expect(counted.slice(0, counted.length)).toBe(text)
    expect(counted.length).toBe([...text].length)
  })

  it.each(cases)('leads from each character to its node and back: $name', ({ xhtml, text }) => {
    const counted = new SectionText(parse(xhtml).body)
    ;[...text].forEach((character, index) => {
      const leaf = counted.leafOf(index)
      if (!leaf) throw new Error(`No node holds character ${index}`)
      const range = counted.rangeIn(leaf, index, index + 1)
      const isPicture = leaf.node.nodeType === Node.ELEMENT_NODE

      expect(counted.characterAt(range.startContainer, range.startOffset)).toBe(index)
      if (!isPicture) expect(range.toString().replace(/[\t\n\f\r ]+/g, ' ')).toBe(character)
    })
  })
})

describe('the places of a section', () => {
  it('finds an element at its first character that is no space, as the server does', () => {
    const section = sectionOf('<p>One </p><p id="two"> <b id="three"> Two</b></p><p id="end"/>')
    const text = new SectionText(section.body)
    const placeOf = (id: string) => text.placeOf(section.getElementById(id) as Element)

    expect(text.slice(0, text.length)).toBe('One Two')
    expect(placeOf('two')).toBe(4)
    expect(placeOf('three')).toBe(4)
    expect(placeOf('end')).toBe(6)
  })

  it('ends an element behind its last character', () => {
    const section = sectionOf('<p>One</p><aside id="note"><p>Two</p> <p>Three</p></aside><p>Four</p>')
    const text = new SectionText(section.body)
    const note = section.getElementById('note') as Element

    expect(text.slice(text.placeOf(note), text.endOf(note))).toBe('Two Three')
  })

  it('takes a point between elements for the text behind it', () => {
    const section = sectionOf('<p>One</p><p>Two</p>')
    const text = new SectionText(section.body)

    expect(text.characterAt(section.body, 1)).toBe(3)
    expect(text.characterAt(section.body, 2)).toBe(6)
  })
})

describe('a passage as one reads it', () => {
  it('begins a line for each paragraph and break, also where the source has no space between them', () => {
    expect(textOf('<h1>One</h1><p>Two <i>three</i><br/>four</p>\n<p>five</p>').passage(0, 100))
      .toBe('One\nTwo three\nfour\nfive')
  })

  it('leaves pictures and the readings of ruby out', () => {
    expect(textOf('<p><ruby>雪<rt>ゆき</rt></ruby>が<img alt="!"/>降る</p>').passage(0, 100)).toBe('雪が降る')
  })

  it('counts characters beyond the first plane as one', () => {
    const text = textOf('<p>🔥 og 😀 er tegn</p>')

    expect(text.slice(2, 4)).toBe('og')
    expect(text.passage(5, 9)).toBe('😀 er')
  })
})

describe('a page as it is read aloud', () => {
  it('has a line for each paragraph and says what pictures show', () => {
    const text = textOf(
      '<h1>Sneen</h1><p>Se <img alt="en stjerne"/>.</p><figure><img alt="Huset"/></figure><img alt=""/>'
      + '<p><svg xmlns="http://www.w3.org/2000/svg"><title>Et kort</title><text>x</text></svg></p>'
      + '<p>Så er <math xmlns="http://www.w3.org/1998/Math/MathML"><mi>a</mi><mo>=</mo><mn>1</mn></math></p>',
    )

    expect(text.spoken(0, text.length)).toBe('Sneen\nSe en stjerne.\nHuset\nEt kort\nSå er a=1')
    expect(text.spoken(2, 10)).toBe('een\nSe en stjerne.')
  })
})
