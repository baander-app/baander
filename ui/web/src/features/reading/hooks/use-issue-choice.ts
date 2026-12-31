import { useSearchParams } from 'react-router-dom'
import type { IssueListParams } from '../query-keys'

const NEWEST = 'date_desc'
const OLDEST = 'date_asc'

export const ISSUE_ORDERS = [
  { value: NEWEST, label: 'Newest first' },
  { value: OLDEST, label: 'Oldest first' },
]

/** Which issues of a title are shown and in which order. Both stand in the address, so that Back returns to them. */
export function useIssueChoice() {
  const [params, setParams] = useSearchParams()
  const order = params.get('sort') === OLDEST ? OLDEST : NEWEST
  const unreadOnly = params.get('unread') === 'true'
  const asked: Pick<IssueListParams, 'sort' | 'unread'> = {
    ...(order === OLDEST && { sort: order }),
    ...(unreadOnly && { unread: true }),
  }

  /** Another list begins at its first page. */
  function choose(name: 'sort' | 'unread', value: string | null) {
    const next = new URLSearchParams(params)
    next.delete('page')
    if (value === null) next.delete(name)
    else next.set(name, value)
    setParams(next)
  }

  return {
    order,
    unreadOnly,
    /** The choice as the server takes it, which needs no word for what it does anyway. */
    asked,
    chooseOrder: (value: string) => choose('sort', value === OLDEST ? OLDEST : null),
    showUnreadOnly: (unread: boolean) => choose('unread', unread ? 'true' : null),
  }
}
