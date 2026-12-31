import { act, cleanup, fireEvent, screen } from '@testing-library/react'
import { afterEach, expect, it, vi } from 'vitest'
import { render } from '../../../../../../tests/test-utils'
import { PageChooser } from '../PageChooser'

afterEach(cleanup)

const chooser = (page: number, onChoose: (page: number) => void, rightToLeft = false) => (
  <PageChooser
    page={page}
    pageCount={101}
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
