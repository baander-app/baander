import { useSearchParams } from 'react-router-dom'
import type { IssueSummary } from '../api/types'
import type { IssueListParams } from '../query-keys'

const NEWEST = 'date_desc'
const OLDEST = 'date_asc'

export const ISSUE_ORDERS = [
  { value: NEWEST, label: 'Newest first' },
  { value: OLDEST, label: 'Oldest first' },
]

/**
 * Which issues of a title are shown and in which order. Both stand in the address, so that Back returns
 * to them, and an address without an order leaves it to the kind of the title: a comic begins with its
 * first issue, and everything else with the newest one.
 */
export function useIssueChoice(kind: IssueSummary['kind'] | undefined) {
  const [params, setParams] = useSearchParams()
  const usual = kind === 'comic' ? OLDEST : NEWEST
  const wanted = params.get('sort')
  const order = wanted === OLDEST || wanted === NEWEST ? wanted : usual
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
    chooseOrder: (value: string) => choose('sort', value === usual ? null : value),
    showUnreadOnly: (unread: boolean) => choose('unread', unread ? 'true' : null),
  }
}
