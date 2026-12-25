/**
 * How long ago a moment was. The one helper for every "ago" label in the app.
 * - < 1 hour: "Xm ago"
 * - < 24 hours: "Xh ago"
 * - < 7 days: "Xd ago"
 * - Otherwise: formatted date (e.g. "May 3, 2026")
 */
export function formatRelativeTime(dateInput: string | number | Date): string {
  const date = new Date(dateInput)
  const now = new Date()
  const diffMs = now.getTime() - date.getTime()

  if (diffMs < 0) return 'just now'

  const seconds = Math.floor(diffMs / 1000)
  const minutes = Math.floor(seconds / 60)
  const hours = Math.floor(minutes / 60)
  const days = Math.floor(hours / 24)

  if (minutes < 1) return 'just now'
  if (hours < 1) return `${minutes}m ago`
  if (days < 1) return `${hours}h ago`
  if (days < 7) return `${days}d ago`

  return date.toLocaleDateString(undefined, {
    month: 'short',
    day: 'numeric',
    year: date.getFullYear() !== now.getFullYear() ? 'numeric' : undefined,
  })
}

/** The day of a moment, where a time of day would say too much: "today", "yesterday", "5d ago" or, after 30 days, the date. */
export function formatRelativeDay(dateInput: string | number | Date): string {
  const date = new Date(dateInput)
  const days = Math.floor((Date.now() - date.getTime()) / 86_400_000)
  if (days < 1) return 'today'
  if (days === 1) return 'yesterday'
  if (days < 30) return `${days}d ago`
  return formatDay(date)
}

/** The date alone, e.g. "May 3, 2026". */
export function formatDay(dateInput: string | number | Date): string {
  return new Date(dateInput).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' })
}

/**
 * Determine which time-period group an activity entry belongs to.
 * Returns: "Today" | "Yesterday" | "This Week" | "This Month" | "Older"
 */
export function getTimePeriodLabel(dateInput: string | Date): TimePeriod {
  const date = typeof dateInput === 'string' ? new Date(dateInput) : dateInput
  const now = new Date()

  const today = new Date(now.getFullYear(), now.getMonth(), now.getDate())
  const yesterday = new Date(today.getTime() - 86400000)
  const weekStart = new Date(today.getTime() - today.getDay() * 86400000)
  const monthStart = new Date(now.getFullYear(), now.getMonth(), 1)

  const entryDay = new Date(date.getFullYear(), date.getMonth(), date.getDate())

  if (entryDay.getTime() >= today.getTime()) return 'Today'
  if (entryDay.getTime() >= yesterday.getTime()) return 'Yesterday'
  if (entryDay.getTime() >= weekStart.getTime()) return 'This Week'
  if (entryDay.getTime() >= monthStart.getTime()) return 'This Month'
  return 'Older'
}

/** Ordered period labels for consistent group ordering. */
export const PERIOD_ORDER = ['Today', 'Yesterday', 'This Week', 'This Month', 'Older'] as const
export type TimePeriod = (typeof PERIOD_ORDER)[number]
