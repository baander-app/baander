import type { IssueSummary } from '../api/types'

export interface IssueYear {
  year: number | null
  issues: IssueSummary[]
}

/** The issues under their years, in the order the server lists them. It keeps those without a year together at one end. */
export function issuesByYear(issues: readonly IssueSummary[]): IssueYear[] {
  const years = new Map<number | null, IssueSummary[]>()
  for (const issue of issues) {
    const { year } = issue.designation
    years.set(year, [...years.get(year) ?? [], issue])
  }

  return [...years].map(([year, ofYear]) => ({ year, issues: ofYear }))
}
