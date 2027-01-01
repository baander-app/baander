import type { BroughtList, Feed } from '../api/types'

/** The server asks for ten podcasts a minute at most. */
const SECONDS_PER_PODCAST = 6

/** What went wrong when the server read a feed last. */
const FEED_FAILURES: Record<NonNullable<Feed['failure']>, string> = {
  no_address: 'This is no address.',
  needs_password: 'The address asks for a name and a password.',
  not_public: 'No public address was found under this name.',
  no_answer: 'Nothing answered at this address.',
  refused: 'The publisher refused. The address may hold a key that is no longer valid.',
  not_found: 'There is nothing at this address.',
  gone: 'The publisher took this podcast away.',
  too_large: 'What is at this address is too large for the list of a podcast.',
  no_podcast: 'There is no podcast at this address.',
}

/** A moment in the date format and the time zone of the browser. */
export function momentText(instant: string, locale?: string): string {
  return new Intl.DateTimeFormat(locale, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(instant))
}

/** When a feed was read, when it is read next and what is wrong with it, a sentence for each. */
export function feedFacts({ readAt, nextReadAt, failingSince, failure }: Feed, locale?: string): string[] {
  return [
    readAt === null ? 'Not read yet.' : `Read last on ${momentText(readAt, locale)}.`,
    nextReadAt === null ? 'Not read any more, unless somebody scans the library.' : `Read next on ${momentText(nextReadAt, locale)}.`,
    ...(failingSince === null ? [] : [`Fails since ${momentText(failingSince, locale)}.`]),
    ...(failure === null ? [] : [FEED_FAILURES[failure]]),
  ]
}

/** Since which day the feed of a show has not answered, with the year when that is another one. */
export function unansweredText(since: string, locale?: string): string {
  const day = new Date(since)
  const isThisYear = day.getFullYear() === new Date().getFullYear()
  const format = new Intl.DateTimeFormat(locale, {
    day: 'numeric',
    month: 'long',
    year: isThisYear ? undefined : 'numeric',
  })

  return `Not reached since ${format.format(day)}`
}

function podcastsText(count: number): string {
  return `${count} ${count === 1 ? 'podcast' : 'podcasts'}`
}

/** What becomes of a list of podcasts from another app. */
export function broughtListText({ found, known, added }: BroughtList): string {
  if (added === 1) return 'Bånder adds 1 podcast. You need not wait here.'
  if (added > 0) {
    const minutes = Math.ceil(added * SECONDS_PER_PODCAST / 60)
    return `Bånder adds ${podcastsText(added)}, which takes about ${minutes === 1 ? 'a minute' : `${minutes} minutes`}. You need not wait here.`
  }
  if (known < found) return 'No podcast of this list could be added.'

  return found === 1
    ? 'Your library has the podcast of this list already.'
    : `Your library has all ${podcastsText(found)} of this list already.`
}

export function waitingText(count: number): string {
  return `${podcastsText(count)} of your list ${count === 1 ? 'is' : 'are'} still to come.`
}

export function refusedText(count: number): string {
  return `${podcastsText(count)} of your list could not be added.`
}
