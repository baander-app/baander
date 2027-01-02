import { act, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { PointerWay } from '../../lib/pointer-way'
import { SIGN_INSET, SIGN_WIDTH } from '../../lib/thresholds'
import { RibbonControl } from '../RibbonControl'

const HEIGHT = 900
/** A page from 200 to 800 px. The upper bar covers its first 49 px, from which its ribbons hang then. */
const PAGE = { left: 200, right: 800, top: 0 }
const CORNER = 49

function hang(side: 'left' | 'right', mouse: PointerWay, isOn = false) {
  const onPress = vi.fn()
  const isLeft = side === 'left'
  const x = isLeft ? PAGE.left + SIGN_INSET : PAGE.right - SIGN_INSET - SIGN_WIDTH
  render(
    <RibbonControl
      at={{ x, y: PAGE.top }}
      isLeft={isLeft}
      mouse={mouse}
      label={`Bookmark the ${side} page`}
      on={isOn}
      isRepeated={false}
      onPress={onPress}
    />,
  )

  return { control: screen.getByRole('button', { name: `Bookmark the ${side} page` }), onPress }
}

beforeEach(() => {
  vi.spyOn(HTMLElement.prototype, 'offsetTop', 'get').mockReturnValue(CORNER)
})
afterEach(() => {
  vi.restoreAllMocks()
})

describe('the outline for a new bookmark', () => {
  it.each([
    ['right', 90, 0, true],
    ['right', 110, 0, false],
    ['right', 0, 90, true],
    ['right', 0, 110, false],
    // In a straight line, and not along each edge.
    ['right', 60, 60, true],
    ['right', 75, 75, false],
    ['left', -90, 0, true],
    ['left', -110, 0, false],
  ] as const)('is drawn at the %s corner for a mouse %i px beside and %i px below it: %s', (side, beside, below, isDrawn) => {
    const mouse = new PointerWay()
    const { control } = hang(side, mouse)
    expect(control).not.toHaveAttribute('data-near')
    act(() => { mouse.move({ x: PAGE[side] - beside, y: CORNER + below }, HEIGHT, 0) })
    expect(control.hasAttribute('data-near')).toBe(isDrawn)
    act(() => mouse.leave())
    expect(control).not.toHaveAttribute('data-near')
  })

  it('is drawn at one corner of a pair alone, and is there at once on a page that comes under a resting mouse', () => {
    const mouse = new PointerWay()
    mouse.move({ x: PAGE.right - 20, y: CORNER + 20 }, HEIGHT, 0)
    expect(hang('right', mouse).control).toHaveAttribute('data-near')
    expect(hang('left', mouse).control).not.toHaveAttribute('data-near')
  })

  it('is no part of the button, which keeps its name and takes a press without it', async () => {
    const { control, onPress } = hang('right', new PointerWay())
    await userEvent.click(control)
    expect(control).not.toHaveAttribute('data-near')
    expect(onPress).toHaveBeenCalledOnce()
  })
})
