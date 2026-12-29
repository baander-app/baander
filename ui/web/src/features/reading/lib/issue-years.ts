import type { IssueSummary } from '../api/types'

export interface IssueYear {
  year: number | null
  issues: IssueSummary[]
}

/** The issues under their years, in the order the server lists them; those without a year come last. */
export function issuesByYear(issues: readonly IssueSummary[]): IssueYear[] {
  const years = new Map<number | null, IssueSummary[]>()
  for (const issue of issues) {
    const { year } = issue.designation
    years.set(year, [...years.get(year) ?? [], issue])
  }
  const undated = years.get(null)
  years.delete(null)
  if (undated) years.set(null, undated)

  return [...years].map(([year, ofYear]) => ({ year, issues: ofYear }))
}
