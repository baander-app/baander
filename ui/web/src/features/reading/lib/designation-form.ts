import type { IssueCorrection } from '../api/hooks'
import type { IssueDesignation } from '../api/types'

export type DesignationFields = Record<keyof IssueDesignation, string>
export type FieldProblems = Partial<Record<keyof IssueDesignation, string>>

const DATE = /^\d{4}-(?:0[1-9]|1[0-2])(?:-(?:0[1-9]|[12]\d|3[01]))?$/
const WHOLE_NUMBER = /^\d+$/

export function designationFields({ date, week, number, year, name }: IssueDesignation): DesignationFields {
  const text = (value: number | null) => value === null ? '' : String(value)

  return { date: date ?? '', week: text(week), number: text(number), year: text(year), name: name ?? '' }
}

export function fieldProblems({ date, week, number, year }: DesignationFields): FieldProblems {
  const whole = (value: string) => value === '' || WHOLE_NUMBER.test(value)

  return {
    ...(date === '' || DATE.test(date) ? {} : { date: 'Write the day as 2026-12-17, or the month as 2026-12.' }),
    ...(week === '' || (whole(week) && Number(week) >= 1 && Number(week) <= 53) ? {} : { week: 'A week is a number from 1 to 53.' }),
    ...(whole(number) ? {} : { number: 'Write the number in digits.' }),
    ...(year === '' || /^\d{4}$/.test(year) ? {} : { year: 'Write the year in four digits.' }),
  }
}

/** The fields that differ from what is stored; an emptied one is sent as null. */
export function changedDesignation(stored: IssueDesignation, fields: DesignationFields): IssueCorrection {
  const before = designationFields(stored)
  const number = (value: string) => value === '' ? null : Number(value)
  const name = fields.name.trim()

  return {
    ...(fields.date === before.date ? {} : { date: fields.date || null }),
    ...(fields.week === before.week ? {} : { week: number(fields.week) }),
    ...(fields.number === before.number ? {} : { number: number(fields.number) }),
    ...(fields.year === before.year ? {} : { year: number(fields.year) }),
    ...(name === before.name ? {} : { name: name || null }),
  }
}
