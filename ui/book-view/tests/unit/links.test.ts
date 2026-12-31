import { describe, expect, it } from 'vitest'
import { noteAt, SectionLinks } from '../../src/links.ts'
import { SectionText } from '../../src/section-text.ts'
import { sectionOf } from './documents.ts'

function linkIn(body: string) {
  const document = sectionOf(body)
  const links = new SectionLinks(document, 2)

  return { link: links.holding(document.querySelector('a')), element: document.querySelector('a') }
}

describe('the links of a section', () => {
  it.each([
    ['7.xhtml#t3', { section: 7, element: 't3' }],
    ['7.xhtml', { section: 7, element: null }],
    ['#n1', { section: 2, element: 'n1' }],
    ['#sn%C3%B8', { section: 2, element: 'snø' }],
    ['#50%', { section: 2, element: '50%' }],
  ])('reads %s', (address, to) => {
    expect(linkIn(`<p><a href="${address}">x</a></p>`).link?.to).toEqual(to)
  })

  it('leads the browser nowhere when it follows a link itself', () => {
    const { element } = linkIn('<p><a href="7.xhtml#t3">x</a></p>')

    expect(element?.getAttribute('href')).toMatch(/^#baander-link-\d+$/)
  })

  it('makes a link out of the book one that can be pressed', () => {
    const { link, element } = linkIn('<p><a data-outside="https://books.baander.app/?a=1&amp;b=2">x</a></p>')

    expect(link?.to).toEqual({ address: 'https://books.baander.app/?a=1&b=2' })
    expect(element?.hasAttribute('href')).toBe(true)
  })

  it('makes no link of an address that a browser would run', () => {
    expect(linkIn('<p><a data-outside="javascript:alert(1)">x</a></p>').link).toBeNull()
    expect(linkIn('<p><a href="javascript:alert(1)">x</a></p>').link).toBeNull()
  })

  it('leaves an anchor without an address alone', () => {
    expect(linkIn('<p><a id="here">x</a></p>').link).toBeNull()
  })

  it.each([
    ['role="doc-noteref"', true],
    ['epub:type="noteref"', true],
    ['epub:type="annoref noteref"', true],
    ['role="doc-backlink"', false],
    ['', false],
  ])('knows a note by %s', (attribute, isNote) => {
    expect(linkIn(`<p><a href="#n1" ${attribute}>1</a></p>`).link?.isNote).toBe(isNote)
  })
})

describe('what a note says', () => {
  const noteIn = (body: string) => {
    const document = sectionOf(body)

    return noteAt(document.getElementById('n1') as Element, new SectionText(document.body))
      .map(paragraph => paragraph.map(({ text }) => text).join(''))
  }

  it('has its paragraphs, without the link back', () => {
    expect(noteIn('<p>Before</p><aside id="n1"><p><a role="doc-backlink" href="#r1">1</a> See <i>Snow</i>.</p><p>Twice.</p></aside>'))
      .toEqual(['See Snow.', 'Twice.'])
  })

  it('takes the paragraph around an empty anchor', () => {
    expect(noteIn('<p><a id="n1"/>1. The first note.</p><p>2. Another.</p>')).toEqual(['1. The first note.'])
  })

  it('takes the text beside a term', () => {
    expect(noteIn('<dl><dt id="n1">1</dt><dd>The first note.</dd></dl>')).toEqual(['The first note.'])
  })

  it('says what a picture shows', () => {
    expect(noteIn('<p id="n1">Like <img src="r/1.png" alt="a star"/> above</p>')).toEqual(['Like a star above'])
  })

  it('keeps bold, italic and raised words', () => {
    const document = sectionOf('<p id="n1">E<sup>2</sup> <b>is</b> <em>so</em></p>')

    expect(noteAt(document.getElementById('n1') as Element, new SectionText(document.body))).toEqual([[
      { text: 'E', bold: false, italic: false, raised: false },
      { text: '2', bold: false, italic: false, raised: true },
      { text: ' ', bold: false, italic: false, raised: false },
      { text: 'is', bold: true, italic: false, raised: false },
      { text: ' ', bold: false, italic: false, raised: false },
      { text: 'so', bold: false, italic: true, raised: false },
    ]])
  })
})
