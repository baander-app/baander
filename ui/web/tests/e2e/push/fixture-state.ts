const CREATED_AT = new Date(Date.now() - 2 * 60 * 60 * 1_000).toISOString()

const member = { emailVerifiedAt: '2026-12-01T12:00:00Z', totpEnabled: false, hasPassword: true, pendingEmail: null, guest: false }

export const FIXTURE_ACCOUNTS = [
  { ...member, publicId: 'ghita', email: 'ghita@baander.app', name: 'Ghita Nørby', roles: ['ROLE_USER'] },
  { ...member, publicId: 'ove', email: 'ove@baander.app', name: 'Ove Sprogøe', roles: ['ROLE_USER', 'ROLE_ADMIN'] },
]

const notification = {
  parameters: null,
  party: null,
  podcast: null as { show: string; episode: string | null } | null,
  isRead: false,
  createdAt: CREATED_AT,
}

export const EPISODE_MESSAGE = {
  ...notification,
  publicId: 'sampleMessage00000001',
  category: 'podcasts',
  eventType: 'podcast.new_episodes',
  title: 'Tea with Ghita Nørby',
  body: 'The old pier',
  podcast: { show: 'samplePodcast00000001', episode: 'sampleEpisode00000001' },
}

export const SCAN_MESSAGE = {
  ...notification,
  publicId: 'sampleMessage00000002',
  category: 'background_jobs',
  eventType: 'library.scan_completed',
  title: 'Library scan completed',
  body: 'Scan completed: 1204 files discovered, 1198 processed. A library of books takes EPUB files alone, so 6 PDF files were left out.',
}

const CATEGORIES = ['security', 'background_jobs', 'media_changes', 'admin_operations', 'party', 'podcasts']
const CHANNELS = ['in_app', 'email', 'push', 'webhook']

function isOffered(category: string, channel: string): boolean {
  if (channel === 'webhook' || category === 'media_changes' || category === 'admin_operations') return false

  return category !== 'security' || channel !== 'in_app'
}

export interface FixtureState {
  /** In base64url, as the server answers it. Null while it sends no push messages. */
  publicKey: string | null
  /** The status with which the server refuses the next registrations, one for each. */
  refusals: number[]
  registrations: { account: string; endpoint: string }[]
  removals: string[]
  logouts: number
  choices: { category: string; channel: string; enabled: boolean; updatedAt: string | null; isOffered: boolean }[]
  notifications: (typeof notification & { publicId: string })[]
  /** What the service worker did with windows after a press. */
  windows: { action: 'focus' | 'open'; address: string }[]
  /** What the service worker asked the browser to show. */
  shown: { title: string; options: NotificationOptions }[]
}

export function initialState(): FixtureState {
  return {
    publicKey: Buffer.alloc(65, 4).toString('base64url'),
    refusals: [],
    registrations: [],
    removals: [],
    logouts: 0,
    choices: CATEGORIES.flatMap(category => CHANNELS.map(channel => ({
      category,
      channel,
      enabled: channel === 'in_app' || (channel === 'push' && ['party', 'podcasts'].includes(category)),
      updatedAt: null,
      isOffered: isOffered(category, channel),
    }))),
    notifications: [structuredClone(EPISODE_MESSAGE), structuredClone(SCAN_MESSAGE)],
    windows: [],
    shown: [],
  }
}
