import { describe, expect, it } from 'vitest'
import { SectionLinks } from '../../src/links.ts'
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
