import type { Page, Route } from '@playwright/test'

export const SHOW = 'samplePodcast00000001'
export const EPISODE = 'sampleEpisode00000001'
/** Plays once the server has its file, which takes three looks. */
export const OLD_EPISODE = 'sampleEpisode-1'
/** Finds no room at the first request for its file. */
export const CROWDED_OUT = 'sampleEpisode-2'
/** Everything else that a member enters leads to no podcast. */
export const FEED = 'https://media.baander.app/harbour-talk.xml'

/** The list that the server writes of the member's subscriptions. */
export const SAVED_LIST = `<opml version="2.0"><body><outline type="rss" text="Harbour Talk" xmlUrl="${FEED}"/></body></opml>`

const LIBRARY = 'sampleLibrary00000002'
const MINUTE = 60_000
const EPISODES = 3_000
const PER_PAGE = 50
const NOT_BEGUN = { position: null, finishedAt: null, speed: null, updatedAt: null }

const NOTES = [
  'A map of the harbour: https://baander.app/harbour-map.',
  '<b>Two neighbours</b> walk along the old pier.',
  ...Array.from({ length: 40 }, (_, index) => `Line ${index + 1} of the notes.`),
].join('\n')

const pageOf = (data: unknown[]) => ({
  data,
  meta: { current_page: 1, last_page: 1, per_page: PER_PAGE, total: data.length },
})

function episode(number: number) {
  return {
    publicId: number === EPISODES ? EPISODE : `sampleEpisode-${number}`,
    title: number === EPISODES ? 'The old pier and everybody who ever walked on it, in the order in which they came' : `Walk ${number}`,
    show: { publicId: SHOW, title: 'Harbour Talk' },
    publishedOn: null,
    year: 2026,
    season: null,
    number,
    // The feed states no length for its first episodes, whose files are not here either.
    durationMs: number > 2 ? 60 * MINUTE : null,
    hasFile: number > 2,
    coverUrl: null,
    libraryPublicId: LIBRARY,
    listening: NOT_BEGUN,
  }
}

const show = {
  publicId: SHOW,
  title: 'Harbour Talk',
  author: 'Coast Radio',
  episodeCount: EPISODES,
  latestOn: null,
  latestYear: 2026,
  coverUrl: null,
  libraryPublicId: LIBRARY,
  description: null,
  feed: { isOwn: true, unansweredSince: null },
  corrected: [],
}

const SUBSCRIPTIONS = {
  maySubscribe: true,
  libraries: [{ publicId: LIBRARY, name: 'Family podcasts' }],
  subscriptions: [{
    show: SHOW,
    title: 'Harbour Talk',
    library: LIBRARY,
    address: FEED,
    readAt: null,
    nextReadAt: null,
    failingSince: null,
    failure: null,
  }],
}

const LIST_PATH = '/api/podcasts/subscriptions/list'
/** What the server has left of a list once it has read one. */
const LIST = {
  waiting: 32,
  refused: [
    {
      name: 'Tea with Ghita Nørby, and with everybody else who ever came by on a Sunday afternoon',
      address: null,
      message: 'There is no podcast at this address. Look for a link named RSS on its page.',
    },
    { name: 'https://media.baander.app/walks-of-ove-sprogoe.xml', address: null, message: 'Nothing answered at this address.' },
  ],
}

const file = (state: string, percent: number | null = null, failure: string | null = null) => ({ state, percent, failure })
const FULL = file('failed', null, 'storage_full')
const HERE = file('kept')

/** What the server says about the files of episodes, one answer after the other; the last one stays. */
function fileAnswers() {
  const answers: Record<string, ReturnType<typeof file>[]> = {
    [OLD_EPISODE]: [file('asked'), file('fetching', 40), file('fetching', 80), HERE],
    [CROWDED_OUT]: [file('asked'), FULL, file('asked'), HERE],
  }

  return (episodeId: string) => {
    const waiting = answers[episodeId] ?? [HERE]

    return waiting.length > 1 ? waiting.shift()! : waiting[0]
  }
}

interface SampleWrite {
  path: string
  body: unknown
  /** The media type of a body that is no JSON. */
  type?: string
}

/**
 * Answers the podcast routes from one show of 3,000 episodes, and notes what it was asked to change. The first `noLists`
 * files that it gets are no lists. Playwright does not show what is in a file that WebKit sends, so it cannot look.
 */
export async function serveSamplePodcasts(page: Page, { noLists = 0 } = {}): Promise<SampleWrite[]> {
  const writes: SampleWrite[] = []
  let choice = { oldestFirst: false, speed: null, notify: false }
  let list: { waiting: number; refused: unknown[] } = { waiting: 0, refused: [] }
  const answer = (route: Route, data: unknown, status = 200) => route.fulfill({ status, json: { data } })
  const nextFile = fileAnswers()
  const details = {
    ...episode(EPISODES),
    description: NOTES,
    chapters: Array.from({ length: 40 }, (_, index) => ({
      title: `Stretch ${index + 1}`,
      startMs: index * MINUTE,
      endMs: (index + 1) * MINUTE,
    })),
  }

  await page.route(url => url.pathname.startsWith('/api/'), async (route) => {
    const request = route.request()
    const url = new URL(request.url())
    const path = url.pathname
    const [, awaited] = /^\/api\/podcasts\/episodes\/([^/]+)\/file$/.exec(path) ?? []
    if (awaited !== undefined) return answer(route, nextFile(awaited))
    if (path === LIST_PATH) {
      if (request.method() === 'GET') return route.fulfill({ contentType: 'text/x-opml; charset=UTF-8', body: SAVED_LIST })
      const body = request.postDataBuffer()?.toString()
      writes.push({ path: path + url.search, body, type: request.headers()['content-type'] })
      if (noLists-- > 0) {
        return route.fulfill({
          status: 422,
          json: { error: { code: 422, message: 'This is no list of podcasts. Look for an export as OPML in the other app.', details: { reason: 'no_list' } } },
        })
      }
      list = LIST
      return answer(route, { found: 34, known: 0, added: 34 }, 202)
    }
    if (request.method() !== 'GET') {
      const body = request.postDataJSON()
      writes.push({ path, body })
      if (path === `${LIST_PATH}/waiting`) list = { ...list, waiting: 0 }
      if (path === `${LIST_PATH}/refused`) list = { ...list, refused: [] }
      if (request.method() === 'DELETE') return route.fulfill({ status: 204 })
      if (path === '/api/podcasts/subscriptions') {
        if (body.address === FEED) return answer(route, { show: SHOW }, 201)
        return route.fulfill({
          status: 422,
          json: { error: { code: 422, message: 'There is no podcast at this address.', details: { reason: 'no_podcast' } } },
        })
      }
      if (/\/(order|speed|messages)$/.test(path)) choice = { ...choice, ...body }
      return answer(route, choice)
    }
    if (path === '/api/user/settings') return answer(route, [])
    if (path === `/api/podcasts/shows/${SHOW}/episodes`) {
      const current = Number(url.searchParams.get('page'))
      const first = (current - 1) * PER_PAGE
      const numbers = Array.from({ length: PER_PAGE }, (_, index) => first + index + 1)
      return route.fulfill({
        json: {
          data: numbers.map(number => episode(choice.oldestFirst ? number : EPISODES + 1 - number)),
          meta: { current_page: current, last_page: EPISODES / PER_PAGE, per_page: PER_PAGE, total: EPISODES },
        },
      })
    }
    if (path === '/api/podcasts/subscriptions') return answer(route, { ...SUBSCRIPTIONS, list })
    if (path === '/api/podcasts/shows') return route.fulfill({ json: pageOf([show]) })
    if (path === '/api/podcasts/episodes') return route.fulfill({ json: pageOf([episode(EPISODES)]) })
    if (path === '/api/user/continue-listening/episodes') return route.fulfill({ json: pageOf([]) })
    if (path === `/api/podcasts/shows/${SHOW}`) return answer(route, { ...show, choice })
    if (path === `/api/podcasts/episodes/${EPISODE}`) return answer(route, details)
    if (path.startsWith('/api/podcasts/episodes/')) return answer(route, { ...details, publicId: path.split('/').at(-1) })
    if (path === `/api/admin/podcasts/episodes/${EPISODE}`) {
      return answer(route, {
        ...details,
        publishedOn: '2026-12-01',
        dateSource: 'file',
        guid: null,
        path: 'Harbour Talk/the old pier.mp3',
        size: 40_000_000,
        condition: 'readable',
        available: true,
        corrected: [],
      })
    }

    return route.fulfill({ status: 404, json: {} })
  })

  return writes
}
