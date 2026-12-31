import type { Book, BookCorrection } from '../api/types'

/** What an administrator can correct, as the fields of the form hold it: one author on each line. */
export interface BookFields {
  title: string
  authors: string
  series: string
  seriesNumber: string
}

export type BookFieldProblems = Partial<Record<keyof BookFields, string>>

type CorrectableBook = Pick<Book, keyof BookFields>

export function bookFields({ title, authors, series, seriesNumber }: CorrectableBook): BookFields {
  return { title, authors: authors.join('\n'), series: series ?? '', seriesNumber: seriesNumber ?? '' }
}

export function bookFieldProblems({ title, series, seriesNumber }: BookFields): BookFieldProblems {
  return {
    ...(title.trim() === '' && { title: 'A book needs a title.' }),
    ...(series.trim() === '' && seriesNumber.trim() !== '' && { seriesNumber: 'A number needs a series.' }),
  }
}

/** The fields that differ from what is stored. An emptied one is sent as null or as an empty list. */
export function changedBookFields(stored: CorrectableBook, fields: BookFields): BookCorrection {
  const before = bookFields(stored)
  const changed = (field: keyof BookFields) => fields[field].trim() !== before[field].trim()
  const series = fields.series.trim() || null

  return {
    ...(changed('title') && { title: fields.title.trim() }),
    ...(changed('authors') && { authors: fields.authors.split('\n').map(name => name.trim()).filter(name => name !== '') }),
    ...(changed('series') && { series }),
    // Without its series a number means nothing, and the server drops it.
    ...(changed('seriesNumber') && series !== null && { seriesNumber: fields.seriesNumber.trim() || null }),
  }
}
