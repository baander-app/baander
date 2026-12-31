import { describe, expect, it } from 'vitest'
import { SectionText } from '../../src/section-text.ts'
import { SectionWords, type Word } from '../../src/words.ts'
import { sectionOf } from './documents.ts'

function wordsOf(body: string, language: string | null): string[] {
  const text = new SectionText(sectionOf(body).body)
  const words = new SectionWords(text, language)
  const found: string[] = []
  for (let word: Word | null = words.at(0); word; word = words.next(word)) found.push(text.slice(word.start, word.end))

  return found
}

describe('the words that are selected', () => {
  it('keeps punctuation with the word before it, and an opening bracket with the next', () => {
    expect(wordsOf('<p>Hun sagde: »Nej!« (igen), og gik – hjem.</p>', 'da'))
      .toEqual(['Hun', 'sagde:', '»Nej!«', '(igen),', 'og', 'gik', '–', 'hjem.'])
  })

  it('divides words that a dash joins without spaces', () => {
    expect(wordsOf('<p>sneen—og kulden</p>', 'da')).toEqual(['sneen—', 'og', 'kulden'])
  })

  it('joins a word whose first letter has a style of its own', () => {
    expect(wordsOf('<p><span class="initial">D</span>et var</p>', 'da')).toEqual(['Det', 'var'])
  })

  it('ends a word with its paragraph and at a line break', () => {
    expect(wordsOf('<p>One</p><p>two<br/>three</p>', 'en')).toEqual(['One', 'two', 'three'])
  })

  it('divides Japanese, which has no spaces', () => {
    const words = wordsOf('<p>雪が「降る」。</p>', 'ja')

    expect(words.join('')).toBe('雪が「降る」。')
    expect(words).toContain('「降る」。')
    expect(words[0]).toBe('雪')
  })

  it('counts characters and not code units', () => {
    const text = new SectionText(sectionOf('<p>🔥 brænder</p>').body)
    const words = new SectionWords(text, 'da')

    expect(words.at(3)).toEqual({ start: 2, end: 9 })
    expect(words.previous({ start: 2, end: 9 })).toEqual({ start: 0, end: 1 })
  })

  it('leads past what has no words, such as a picture', () => {
    const text = new SectionText(sectionOf('<p>One</p><p><img alt=""/></p><p>two</p>').body)
    const words = new SectionWords(text, 'en')

    expect(words.at(3)).toBeNull()
    expect(words.from(3)).toEqual({ start: 4, end: 7 })
    expect(words.upTo(3)).toEqual({ start: 0, end: 3 })
  })

  it('takes a language that is none for an unknown one', () => {
    expect(wordsOf('<p>One two</p>', 'not a language')).toEqual(['One', 'two'])
  })
})
