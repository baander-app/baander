import type { Page, Route } from '@playwright/test'

export const SHOW = 'samplePodcast00000001'
export const EPISODE = 'sampleEpisode00000001'

const MINUTE = 60_000
const EPISODES = 3_000
const PER_PAGE = 50
const NOT_BEGUN = { position: null, finishedAt: null, speed: null, updatedAt: null }

const NOTES = [
  'A map of the harbour: https://baander.app/harbour-map.',
  '<b>Two neighbours</b> walk along the old pier.',
  ...Array.from({ length: 40 }, (_, index) => `Line ${index + 1} of the notes.`),
].join('\n')

function episode(number: number) {
  return {
    publicId: number === EPISODES ? EPISODE : `sampleEpisode-${number}`,
    title: number === EPISODES ? 'The old pier and everybody who ever walked on it, in the order in which they came' : `Walk ${number}`,
    show: { publicId: SHOW, title: 'Harbour Talk' },
    publishedOn: null,
    year: 2026,
    season: null,
    number,
    durationMs: 60 * MINUTE,
    coverUrl: null,
    libraryPublicId: 'sampleLibrary00000002',
    listening: NOT_BEGUN,
  }
}

const show = {
  publicId: SHOW,
  title: 'Harbour Talk',
  author: 'Coast Radio',
  episodeCount: EPISODES,
  latestOn: null,
  coverUrl: null,
  libraryPublicId: 'sampleLibrary00000002',
  description: null,
  corrected: [],
}

/** Answers the podcast routes from one show of 3,000 episodes, and notes what it was asked to change. */
export async function serveSamplePodcasts(page: Page): Promise<{ path: string; body: unknown }[]> {
  const writes: { path: string; body: unknown }[] = []
  let choice = { oldestFirst: false, speed: null }
  const answer = (route: Route, data: unknown) => route.fulfill({ json: { data } })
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
    if (request.method() !== 'GET') {
      const body = request.postDataJSON()
      writes.push({ path, body })
      if (/\/(order|speed)$/.test(path)) choice = { ...choice, ...body }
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
    if (path === `/api/podcasts/shows/${SHOW}`) return answer(route, { ...show, choice })
    if (path === `/api/podcasts/episodes/${EPISODE}`) return answer(route, details)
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
