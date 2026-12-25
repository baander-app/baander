import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import MockAdapter from 'axios-mock-adapter'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { render } from '../../../../../tests/test-utils'
import { CountryPicker } from '../CountryPicker'
import { StarredStations } from '../StarredStations'
import { StationBrowser } from '../StationBrowser'
import { serveStations, station } from './radio-station-server'

vi.mock('@/features/auth/stores/auth-store', () => ({
  useAuthStore: { getState: () => ({ accessToken: null, refreshToken: null }) },
}))
vi.mock('@/shared/crypto/dpop-store', () => ({
  getDpopKeyPair: () => null,
  getDpopNonce: () => null,
  setDpopNonce: vi.fn(),
}))
vi.mock('@/shared/crypto/dpop-proof', () => ({ createDpopProof: vi.fn() }))
vi.mock('@/features/radio/hooks/use-radio-playback', () => ({
  useRadioPlayback: () => ({ start: vi.fn(), stop: vi.fn() }),
}))

const NEWS = station('dk0000000000000000001', 'Radio News')

describe('radio views whose reads fail', () => {
  let api: MockAdapter

  const serve = () => {
    api.reset()
    api.onGet('/api/radio/countries').reply(200, { data: [{ code: 'DK', name: 'Denmark', station_count: 1 }] })
    api.onGet('/api/radio/subscriptions').reply(200, { data: [{ countryCode: 'DK', sourceId: 'source000000000000001', lastSyncedAt: null }] })
    api.onGet('/api/radio/starred').reply(200, { data: [{ stationId: NEWS.publicId }] })
    serveStations(api, [NEWS])
  }
  const show = (view: React.ReactElement) => render(
    <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>
      {view}
    </QueryClientProvider>,
  )

  beforeEach(() => {
    api = new MockAdapter(AXIOS_INSTANCE)
    api.onAny().reply(500)
  })

  afterEach(() => api.restore())

  it('says that the countries failed to load, and marks the subscribed one once they have', async () => {
    show(<CountryPicker />)
    expect(await screen.findByRole('alert')).toHaveTextContent('Failed to load the countries')
    expect(screen.queryByText('No countries available.')).toBeNull()

    serve()
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))

    expect(await screen.findByRole('button', { name: /Denmark/, pressed: true })).toBeInTheDocument()
  })

  it('says that the stations failed to load, and names each station\'s buttons once they have', async () => {
    show(<StationBrowser />)
    await userEvent.type(screen.getByRole('textbox', { name: 'Search stations' }), 'News')
    expect(await screen.findByRole('alert')).toHaveTextContent('Failed to load the stations')
    expect(screen.queryByText('No stations found.')).toBeNull()

    serve()
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))

    expect(await screen.findByRole('button', { name: 'Play Radio News' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Star Radio News' })).toBeInTheDocument()
  })

  it('says that the starred stations failed to load', async () => {
    show(<StarredStations />)
    expect(await screen.findByRole('alert')).toHaveTextContent('Failed to load your starred stations')

    serve()
    await userEvent.click(screen.getByRole('button', { name: 'Retry' }))

    expect(await screen.findByRole('button', { name: 'Unstar Radio News' })).toBeInTheDocument()
  })
})
