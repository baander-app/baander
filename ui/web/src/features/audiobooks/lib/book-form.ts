import type { AdministeredAudiobook, BookCorrection } from '../api/types'

/** What an administrator can correct, as the fields of the form hold it: one name on each line. */
export interface BookFields {
  title: string
  subtitle: string
  authors: string
  narrators: string
  series: string
  seriesPlace: string
  year: string
  publisher: string
  description: string
}

export type BookFieldProblems = Partial<Record<keyof BookFields, string>>

type CorrectableBook = Pick<AdministeredAudiobook, keyof BookFields>

export function bookFields(book: CorrectableBook): BookFields {
  return {
    title: book.title,
    subtitle: book.subtitle ?? '',
    authors: book.authors.join('\n'),
    narrators: book.narrators.join('\n'),
    series: book.series ?? '',
    seriesPlace: book.seriesPlace ?? '',
    year: book.year === null ? '' : String(book.year),
    publisher: book.publisher ?? '',
    description: book.description ?? '',
  }
}

export function bookFieldProblems({ title, series, seriesPlace, year }: BookFields): BookFieldProblems {
  return {
    ...(title.trim() === '' ? { title: 'A book needs a title.' } : {}),
    ...(series.trim() === '' && seriesPlace.trim() !== '' ? { seriesPlace: 'A place needs a series.' } : {}),
    ...(/^(?:[1-9]\d{3})?$/.test(year.trim()) ? {} : { year: 'Write the year in four digits.' }),
  }
}

function names(lines: string): string[] {
  return lines.split('\n').map(name => name.trim()).filter(name => name !== '')
}

/** The fields that differ from what is stored. An emptied one is sent as null or as an empty list. */
export function changedBookFields(stored: CorrectableBook, fields: BookFields): BookCorrection {
  const before = bookFields(stored)
  const changed = (field: keyof BookFields) => fields[field].trim() !== before[field].trim()
  const text = (field: keyof BookFields) => fields[field].trim() || null
  const texts = (['subtitle', 'series', 'publisher', 'description'] as const).filter(changed)

  return {
    ...(changed('title') ? { title: fields.title.trim() } : {}),
    ...Object.fromEntries(texts.map(field => [field, text(field)])),
    ...(changed('authors') ? { authors: names(fields.authors) } : {}),
    ...(changed('narrators') ? { narrators: names(fields.narrators) } : {}),
    // Without its series a place means nothing, and the server drops it.
    ...(changed('seriesPlace') && text('series') !== null ? { seriesPlace: text('seriesPlace') } : {}),
    ...(changed('year') ? { year: fields.year.trim() === '' ? null : Number(fields.year) } : {}),
  }
}
