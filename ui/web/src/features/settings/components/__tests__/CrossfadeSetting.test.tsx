import { act, cleanup, fireEvent, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { render } from '../../../../../tests/test-utils'
import { CrossfadeSetting } from '../CrossfadeSetting'

const crossfade = () => {
  const { crossfadeEnabled, crossfadeDuration } = usePlayerStore.getState()
  return { crossfadeEnabled, crossfadeDuration }
}

const lengthSlider = () => screen.getByRole('slider', { name: 'Length' })

beforeEach(() => {
  usePlayerStore.getState().applyPreferences({ crossfadeEnabled: false, crossfadeDuration: 5 })
})

afterEach(cleanup)

describe('crossfade preference', () => {
  it('turns crossfade on in the player and lets the length be set only then', () => {
    render(<CrossfadeSetting />)
    const control = screen.getByRole('switch', { name: 'Crossfade' })

    expect(control).not.toBeChecked()
    expect(control).toHaveAccessibleDescription('Fade the end of each song into the start of the next one.')
    expect(lengthSlider()).toHaveAttribute('data-disabled')

    fireEvent.click(control)

    expect(crossfade()).toEqual({ crossfadeEnabled: true, crossfadeDuration: 5 })
    expect(control).toBeChecked()
    expect(lengthSlider()).not.toHaveAttribute('data-disabled')
  })

  it('sets whole seconds from one to twelve', () => {
    usePlayerStore.getState().applyPreferences({ crossfadeEnabled: true })
    render(<CrossfadeSetting />)
    const thumb = lengthSlider()

    expect(thumb).toHaveAttribute('aria-valuetext', '5 seconds')
    fireEvent.keyDown(thumb, { key: 'ArrowRight' })
    expect(crossfade().crossfadeDuration).toBe(6)
    expect(thumb).toHaveAttribute('aria-valuetext', '6 seconds')

    fireEvent.keyDown(thumb, { key: 'Home' })
    expect(crossfade().crossfadeDuration).toBe(1)
    expect(thumb).toHaveAttribute('aria-valuetext', '1 second')

    fireEvent.keyDown(thumb, { key: 'End' })
    expect(crossfade().crossfadeDuration).toBe(12)
  })

  it('stores a drag once, when it ends', () => {
    usePlayerStore.getState().applyPreferences({ crossfadeEnabled: true })
    render(<CrossfadeSetting />)
    const slider = lengthSlider().closest('[data-slot="slider"]') as HTMLElement
    vi.spyOn(slider, 'getBoundingClientRect').mockReturnValue({ left: 0, width: 110 } as DOMRect)
    slider.setPointerCapture = vi.fn()
    slider.hasPointerCapture = vi.fn(() => true)
    slider.releasePointerCapture = vi.fn()
    const pointer = (type: string, clientX: number) => {
      const event = new Event(type, { bubbles: true })
      Object.assign(event, { clientX, pointerId: 1, button: 0 })
      fireEvent(slider, event)
    }
    const stored: number[] = []
    const unsubscribe = usePlayerStore.subscribe(state => stored.push(state.crossfadeDuration))

    pointer('pointerdown', 60)
    pointer('pointermove', 80)
    pointer('pointermove', 90)
    expect(screen.getByText('10 s')).toBeInTheDocument()
    expect(stored).toEqual([])
    pointer('pointerup', 90)
    unsubscribe()

    expect(stored).toEqual([10])
  })

  it('follows a change that another device saved', () => {
    render(<CrossfadeSetting />)

    act(() => usePlayerStore.getState().applyPreferences({ crossfadeEnabled: true, crossfadeDuration: 8 }))

    expect(screen.getByRole('switch', { name: 'Crossfade' })).toBeChecked()
    expect(screen.getByText('8 s')).toBeInTheDocument()
  })
})
