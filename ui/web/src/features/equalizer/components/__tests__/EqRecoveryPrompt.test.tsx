import { render } from '../../../../../tests/test-utils'
import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react'
import { AxiosError } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { EqRecoveryPrompt } from '../EqRecoveryPrompt'

const mocks = vi.hoisted(() => ({
  read: vi.fn(), recovery: vi.fn(), claim: vi.fn(), finish: vi.fn(), release: vi.fn(), dismiss: vi.fn(),
  get: vi.fn(), post: vi.fn(), current: true,
}))
vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get: mocks.get, post: mocks.post } }))
vi.mock('@/shared/live/ownership', () => ({ captureOwnership: () => ({}), isCurrentOwnership: () => mocks.current }))
vi.mock('../../eq-recovery', () => ({ readLegacyEqSource: mocks.read, recoveryFor: mocks.recovery, claimRecovery: mocks.claim, finishRecovery: mocks.finish, releaseRefusedRecovery: mocks.release, dismissRecovery: mocks.dismiss }))
vi.mock('@/features/settings/audio-preference-payload', () => ({ validateAudioPreferencePayload: (value: unknown) => value }))

const source = { bands: 'original band bytes', processing: null }
const claim = { account: 'listener-one', key: 'stable-key', name: 'Recovered browser EQ', payload: { masterGain: -4 } }
function httpError(status: number, reason?: string) {
  return new AxiosError('Request failed', undefined, undefined, undefined, { status, data: { error: { code: 'conflict', message: 'Please choose another name.', details: { reason } } } } as never)
}

beforeEach(() => {
  vi.resetAllMocks()
  mocks.current = true
  mocks.read.mockReturnValue(source)
  mocks.recovery.mockResolvedValue({ source, accepted: null, payload: claim.payload })
  mocks.get.mockResolvedValue({ status: 204, data: '' })
  mocks.claim.mockResolvedValue(claim)
  mocks.post.mockResolvedValue({})
  mocks.finish.mockResolvedValue(undefined)
  mocks.dismiss.mockResolvedValue(undefined)
  mocks.release.mockResolvedValue(undefined)
})
afterEach(cleanup)

async function openOffer() {
  render(<EqRecoveryPrompt userPublicId="listener-one" />)
  return screen.findByRole('button', { name: 'Save profile' })
}

describe('EqRecoveryPrompt', () => {
  it('retains a failed accepted request and retries its stable operation', async () => {
    mocks.post.mockRejectedValueOnce(new Error('Network unavailable')).mockResolvedValueOnce({})
    fireEvent.click(await openOffer())
    expect(await screen.findByRole('status')).toHaveTextContent('Your browser settings are still available')
    expect(screen.getByLabelText('Profile name')).toBeDisabled()
    expect(screen.queryByRole('button', { name: 'Discard recovery offer' })).not.toBeInTheDocument()
    expect(mocks.finish).not.toHaveBeenCalled()
    fireEvent.click(screen.getByRole('button', { name: 'Save profile' }))
    await waitFor(() => expect(mocks.finish).toHaveBeenCalledWith('listener-one', source, 'stable-key'))
    expect(mocks.post.mock.calls[0]).toEqual(mocks.post.mock.calls[1])
  })

  it('loads an accepted operation without comparing against changed remote preferences', async () => {
    mocks.recovery.mockResolvedValue({ source, accepted: claim, payload: claim.payload })
    await openOffer()
    expect(mocks.get).not.toHaveBeenCalled()
    expect(screen.getByLabelText('Profile name')).toBeDisabled()
  })

  it('records an explicit decline and keeps Later reversible', async () => {
    await openOffer()
    fireEvent.click(screen.getByRole('button', { name: 'Later' }))
    expect(mocks.dismiss).not.toHaveBeenCalled()
    cleanup()
    await openOffer()
    fireEvent.click(screen.getByRole('button', { name: 'Discard recovery offer' }))
    await waitFor(() => expect(mocks.dismiss).toHaveBeenCalledWith('listener-one', source))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  })

  it('offers retry when local recovery storage cannot be read', async () => {
    mocks.recovery.mockRejectedValueOnce(new Error('IndexedDB unavailable'))
    render(<EqRecoveryPrompt userPublicId="listener-one" />)
    expect(await screen.findByRole('status')).toHaveTextContent('Could not check your saved browser EQ')
    expect(mocks.post).not.toHaveBeenCalled()
    fireEvent.click(screen.getByRole('button', { name: 'Retry' }))
    expect(await screen.findByRole('button', { name: 'Save profile' })).toBeEnabled()
  })

  it('suppresses an offer already claimed by another account', async () => {
    mocks.recovery.mockResolvedValue(null)
    render(<EqRecoveryPrompt userPublicId="listener-one" />)
    await waitFor(() => expect(mocks.recovery).toHaveBeenCalled())
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(mocks.get).not.toHaveBeenCalled()
  })

  it('acknowledges a successful request only for its original account after ownership changes', async () => {
    let finishRequest!: (value: unknown) => void
    mocks.post.mockImplementation(() => new Promise(resolve => { finishRequest = resolve }))
    fireEvent.click(await openOffer())
    await waitFor(() => expect(mocks.post).toHaveBeenCalled())
    mocks.current = false
    finishRequest({})
    await Promise.resolve()
    expect(mocks.finish).toHaveBeenCalledWith('listener-one', source, 'stable-key')
  })

  it('releases definitive name conflicts so the listener can rename before trying again', async () => {
    mocks.post.mockRejectedValueOnce(httpError(409, 'eq_profile_name_conflict'))
    fireEvent.click(await openOffer())
    expect(await screen.findByRole('status')).toHaveTextContent('Please choose another name.')
    expect(mocks.release).toHaveBeenCalledWith('listener-one', source, 'stable-key')
    expect(screen.getByLabelText('Profile name')).toBeEnabled()
    expect(screen.getByRole('button', { name: 'Discard recovery offer' })).toBeEnabled()
  })

  it('keeps the offer available when recording a decline fails', async () => {
    mocks.dismiss.mockRejectedValueOnce(new Error('Storage failed'))
    await openOffer()
    fireEvent.click(screen.getByRole('button', { name: 'Discard recovery offer' }))
    expect(await screen.findByRole('status')).toHaveTextContent('Could not record your choice')
    expect(screen.getByRole('button', { name: 'Save profile' })).toBeEnabled()
  })

  it('acknowledges a deleted idempotent recovery without recreating the profile', async () => {
    mocks.post.mockRejectedValueOnce(httpError(409, 'eq_recovery_deleted'))
    fireEvent.click(await openOffer())
    await waitFor(() => expect(mocks.finish).toHaveBeenCalledWith('listener-one', source, 'stable-key'))
    expect(mocks.release).not.toHaveBeenCalled()
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  })

  it('dismisses a candidate already identical to the saved account preference', async () => {
    mocks.get.mockResolvedValue({ data: { data: { payload: claim.payload } } })
    render(<EqRecoveryPrompt userPublicId="listener-one" />)
    await waitFor(() => expect(mocks.dismiss).toHaveBeenCalledWith('listener-one', source))
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(mocks.claim).not.toHaveBeenCalled()
  })

})
