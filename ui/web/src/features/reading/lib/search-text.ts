import { issueCountText } from './issue-state'

/** The longest query the server takes. */
export const MAX_QUERY_LENGTH = 200

/** How many pages were found, and how many of them are shown when there are more. */
export function foundPagesText(total: number, shown: number, issues?: number): string {
  if (total > shown) return `The best ${shown} of ${total} pages. Add a word to find fewer.`
  const pages = `${total} ${total === 1 ? 'page' : 'pages'}`

  return issues === undefined ? pages : `${pages} in ${issueCountText(issues)}`
}
