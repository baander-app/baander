import { afterEach, describe, expect, it, vi } from 'vitest'
import { shuffled } from '../shuffled'

describe('shuffled', () => {
  afterEach(() => vi.restoreAllMocks())

  it('reaches every order of three items equally often over all draws', () => {
    const orders = new Map<string, number>()
    for (const first of [0, 1 / 3, 2 / 3]) {
      for (const second of [0, 1 / 2]) {
        vi.spyOn(Math, 'random').mockReturnValueOnce(first).mockReturnValueOnce(second)
        const order = shuffled(['a', 'b', 'c']).join('')
        orders.set(order, (orders.get(order) ?? 0) + 1)
      }
    }

    expect([...orders.keys()].sort()).toEqual(['abc', 'acb', 'bac', 'bca', 'cab', 'cba'])
    expect(new Set(orders.values())).toEqual(new Set([1]))
  })

  it('leaves the given list as it was', () => {
    const items = [1, 2, 3, 4]
    shuffled(items)
    expect(items).toEqual([1, 2, 3, 4])
  })
})
