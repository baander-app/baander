import { act, cleanup, fireEvent, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, expect, it, vi } from 'vitest'
import { render } from '../../../../../../tests/test-utils'
import { PageChooser } from '../PageChooser'

afterEach(cleanup)

const ALONE = Array.from({ length: 101 }, (_, index) => [index + 1])

const chooser = (page: number, onChoose: (page: number) => void, rightToLeft = false) => (
  <PageChooser
    page={page}
    pageCount={101}
    spreads={ALONE}
    shown={`Page ${page} of 101`}
    rightToLeft={rightToLeft}
    onChoose={onChoose}
    onDone={() => undefined}
  />
)

/** Moves a pointer over the slider, whose track is 100 px wide. */
function pointerOnSlider() {
  const slider = screen.getByRole('slider', { name: 'Page' }).closest('[data-slot="slider"]') as HTMLElement
  vi.spyOn(slider, 'getBoundingClientRect').mockReturnValue({ left: 0, width: 100 } as DOMRect)
  slider.setPointerCapture = vi.fn()
  slider.hasPointerCapture = vi.fn(() => true)
  slider.releasePointerCapture = vi.fn()

  return (type: string, clientX: number) => act(() => {
    const event = new Event(type, { bubbles: true })
    Object.assign(event, { pointerId: 1, clientX, button: 0 })
    slider.dispatchEvent(event)
  })
}

it('follows the pages again after a drag that ended where it began', () => {
  const onChoose = vi.fn()
  const { rerender } = render(chooser(21, onChoose))
  const pointer = pointerOnSlider()

  pointer('pointerdown', 20)
  pointer('pointermove', 60)
  expect(screen.getByRole('textbox', { name: 'Page number' })).toHaveValue('61')
  pointer('pointermove', 20)
  pointer('pointerup', 20)
  rerender(chooser(22, onChoose))

  expect(onChoose).not.toHaveBeenCalled()
  expect(screen.getByRole('textbox', { name: 'Page number' })).toHaveValue('22')
})

it.each([
  ['the left end from left to right', false, 11, 'ArrowRight'],
  ['the right end from right to left', true, 91, 'ArrowLeft'],
] as const)('begins at %s, for the pointer and the keys', (_, rightToLeft, page, onwardKey) => {
  const onChoose = vi.fn()
  render(chooser(50, onChoose, rightToLeft))
  const pointer = pointerOnSlider()

  pointer('pointerdown', 10)
  pointer('pointerup', 10)
  expect(onChoose).toHaveBeenLastCalledWith(page)
  fireEvent.keyDown(screen.getByRole('slider', { name: 'Page' }), { key: onwardKey })
  expect(onChoose).toHaveBeenLastCalledWith(51)
})

it('names both pages of a pair, goes on by pairs, and still takes the number of one page', async () => {
  const onChoose = vi.fn()
  const pairs = [[1], [2, 3], [4, 5], [6, 7]]
  render(
    <PageChooser
      page={3}
      pageCount={7}
      spreads={pairs}
      shown="Pages 2 and 3 of 7"
      rightToLeft={false}
      onChoose={onChoose}
      onDone={() => undefined}
    />,
  )
  const [slider, field] = [screen.getByRole('slider', { name: 'Page' }), screen.getByRole('textbox', { name: 'Page number' })]
  expect(field).toHaveValue('2–3')
  expect(field).toHaveAccessibleDescription('Pages 2 and 3 of 7')
  expect(slider).toHaveAttribute('aria-valuetext', 'Pages 2 and 3 of 7')

  fireEvent.keyDown(slider, { key: 'ArrowRight' })
  expect(onChoose).toHaveBeenLastCalledWith(4)
  fireEvent.keyDown(slider, { key: 'End' })
  expect(onChoose).toHaveBeenLastCalledWith(6)

  await userEvent.click(field)
  await userEvent.keyboard('5')
  expect(field).toHaveValue('5')
  await userEvent.tab()
  expect(onChoose).toHaveBeenLastCalledWith(5)
})

it('names the pages that a drag would open', () => {
  const onChoose = vi.fn()
  const pairs = [[1], ...Array.from({ length: 50 }, (_, index) => [2 * index + 2, 2 * index + 3])]
  render(
    <PageChooser page={1} pageCount={101} spreads={pairs} shown="Page 1 of 101" rightToLeft={false} onChoose={onChoose} onDone={() => undefined} />,
  )
  const pointer = pointerOnSlider()
  pointer('pointerdown', 50)
  expect(screen.getByRole('textbox', { name: 'Page number' })).toHaveValue('50–51')
  expect(screen.getByRole('slider', { name: 'Page' })).toHaveAttribute('aria-valuetext', 'Pages 50 and 51 of 101')
  pointer('pointerup', 50)
  expect(onChoose).toHaveBeenLastCalledWith(50)
})
