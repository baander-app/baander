import { describe, expect, it } from 'vitest'
import { SectionLinks } from '../../src/links.ts'
import { looksLikeNote, noteAt, noteNumber, wayBack, type NoteSection } from '../../src/notes.ts'
import { SectionText } from '../../src/section-text.ts'
import { sectionOf } from './documents.ts'

function section(number: number, body: string): NoteSection & { readonly document: Document } {
  const document = sectionOf(body)

  return {
    number,
    document,
    text: new SectionText(document.body),
    links: new SectionLinks(document, number),
    elementNamed: id => document.getElementById(id),
  }
}

/** What a press on a link opens: the words of a note, or null for a jump. */
function opened(from: ReturnType<typeof section>, link: string, others: readonly ReturnType<typeof section>[] = []): string[] | null {
  const pressed = from.links.holding(from.document.querySelector(link))!
  if (!looksLikeNote(pressed, from) || !('section' in pressed.to)) return null
  const { to } = pressed
  const target = [from, ...others].find(({ number }) => number === to.section)!
  const element = target.elementNamed(to.element!)!
  const back = wayBack(pressed, from, element, target)

  return back && noteAt(element, target.text, back).map(paragraph => paragraph.map(({ text }) => text).join(''))
}

const FILLING = 'The road went north along the water, and nobody had cleared it since the first snow. '.repeat(4)

describe('a note that the book does not mark', () => {
  /** An anchor before the number in brackets, and one before the label of the note, as in books of Project Gutenberg. */
  const gutenberg = section(2, `
    <p>${FILLING}The lamp was lit.<a id="FNanchor_2_2"/><a href="#Footnote_2_2" class="fnanchor">[2]</a> Nobody saw it.</p>
    <p>${FILLING}</p>
    <div class="footnote"><p><a id="Footnote_2_2"/><a href="#FNanchor_2_2"><span class="label">[2]</span></a> The <i>lamp</i> is gone.</p></div>`)

  it('opens in the place of a jump, without its label', () => {
    expect(opened(gutenberg, '.fnanchor')).toEqual(['The lamp is gone.'])
    expect(noteNumber('[2]')).toBe('2')
    expect(noteNumber('*')).toBe('*')
  })

  it('leads back from its own label by a jump', () => {
    expect(opened(gutenberg, '.footnote a[href]')).toBeNull()
  })

  it('opens from another section, where its way back stands at its end, as in books of Standard Ebooks', () => {
    const chapter = section(4, `<p>${FILLING}The keeper<a href="9.xhtml#note-3" id="noteref-3"><sup>3</sup></a> wrote.</p>`)
    const endnotes = section(9, `<ol><li id="note-2"><p>Another.</p></li><li id="note-3"><p>Ove Sprogøe. <a href="4.xhtml#noteref-3">↩</a></p></li></ol>`)

    expect(opened(chapter, 'a', [endnotes])).toEqual(['Ove Sprogøe.'])
  })

  it.each([
    ['a raised number', '<sup><a id="r" href="#n">7</a></sup>'],
    ['brackets around the link', '[<a id="r" href="#n">7</a>]'],
    ['a star', '<a id="r" href="#n">*</a>'],
    ['a dagger', '<a id="r" href="#n">†</a>'],
    ['a letter in brackets', '<a id="r" href="#n">[A]</a>'],
  ])('is known by %s', (_, number) => {
    const page = section(2, `<p>The harbour ${number} was dark.</p><p id="n"><a href="#r">7</a> In winter.</p>`)

    expect(opened(page, '#r')).toEqual(['In winter.'])
  })

  it.each([
    ['a number in the line', '<p>See page <a id="r" href="#n">7</a>.</p><p id="n"><a href="#r">7</a> In winter.</p>'],
    ['a word', '<p>See <sup><a id="r" href="#n">there</a></sup>.</p><p id="n"><a href="#r">7</a> In winter.</p>'],
    ['a target without a way back', '<p>The harbour <sup><a id="r" href="#n">7</a></sup></p><p id="n">In winter.</p>'],
    ['a way back to somewhere else', `<p>The harbour <sup><a id="r" href="#n">7</a></sup></p><p>${FILLING}</p><p id="top">Top</p><p id="n"><a href="#top">Top</a> In winter.</p>`],
    ['a target in the middle of a paragraph', `<p>The harbour <sup><a id="r" href="#n">7</a></sup></p><p>${FILLING}<a id="n" href="#r">7</a></p>`],
    ['a whole chapter', `<p>The harbour <sup><a id="r" href="#n">7</a></sup></p><div id="n"><a href="#r">7</a>${`<p>${FILLING}</p>`.repeat(12)}</div>`],
  ])('is not %s', (_, body) => {
    expect(opened(section(2, body), '#r')).toBeNull()
  })

  it('is no chapter of a table of contents, whose heading leads back to it', () => {
    const chapters = '<h2 id="c1"><a href="#r1">The Road North</a></h2><p>It snowed.</p>'
    const lists = [
      `<nav><ol><li>The Road North <a id="r1" href="#c1">[1]</a></li></ol></nav>${chapters}`,
      `<p>The Road North <a id="r1" href="#c1">[1]</a></p>${chapters}`,
      `<p><a id="r1" href="#c1">[1]</a> <a href="#c2">[2]</a></p><p id="c1"><a href="#r1">Contents</a></p>`,
    ]
    for (const body of lists) expect(opened(section(2, body), '#r1')).toBeNull()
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
