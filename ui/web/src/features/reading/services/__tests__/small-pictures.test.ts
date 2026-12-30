import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'

vi.mock('../reader-api', async importOriginal => ({
  ...await importOriginal<typeof import('../reader-api')>(),
  fetchPagePicture: vi.fn(),
}))

import { fetchPagePicture } from '../reader-api'
import { SmallPictures } from '../small-pictures'

interface Request {
  page: number
  width: number
  signal: AbortSignal
  answer: () => Promise<void>
  fail: () => Promise<void>
}

const settled = () => new Promise<void>(resolve => { setTimeout(resolve, 0) })

let requests: Request[]
let released: string[]
let pictures: SmallPictures

beforeEach(() => {
  requests = []
  released = []
  let made = 0
  vi.spyOn(URL, 'createObjectURL').mockImplementation(() => `blob:small-${++made}`)
  vi.spyOn(URL, 'revokeObjectURL').mockImplementation(url => { released.push(url) })
  vi.mocked(fetchPagePicture).mockReset().mockImplementation((_, page, width, signal) => (
    new Promise((resolve, reject) => {
      requests.push({
        page,
        width,
        signal,
        answer: () => {
          resolve(new Blob(['jpeg']))
          return settled()
        },
        fail: () => {
          reject(new Error('Network Error'))
          return settled()
        },
      })
    })
  ))
  pictures = new SmallPictures('issue')
})

afterEach(() => vi.restoreAllMocks())

describe('the small pictures of the overview', () => {
  it('are asked for in the order of need, at most four at a time', async () => {
    pictures.show([5, 6, 7, 8, 9, 3, 4])
    expect(requests.map(({ page, width }) => [page, width])).toEqual([[5, 240], [6, 240], [7, 240], [8, 240]])

    await requests[1].answer()
    expect(pictures.src(6)).toBe('blob:small-1')
    expect(requests.map(({ page }) => page)).toEqual([5, 6, 7, 8, 9])
  })

  it('are given up when they leave the sight, and their pictures released', async () => {
    pictures.show([1, 2, 3, 4])
    await requests[0].answer()
    pictures.show([3, 4, 5, 6])

    expect(requests.slice(1).map(({ page, signal }) => [page, signal.aborted]))
      .toEqual([[2, true], [3, false], [4, false], [5, false], [6, false]])
    expect(released).toEqual(['blob:small-1'])
    expect(pictures.src(1)).toBeNull()
    pictures.clear()
    expect(requests.slice(1).every(({ signal }) => signal.aborted)).toBe(true)
  })

  it('are asked for again when a failed one comes back into sight', async () => {
    pictures.show([1, 2])
    await requests[0].fail()
    pictures.show([1, 2])
    expect(requests).toHaveLength(2)

    pictures.show([2])
    pictures.show([1, 2])
    expect(requests.map(({ page }) => page)).toEqual([1, 2, 1])
  })
})
