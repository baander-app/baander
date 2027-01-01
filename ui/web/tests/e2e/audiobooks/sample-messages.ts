import type { Page } from '@playwright/test'
import { EPISODE, SHOW } from './sample-podcasts'

/** Two hours old at every run: a message that is 30 days old shows a date. */
const CREATED_AT = new Date(Date.now() - 2 * 60 * 60 * 1_000).toISOString()

const message = {
  category: 'podcasts',
  eventType: 'podcast.new_episodes',
  parameters: null,
  party: null,
  podcast: null,
  isRead: false,
  createdAt: CREATED_AT,
}

export const MESSAGES = {
  episode: {
    ...message,
    publicId: 'sampleMessage00000001',
    title: 'Harbour Talk with everybody who ever had a boat, a dog or an opinion about either of them',
    body: 'The old pier and everybody who ever walked on it, in the order in which they came, with what they said and what they had for lunch',
    podcast: { show: SHOW, episode: EPISODE },
  },
  /** Its show is gone. */
  several: {
    ...message,
    publicId: 'sampleMessage00000002',
    title: 'Tea with Ghita Nørby',
    body: '3 new episodes, the newest: Ove Sprogøe',
    podcast: { show: 'samplePodcast00000009', episode: null },
  },
  scan: {
    ...message,
    publicId: 'sampleMessage00000003',
    category: 'background_jobs',
    eventType: 'library.scan_completed',
    title: 'Library scan completed',
    body: 'Scan completed: 1204 files discovered, 1198 processed. A library of books takes EPUB files alone, so 6 PDF files were left out.',
    isRead: true,
  },
  invitation: {
    ...message,
    publicId: 'sampleMessage00000004',
    category: 'party',
    eventType: 'party.invited',
    title: 'Party invitation',
    body: 'Ove Sprogøe invited you to their jam.',
    party: 'sampleParty0000000001',
    isRead: true,
  },
}

/** Answers the routes of the messages, and notes which one was marked as read. */
export async function serveSampleMessages(page: Page): Promise<string[]> {
  let messages = Object.values(MESSAGES)
  const read: string[] = []
  await page.route(url => url.pathname.startsWith('/api/notifications/'), async (route) => {
    const path = new URL(route.request().url()).pathname
    const [, marked] = /^\/api\/notifications\/([^/]+)\/read$/.exec(path) ?? []
    if (marked !== undefined) {
      read.push(marked)
      messages = messages.map(one => one.publicId === marked ? { ...one, isRead: true } : one)
      return route.fulfill({ status: 204 })
    }
    if (path.endsWith('/unread-count')) {
      return route.fulfill({ json: { data: { count: messages.filter(({ isRead }) => !isRead).length } } })
    }

    return route.fulfill({ json: { data: messages, nextCursor: null } })
  })

  return read
}
