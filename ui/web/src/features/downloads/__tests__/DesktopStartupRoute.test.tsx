import { act, cleanup, fireEvent, render, screen } from '@testing-library/react'
import { Link, MemoryRouter, Route, Routes } from 'react-router-dom'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { DesktopStartupRoute } from '../offline/DesktopStartupRoute'
import { probeServerLiveness } from '@/features/player/services/server-liveness'

vi.mock('@/features/player/services/server-liveness', () => ({
  probeServerLiveness: vi.fn(),
}))

const probe = vi.mocked(probeServerLiveness)

beforeEach(() => {
  probe.mockReset()
})

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
})

function renderRoutes(entry = '/') {
  return render(
    <MemoryRouter initialEntries={[entry]}>
      <Routes>
        <Route element={<DesktopStartupRoute />}>
          <Route path="/" element={<p>Library home</p>} />
          <Route path="/login" element={<Link to="/downloads/play/DownloadPublicId00001">Play a download</Link>} />
          <Route path="/downloads/play/:downloadId" element={<p>A playing download</p>} />
          <Route path="/downloads" element={<p>Downloads destination</p>} />
        </Route>
      </Routes>
    </MemoryRouter>,
  )
}

describe('DesktopStartupRoute', () => {
  it('opens the downloads page by itself when the server cannot be reached at start', async () => {
    vi.stubGlobal('BaanderElectron', { downloads: {} })
    probe.mockResolvedValue('down')
    renderRoutes('/')
    expect(await screen.findByText('Downloads destination')).toBeInTheDocument()
    expect(probe).toHaveBeenCalledOnce()
  })

  it('leaves a download open that was opened before the probe answered', async () => {
    vi.stubGlobal('BaanderElectron', { downloads: {} })
    let answer: (liveness: 'down') => void = () => undefined
    probe.mockReturnValue(new Promise(resolve => { answer = resolve }))
    renderRoutes('/login')
    fireEvent.click(await screen.findByRole('link', { name: 'Play a download' }))

    await act(async () => answer('down'))
    expect(screen.getByText('A playing download')).toBeInTheDocument()
  })

  it('keeps the requested page when the server is up', async () => {
    vi.stubGlobal('BaanderElectron', { downloads: {} })
    probe.mockResolvedValue('up')
    renderRoutes('/')
    expect(await screen.findByText('Library home')).toBeInTheDocument()
    expect(screen.queryByText('Downloads destination')).not.toBeInTheDocument()
  })

  it('does not probe or redirect in a browser without the downloads bridge', async () => {
    renderRoutes('/')
    expect(await screen.findByText('Library home')).toBeInTheDocument()
    expect(probe).not.toHaveBeenCalled()
  })
})
