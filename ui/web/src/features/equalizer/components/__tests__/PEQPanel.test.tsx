import { StrictMode } from 'react'
import { act, screen, fireEvent } from '@testing-library/react'
import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { PEQGraph, PEQPanel } from '../PEQPanel'
import { useEqBandsStore } from '../../stores/eq-bands-store'

vi.mock('@/features/player/services/audio-service', () => ({
  audioService: {
    getProcessor: () => null,
  },
}))

let resize: (width: number) => void
const disconnect = vi.fn()

beforeEach(() => {
  useEqBandsStore.getState().applySettings({
    eqMode: 'parametric',
    filters: [
      { enabled: true, type: 'peaking', frequency: 250, gain: 4, q: 0.3 },
      { enabled: true, type: 'lowshelf', frequency: 100, gain: 3, q: 0.7 },
    ],
  })
  disconnect.mockClear()

  vi.stubGlobal('ResizeObserver', class {
    constructor(callback: ResizeObserverCallback) {
      resize = (width) => callback([{ contentRect: { width } } as ResizeObserverEntry], this)
    }

    observe() {}
    unobserve() {}
    disconnect = disconnect
  })
})

afterEach(() => vi.unstubAllGlobals())

describe('PEQ graph ownership', () => {
  it('preserves the selected preset when mounted in StrictMode', () => {
    const bands = useEqBandsStore.getState().filters

    render(
      <StrictMode>
        <PEQGraph />
      </StrictMode>,
    )

    expect(useEqBandsStore.getState().filters).toBe(bands)
    expect(screen.getAllByRole('slider')[0]).toHaveAttribute('aria-valuenow', '4')
  })

  it('reflects external band changes without writing other bands', () => {
    render(<PEQGraph />)

    act(() => {
      useEqBandsStore.getState().setFilter(0, { gain: 6 })
    })

    expect(screen.getAllByRole('slider')[0]).toHaveAttribute('aria-valuenow', '6')
    expect(useEqBandsStore.getState().filters[1].gain).toBe(3)
  })

  it('previews a drag locally and commits only its band on release', () => {
    vi.stubGlobal('PointerEvent', MouseEvent)
    const { container } = render(<PEQGraph />)
    const point = screen.getAllByRole('slider')[0]
    point.setPointerCapture = vi.fn()
    const canvas = container.querySelector('svg')!.parentElement!
    vi.spyOn(canvas, 'getBoundingClientRect').mockReturnValue(new DOMRect(0, 0, 600, 200))
    const initial = useEqBandsStore.getState().filters

    fireEvent.pointerDown(point, { pointerId: 1 })
    fireEvent.pointerMove(canvas, { clientX: 80, clientY: 50 })

    expect(point).toHaveAttribute('aria-valuenow', '12')
    expect(point).toHaveStyle({ top: '50px' })
    expect(useEqBandsStore.getState().filters).toBe(initial)

    fireEvent.pointerUp(canvas)

    expect(useEqBandsStore.getState().filters[0].gain).toBe(12)
    expect(useEqBandsStore.getState().filters[0].frequency).not.toBe(250)
    expect(useEqBandsStore.getState().filters.slice(1)).toEqual(initial.slice(1))
  })

  it('persists keyboard frequency edits across remounts and draws legal low Q', () => {
    const { container, unmount } = render(<PEQGraph />)
    fireEvent.keyDown(screen.getAllByRole('slider')[0], { key: 'ArrowRight' })
    expect(useEqBandsStore.getState().filters[0].frequency).toBe(262.5)
    expect(container.querySelector('path')!.getAttribute('d')).not.toMatch(/NaN|Infinity/)
    unmount()
    render(<PEQGraph />)
    expect(screen.getAllByRole('slider')[0]).toHaveAccessibleName(/263Hz/)
  })

  it('exposes filter controls and enforces the fifteen-filter limit', () => {
    const filter = useEqBandsStore.getState().filters[0]
    useEqBandsStore.getState().setFilters(Array.from({ length: 14 }, () => ({ ...filter })))
    render(<PEQPanel />)
    fireEvent.click(screen.getByText('Add filter'))
    expect(screen.getByText('Add filter')).toBeDisabled()
    expect(document.querySelectorAll('input[type=checkbox]')).toHaveLength(15)
    fireEvent.click(screen.getByText('Remove filter 1'))
    expect(screen.getByText('Add filter')).toBeEnabled()
  })

  it('commits numeric frequency, type, Q and enabled controls', () => {
    render(<PEQPanel />)
    const frequency = screen.getAllByRole('spinbutton', { name: 'Frequency (Hz)' })[0]
    fireEvent.change(frequency, { target: { value: '1234' } })
    fireEvent.blur(frequency)
    expect(useEqBandsStore.getState().filters[0].frequency).toBe(1234)
    const q = screen.getAllByRole('spinbutton', { name: 'Q' })[0]
    fireEvent.change(q, { target: { value: '0.2' } })
    fireEvent.blur(q)
    expect(useEqBandsStore.getState().filters[0].q).toBe(0.2)
    fireEvent.click(screen.getAllByRole('checkbox')[0])
    expect(useEqBandsStore.getState().filters[0].enabled).toBe(false)
  })

  it('updates coordinates on resize and releases its observer', () => {
    const { container, unmount } = render(<PEQGraph />)

    act(() => {
      resize(320)
    })

    expect(container.querySelector('svg')).toHaveAttribute('viewBox', '0 0 320 200')

    act(() => {
      resize(840)
    })

    expect(container.querySelector('svg')).toHaveAttribute('viewBox', '0 0 840 200')

    unmount()

    expect(disconnect).toHaveBeenCalledOnce()
  })
})
