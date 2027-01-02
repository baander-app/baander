import { describe, expect, it } from 'vitest'
import { marksAsText } from '../marks-as-text'

describe('marks as text', () => {
  it('has the title and, in their order, each mark with its place, its passage and its note', () => {
    expect(marksAsText('Sample Weekly, December 17, 2026', [
      { kind: 'bookmark', place: 'Page 2', text: null, note: null },
      { kind: 'highlight', place: 'Page 4', text: 'The harbour library\nopens again', note: 'Ask Ghita Nørby' },
      { kind: 'bookmark', place: 'Page 9', text: null, note: 'A recipe' },
      { kind: 'highlight', place: 'Page 9', text: 'two eggs', note: null },
    ])).toBe([
      'Sample Weekly, December 17, 2026',
      'Page 2, bookmark',
      'Page 4\n“The harbour library\nopens again”\nNote: Ask Ghita Nørby',
      'Page 9, bookmark\nNote: A recipe',
      'Page 9\n“two eggs”',
    ].join('\n\n'))
  })
})
