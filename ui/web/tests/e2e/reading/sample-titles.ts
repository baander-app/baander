import type { Page, Route } from '@playwright/test'
import { A4 } from './sample-issue'
import { samplePage } from './sample-page'

export const TITLE_ID = 'samplePublication0001'
export const TITLE_PATH = `/reading/publications/${TITLE_ID}`

interface SampleReading {
  page: number | null
  readAt: string | null
  updatedAt: string | null
}

interface SampleEdition {
  publicId: string
  title: string
  date: string | null
  reading: SampleReading
}

interface SampleTitle {
  publicId: string
  title: string
  loved: boolean
}

interface ReadTogether {
  readAt: string
  issues: number
  places: { issue: string; page: number }[]
}

/** What the invented server knows of its titles and was asked. */
export interface SampleShelf {
  titles: SampleTitle[]
  editions: SampleEdition[]
  undone: ReadTogether[]
}

const NOT_BEGUN: SampleReading = { page: null, readAt: null, updatedAt: null }
const read = (readAt: string): SampleReading => ({ page: null, readAt, updatedAt: readAt })
const begun = (page: number): SampleReading => ({ page, readAt: null, updatedAt: '2026-12-20T10:00:00Z' })

/** Sixteen weeks over the turn of a year, newest first. Three are begun and five are read. */
function weekly(): SampleEdition[] {
  const last = Date.UTC(2027, 0, 14)

  return Array.from({ length: 16 }, (_, index) => {
    const date = new Date(last - index * 7 * 86_400_000).toISOString().slice(0, 10)
    const reading = [2, 5, 9].includes(index) ? begun(12 + index) : index > 10 ? read('2026-12-01T10:00:00Z') : NOT_BEGUN

    return { publicId: `weekly-${date}`, title: TITLE_ID, date, reading }
  })
}

function monthly(title: string, months: number): SampleEdition[] {
  return Array.from({ length: months }, (_, index) => ({
    publicId: `${title}-${index}`,
    title,
    date: `2026-${String(12 - index).padStart(2, '0')}-01`,
    reading: NOT_BEGUN,
  }))
}

/** Answers the routes of the titles and their issues from memory. Nothing leaves the browser. */
export async function serveSampleTitles(target: Page): Promise<SampleShelf> {
  const others = ['Brew & Bake', 'Harbour Notes', 'Nordic Garden']
  const shelf: SampleShelf = {
    titles: [
      ...others.map((title, index) => ({ publicId: `sampleTitle${index}`, title, loved: false })),
      { publicId: TITLE_ID, title: 'Sample Weekly', loved: false },
    ],
    editions: [...others.flatMap((_, index) => monthly(`sampleTitle${index}`, 2 + index)), ...weekly()],
    undone: [],
  }
  const of = (title: string) => shelf.editions.filter(edition => edition.title === title)
  const isUnread = ({ reading }: SampleEdition) => reading.readAt === null
  const replace = (change: (edition: SampleEdition) => SampleReading) => {
    shelf.editions = shelf.editions.map(edition => ({ ...edition, reading: change(edition) }))
  }

  const issue = ({ publicId, title, date, reading }: SampleEdition) => ({
    publicId,
    publication: { publicId: title, title: shelf.titles.find(other => other.publicId === title)!.title, rightToLeft: false, language: 'da' },
    kind: 'magazine',
    designation: { date, week: null, number: null, year: date && Number(date.slice(0, 4)), name: null },
    pageCount: 100,
    coverUrl: `/api/covers/${shelf.editions.findIndex(edition => edition.publicId === publicId) + 1}`,
    state: 'readable',
    reading,
    libraryPublicId: 'sampleLibrary00000001',
  })
  const publication = ({ publicId, title, loved }: SampleTitle) => {
    const issues = of(publicId)
    const unread = issues.filter(isUnread)

    return {
      publicId,
      title,
      rightToLeft: false,
      language: 'da',
      loved,
      libraryPublicId: 'sampleLibrary00000001',
      issueCount: issues.length,
      unreadCount: unread.length,
      startedCount: unread.filter(({ reading }) => reading.page !== null).length,
      latestIssue: issue(issues[0]),
    }
  }
  const pageOf = (data: unknown[]) => ({
    data,
    meta: { current_page: 1, last_page: 1, per_page: 50, total: data.length },
  })

  const readAll = (title: string): ReadTogether => {
    const readAt = '2026-12-31T10:15:30.123456+00:00'
    const unread = of(title).filter(isUnread)
    const places = unread.flatMap(({ publicId, reading: { page } }) => page === null ? [] : [{ issue: publicId, page }])
    replace(edition => unread.includes(edition) ? read(readAt) : edition.reading)

    return { readAt, issues: unread.length, places }
  }
  const undo = (sent: ReadTogether) => {
    shelf.undone.push(sent)
    const together = shelf.editions.filter(({ reading }) => reading.readAt === sent.readAt)
    replace(edition => {
      if (!together.includes(edition)) return edition.reading
      const place = sent.places.find(({ issue: id }) => id === edition.publicId)

      return place ? begun(place.page) : NOT_BEGUN
    })

    return { issues: together.length }
  }
  const love = (publicId: string, loved: boolean) => {
    shelf.titles = shelf.titles.map(title => title.publicId === publicId ? { ...title, loved } : title)

    return { publicationPublicId: publicId, favorited: loved }
  }

  const answer = (route: Route) => {
    const request = route.request()
    const { pathname, searchParams } = new URL(request.url())
    const cover = /^\/api\/covers\/(\d+)$/.exec(pathname)
    if (cover) return route.fulfill({ contentType: 'image/svg+xml', body: samplePage(Number(cover[1]), A4) })

    const loved = /^\/api\/user\/publications\/loved\/(.+)$/.exec(pathname)
    if (loved) return route.fulfill({ json: { data: love(loved[1], request.method() === 'PUT') } })

    const readMark = /^\/api\/reading\/issues\/([^/]+)\/read$/.exec(pathname)
    if (readMark) {
      const isRead = (request.postDataJSON() as { read: boolean }).read
      const reading = isRead ? read('2026-12-31T09:00:00Z') : NOT_BEGUN
      replace(edition => edition.publicId === readMark[1] ? reading : edition.reading)

      return route.fulfill({ json: { data: reading } })
    }

    if (pathname === '/api/reading/publications') {
      const titles = searchParams.get('sort') === 'loved_desc'
        ? shelf.titles.toSorted((one, other) => Number(other.loved) - Number(one.loved))
        : shelf.titles

      return route.fulfill({ json: pageOf(titles.map(publication)) })
    }
    const [, title, part] = /^\/api\/reading\/publications\/([^/]+)(?:\/(.+))?$/.exec(pathname) ?? []
    if (part === 'read') return route.fulfill({ json: { data: readAll(title) } })
    if (part === 'read/undo') return route.fulfill({ json: { data: undo(request.postDataJSON() as ReadTogether) } })
    if (part === 'issues') {
      const listed = searchParams.get('unread') === 'true' ? of(title).filter(isUnread) : of(title)
      const issues = searchParams.get('sort') === 'date_asc' ? listed.toReversed() : listed

      return route.fulfill({ json: pageOf(issues.map(issue)) })
    }
    if (title) {
      return route.fulfill({ json: { data: publication(shelf.titles.find(({ publicId }) => publicId === title)!) } })
    }
    if (pathname === '/api/user/continue-reading') {
      return route.fulfill({ json: pageOf(shelf.editions.filter(({ reading }) => reading.page !== null).map(issue)) })
    }

    return route.fulfill({ status: 404, json: { error: { code: 404, message: 'Not found' } } })
  }
  await target.route(url => url.pathname.startsWith('/api/'), route => answer(route).catch(() => undefined))

  return shelf
}
