import type { AdministeredEpisode, AdministeredShow, EpisodeCorrection, ShowCorrection } from '../api/types'

export type ShowFields = Record<'title' | 'author' | 'description', string>
export type EpisodeFields = Record<'title' | 'date' | 'season' | 'number' | 'description', string>
export type FieldProblems<T> = Partial<Record<keyof T, string>>

const NO_TITLE = 'A title cannot be empty.'
/** The highest season and number that the server takes. */
const HIGHEST = 99_999

export function showFields({ title, author, description }: AdministeredShow): ShowFields {
  return { title, author: author ?? '', description: description ?? '' }
}

export function showFieldProblems({ title }: ShowFields): FieldProblems<ShowFields> {
  return title.trim() === '' ? { title: NO_TITLE } : {}
}

/** The fields that differ from what is stored. An emptied one is sent as null. */
export function changedShowFields(stored: AdministeredShow, fields: ShowFields): ShowCorrection {
  const before = showFields(stored)
  const changed = (field: keyof ShowFields) => fields[field].trim() !== before[field].trim()

  return {
    ...(changed('title') ? { title: fields.title.trim() } : {}),
    ...(changed('author') ? { author: fields.author.trim() || null } : {}),
    ...(changed('description') ? { description: fields.description.trim() || null } : {}),
  }
}

/** A date that only the time of the file tells is no fact to start from, so its field is empty. */
export function episodeFields({ title, publishedOn, dateSource, season, number, description }: AdministeredEpisode): EpisodeFields {
  return {
    title,
    date: dateSource === 'file' ? '' : publishedOn ?? '',
    season: season === null ? '' : String(season),
    number: number === null ? '' : String(number),
    description: description ?? '',
  }
}

export function episodeFieldProblems(stored: AdministeredEpisode, fields: EpisodeFields): FieldProblems<EpisodeFields> {
  const count = (value: string) => value.trim() === '' || (/^\d+$/.test(value.trim()) && Number(value) <= HIGHEST)
  const hint = 'Write it in digits.'

  return {
    ...(fields.title.trim() === '' ? { title: NO_TITLE } : {}),
    ...(fields.date === '' && episodeFields(stored).date !== '' ? { date: 'A date cannot be empty.' } : {}),
    ...(count(fields.season) ? {} : { season: hint }),
    ...(count(fields.number) ? {} : { number: hint }),
  }
}

/** The fields that differ from what is stored. An emptied one is sent as null. */
export function changedEpisodeFields(stored: AdministeredEpisode, fields: EpisodeFields): EpisodeCorrection {
  const before = episodeFields(stored)
  const changed = (field: keyof EpisodeFields) => fields[field].trim() !== before[field].trim()
  const count = (value: string) => value.trim() === '' ? null : Number(value)

  return {
    ...(changed('title') ? { title: fields.title.trim() } : {}),
    ...(changed('date') ? { date: fields.date } : {}),
    ...(changed('season') ? { season: count(fields.season) } : {}),
    ...(changed('number') ? { number: count(fields.number) } : {}),
    ...(changed('description') ? { description: fields.description.trim() || null } : {}),
  }
}
