import type { ShowDetail, Subscriptions } from '../api/types'

export function canSubscribe({ maySubscribe, libraries }: Subscriptions): boolean {
  return maySubscribe && libraries.length > 0
}

/** The member who subscribed can end that, and so can every administrator. A show from a folder has no subscription. */
export function canEndSubscription({ feed }: Pick<ShowDetail, 'feed'>, isAdmin: boolean): boolean {
  return feed !== null && (feed.isOwn || isAdmin)
}
