import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../reader-api', async importOriginal => ({
  ...await importOriginal<typeof import('../reader-api')>(),
  fetchPagePicture: vi.fn(),
}))

import { PagePictures, type ShownPages } from '../page-pictures'
import { fetchPagePicture, IssueRefused } from '../reader-api'

interface Request {
  page: number
  width: number
  signal: AbortSignal
  wantedSince: () => number
  answer: (blob?: Blob) => Promise<void>
  fail: (error?: Error) => Promise<void>
}

let requests: Request[]
/** Small pictures have a line of their own. */
let smallRequests: Request[]
let alive: Set<string>
let pictures: PagePictures

const settled = () => new Promise<void>(resolve => { setTimeout(resolve, 0) })
const asked = () => requests.map(({ page, width }) => width === 1600 ? page : `${page} large`)
const request = (page: number) => requests.findLast(other => other.page === page)!
const small = (page: number) => smallRequests.findLast(other => other.page === page)!
const show = (pages: number[], more: Partial<ShownPages> = {}) => (
  pictures.show({ pages, pageCount: 106, forward: true, large: [], ...more })
)
/** Answers every request, those that follow included. */
async function answerAll() {
  for (let index = 0; index < requests.length; index++) await requests[index].answer()
}
const held = (pages: number[]) => pages.filter(page => pictures.picture(page).src !== null)
const everyPage = Array.from({ length: 106 }, (_, index) => index + 1)

beforeEach(() => {
  requests = []
  smallRequests = []
  alive = new Set()
  let made = 0
  vi.spyOn(URL, 'createObjectURL').mockImplementation(() => {
    const url = `blob:page-${++made}`
    alive.add(url)
    return url
  })
  vi.spyOn(URL, 'revokeObjectURL').mockImplementation(url => { alive.delete(url) })
  vi.mocked(fetchPagePicture).mockReset().mockImplementation((_, page, width, signal, wantedSince) => (
    new Promise((resolve, reject) => {
      const line = width === 240 ? smallRequests : requests
      line.push({
        page,
        width,
        signal,
        wantedSince,
        answer: (blob = new Blob(['jpeg'])) => {
          resolve(blob)
          return settled()
        },
        fail: (error = new Error('Network Error')) => {
          reject(error)
          return settled()
        },
      })
    })
  ))
  pictures = new PagePictures('issue-1')
})

afterEach(() => { vi.restoreAllMocks() })

describe('a picture that arrives and cannot be drawn', () => {
  it('is a failure of its page, which can be tried again', async () => {
    show([12])
    await small(12).answer()
    await request(12).answer()
    const { src } = pictures.picture(12)
    pictures.reject(src!)
    expect(pictures.picture(12)).toMatchObject({ src: null, failure: 'failed' })
    expect(alive).not.toContain(src)

    pictures.retry(12)
    expect(asked().filter(page => page === 12)).toHaveLength(2)
    await request(12).answer()
    expect(pictures.picture(12)).toMatchObject({ failure: null })
    expect(pictures.picture(12).src).not.toBeNull()
  })

  it('leaves the usual one where only the sharper one is bad, and nothing where the small one is', async () => {
    show([12], { large: [12] })
    await small(12).answer()
    pictures.reject(pictures.picture(12).smallSrc!)
    expect(pictures.picture(12)).toMatchObject({ smallSrc: null, failure: null })

    await requests.find(({ width }) => width === 1600)!.answer()
    await requests.find(({ width }) => width !== 1600)!.answer()
    pictures.reject(pictures.picture(12).largeSrc!)
    expect(pictures.picture(12)).toMatchObject({ largeSrc: null, failure: null })
    expect(pictures.picture(12).src).not.toBeNull()
  })
})

describe('the small pictures of the shown pages', () => {
  it('stand in until the usual ones are there, and are let go then', async () => {
    show([12, 13])
    expect(smallRequests.map(({ page }) => page)).toEqual([12, 13])
    await small(12).answer()
    const { smallSrc } = pictures.picture(12)
    expect(smallSrc).toMatch(/^blob:/)
    expect(pictures.picture(12).src).toBeNull()

    await request(12).answer()
    expect(pictures.picture(12)).toMatchObject({ smallSrc: null, src: expect.stringMatching(/^blob:/) as string })
    expect(alive.has(smallSrc!)).toBe(false)
  })

  it('are given up when the usual one comes first, and for pages that are left', async () => {
    show([12, 13])
    await request(12).answer()
    expect(small(12).signal.aborted).toBe(true)
    expect(small(13).signal.aborted).toBe(false)

    show([40, 41])
    expect(small(13).signal.aborted).toBe(true)
    expect(smallRequests.map(({ page }) => page)).toEqual([12, 13, 40, 41])
  })

  it('are not asked for where the usual pictures are ready already', async () => {
    show([12, 13])
    await answerAll()
    show([14, 15])
    expect(smallRequests.map(({ page }) => page)).toEqual([12, 13])
  })

  it('say nothing of a failure of their own', async () => {
    show([12])
    await small(12).fail()
    expect(pictures.picture(12)).toMatchObject({ smallSrc: null, failure: null })
  })
})

describe('the pictures of an open issue', () => {
  it('asks for the shown pages first, then ahead, then behind, two at a time', async () => {
    show([12, 13])
    expect(asked()).toEqual([12, 13])
    await answerAll()
    expect(asked()).toEqual([12, 13, 14, 15, 16, 17, 11, 10])
  })

  it('asks backwards after a turn back', async () => {
    show([12, 13], { forward: false })
    await answerAll()
    expect(asked()).toEqual([12, 13, 11, 10, 14, 15, 16, 17])
  })

  it('asks for no page beyond the issue', async () => {
    show([1], { pageCount: 3 })
    await answerAll()
    expect(asked()).toEqual([1, 2, 3])
  })

  it('holds the shown page, two before and four after it, and revokes the rest', async () => {
    for (let page = 1; page <= 60; page++) {
      show([page])
      await answerAll()
      expect(alive.size).toBeLessThanOrEqual(7)
    }
    expect(held(everyPage)).toEqual([58, 59, 60, 61, 62, 63, 64])
  })

  it('asks for no page around the shown ones before those are there', async () => {
    show([12, 13])
    await requests[1].answer()
    expect(asked()).toEqual([12, 13])
    await requests[0].answer()
    expect(asked()).toEqual([12, 13, 14, 15])
  })

  it('asks for the pages around a shown page that failed', async () => {
    show([12])
    await requests[0].fail()
    expect(asked()).toEqual([12, 13, 14])
  })

  it('waits with the pages around for the sharper picture of the shown one', async () => {
    show([12], { large: [12] })
    await requests[0].answer()
    expect(asked()).toEqual([12, '12 large'])
    await requests[1].answer()
    expect(asked()).toEqual([12, '12 large', 13, 14])
  })

  it('gives up the requests for the pages around when another page comes into view, and asks again later', async () => {
    show([12])
    await requests[0].answer()
    await requests[1].answer()
    expect(asked()).toEqual([12, 13, 14, 15])
    // Page 14 is still on its way, and it is also near the page that is shown now.
    show([10])
    expect(requests.slice(2, 4).map(({ signal }) => signal.aborted)).toEqual([true, true])
    expect(asked().slice(4)).toEqual([10])
    expect(pictures.picture(13).src).not.toBeNull()

    await requests[4].answer()
    expect(asked().slice(5)).toEqual([11, 14])
  })

  it('aborts a request for a page the reader left behind, and gives its place to another', async () => {
    show([12])
    const [first] = requests
    show([80])
    expect(first.signal.aborted).toBe(true)
    expect(asked()).toEqual([12, 80])
    await first.answer()
    expect(alive.size).toBe(0)
    expect(pictures.picture(12).src).toBeNull()
  })

  it('lays a large picture over the usual one, and lets go of it when the page turns', async () => {
    show([12], { large: [12] })
    await answerAll()
    expect(asked()).toEqual([12, '12 large', 13, 14, 15, 16, 11, 10])
    expect(pictures.picture(12)).toMatchObject({ src: expect.any(String), largeSrc: expect.any(String) })

    // Zooming out keeps the sharper picture, since it is there.
    show([12])
    expect(pictures.picture(12).largeSrc).not.toBeNull()
    show([13])
    expect(pictures.picture(12)).toMatchObject({ src: expect.any(String), largeSrc: null })
    await answerAll()
    expect(alive.size).toBe(7)
  })

  it('keeps a failed page failed until it is asked for again', async () => {
    show([12])
    await requests[0].fail()
    expect(pictures.picture(12)).toEqual({ smallSrc: null, src: null, largeSrc: null, failure: 'failed' })
    show([12], { large: [12] })
    expect(pictures.picture(12).failure).toBe('failed')

    pictures.retry(12)
    expect(pictures.picture(12).failure).toBeNull()
    await answerAll()
    expect(pictures.picture(12)).toMatchObject({ src: expect.any(String), failure: null })
  })

  it('asks again for a page that failed ahead when the reader comes to it', async () => {
    show([12])
    await requests[0].answer()
    await requests[1].fail()
    expect(pictures.picture(13).failure).toBe('failed')
    show([13])
    expect(pictures.picture(13).failure).toBeNull()
    await answerAll()
    expect(pictures.picture(13).src).not.toBeNull()
  })

  it('counts the wait for a page anew when the page comes into view', async () => {
    const clock = vi.spyOn(Date, 'now').mockReturnValue(1_000)
    show([12])
    await requests[0].answer()
    clock.mockReturnValue(51_000)
    show([13])
    clock.mockReturnValue(52_000)
    show([13], { large: [13] })
    expect(requests.slice(0, 2).map(({ page, wantedSince }) => [page, wantedSince()])).toEqual([[12, 1_000], [13, 51_000]])
  })

  it('names the reason of a server that refuses the issue', async () => {
    show([12])
    await requests[0].fail(new IssueRefused('unavailable'))
    expect(pictures.picture(12).failure).toBe('unavailable')
  })

  it('tells its readers when a picture comes, and answers the same object until then', async () => {
    const told = vi.fn()
    show([12])
    pictures.subscribe(told)
    const before = pictures.picture(12)
    expect(pictures.picture(12)).toBe(before)
    await requests[0].answer()
    expect(told).toHaveBeenCalledOnce()
    expect(pictures.picture(12)).not.toBe(before)
  })

  it('starts again after it was cleared', async () => {
    show([12])
    await answerAll()
    pictures.clear()
    expect(alive.size).toBe(0)
    requests = []
    show([12])
    expect(asked()).toEqual([12])
  })
})
