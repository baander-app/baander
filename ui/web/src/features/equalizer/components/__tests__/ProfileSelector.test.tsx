import { act, cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { AxiosError, AxiosHeaders } from 'axios'
import { toast } from 'sonner'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { audioService } from '@/features/player/services/audio-service'
import { useEqProfilesStore } from '../../stores/eq-profiles-store'
import { captureEqSettings } from '../../stores/eq-settings'
import { ProfileSelector } from '../ProfileSelector'
import { EqProfileReconciler } from '../EqProfileReconciler'
import { useEqProcessingStore } from '../../stores/eq-processing-store'

vi.mock('@/features/player/services/audio-service', () => ({
  audioService: { getProcessor: vi.fn() },
}))

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn() },
}))

vi.mock('../OutputAssignmentsPanel', () => ({ OutputAssignmentsPanel: () => null }))
vi.mock('../../hooks/use-output-assignments', () => ({ useOutputAssignments: () => undefined }))
vi.mock('../ProfileExchangeControls', () => ({
  ProfileExchangeControls: ({ profile, onImport }: {
    profile: { payload: Record<string, unknown> | [] } | null
    onImport: (profile: { name: string; icon: 'custom'; payload: [] }) => Promise<void>
  }) => <>
    {profile && <div data-testid="export-profile">{JSON.stringify(profile.payload)}</div>}
    <button onClick={() => onImport({ name: 'Archived', icon: 'custom', payload: [] })}>Import archived profile</button>
  </>,
}))

vi.mock('sonner', () => ({
  toast: { success: vi.fn(), error: vi.fn(), warning: vi.fn() },
}))

function refusal(status: number, message: string): AxiosError {
  const config = { headers: new AxiosHeaders() }

  return new AxiosError(`Request failed with status code ${status}`, 'ERR_BAD_REQUEST', config, undefined, {
    data: { error: { code: status, message, details: { reason: 'eq_profile_limit', limit: 50 } } },
    status,
    statusText: 'Error',
    headers: {},
    config,
  })
}

const profile = {
  publicId: 'EqProfilePublicIdent1',
  name: 'Studio headphones',
  icon: 'headphones' as const,
  deviceId: 'audio-output:studio-headphones',
  payload: {},
  isDefault: false,
  sortOrder: 0,
  version: 1,
}

beforeEach(() => {
  vi.clearAllMocks()
  vi.mocked(audioService.getProcessor).mockReturnValue(null)
  useEqProfilesStore.setState(useEqProfilesStore.getInitialState(), true)
  useEqProfilesStore.getState().setProfiles([profile])
  vi.mocked(AXIOS_INSTANCE.get).mockResolvedValue({ data: { data: { profiles: [profile] } } })
  vi.mocked(AXIOS_INSTANCE.post).mockResolvedValue({ data: {} })
  vi.mocked(AXIOS_INSTANCE.put).mockResolvedValue({ data: { data: profile } })
  vi.mocked(AXIOS_INSTANCE.delete).mockResolvedValue({ data: {} })
})

afterEach(cleanup)

it('activates, saves and deletes a public profile while preserving its audio-output token', async () => {
  const user = userEvent.setup()
  render(<ProfileSelector />)

  await user.click(await screen.findByText('Studio headphones'))
  expect(AXIOS_INSTANCE.post).toHaveBeenCalledWith(`/api/user/eq-profiles/${profile.publicId}/activate`)
  expect(useEqProfilesStore.getState().activeProfileId).toBe(profile.publicId)
  expect(useEqProfilesStore.getState().profiles[0].deviceId).toBe(profile.deviceId)

  await user.click(screen.getByRole('button', { name: 'Save' }))
  await waitFor(() => expect(AXIOS_INSTANCE.put).toHaveBeenCalledWith(
    `/api/user/eq-profiles/${profile.publicId}`,
    expect.objectContaining({ payload: expect.any(Object) }),
  ))
  await user.click(screen.getByRole('button', { name: 'Del' }))
  await waitFor(() => expect(AXIOS_INSTANCE.delete).toHaveBeenCalledWith(`/api/user/eq-profiles/${profile.publicId}`))
  await waitFor(() => expect(useEqProfilesStore.getState().profiles).toEqual([]))
})

it('bounds the profile name and shows the server refusal instead of saving the profile locally', async () => {
  const user = userEvent.setup()
  vi.mocked(AXIOS_INSTANCE.post).mockRejectedValueOnce(refusal(409, 'A user may keep at most 50 EQ device profiles.'))
  render(<ProfileSelector />)
  await screen.findByText('Studio headphones')

  await user.click(screen.getByRole('button', { name: '+ New' }))
  const name = screen.getByPlaceholderText('Profile name')
  expect(name).toHaveAttribute('maxLength', '255')
  await user.type(name, 'One too many{Enter}')

  await waitFor(() => expect(toast.error).toHaveBeenCalledWith('A user may keep at most 50 EQ device profiles.'))
  expect(toast.warning).not.toHaveBeenCalled()
  expect(useEqProfilesStore.getState().profiles.map((stored) => stored.name)).toEqual(['Studio headphones'])
})

it('keeps the create form for retry when the server cannot be reached', async () => {
  const user = userEvent.setup()
  vi.mocked(AXIOS_INSTANCE.post).mockRejectedValueOnce(new AxiosError('Network Error', 'ERR_NETWORK'))
  render(<ProfileSelector />)
  await screen.findByText('Studio headphones')

  await user.click(screen.getByRole('button', { name: '+ New' }))
  await user.type(screen.getByPlaceholderText('Profile name'), 'Offline{Enter}')

  await waitFor(() => expect(toast.error).toHaveBeenCalled())
  expect(screen.getByPlaceholderText('Profile name')).toHaveValue('Offline')
  expect(useEqProfilesStore.getState().profiles.map((stored) => stored.name)).not.toContain('Offline')
})

it('retains a failed save as an explicit draft and sends its original baseline on retry', async () => {
  const user = userEvent.setup()
  vi.mocked(AXIOS_INSTANCE.put).mockRejectedValueOnce(new AxiosError('Network Error', 'ERR_NETWORK'))
  render(<ProfileSelector />)
  await user.click(screen.getByRole('button', { name: 'Save' }))
  await waitFor(() => expect(toast.error).toHaveBeenCalled())
  expect(screen.getByText('Unsaved draft')).toBeInTheDocument()
  expect(useEqProfilesStore.getState().profiles[0].version).toBe(1)
  await user.click(screen.getByRole('button', { name: 'Save' }))
  await waitFor(() => expect(AXIOS_INSTANCE.put).toHaveBeenLastCalledWith(
    `/api/user/eq-profiles/${profile.publicId}`,
    expect.objectContaining({ baselineRevision: 1, payload: expect.objectContaining({ schemaVersion: 1 }) }),
  ))
})

it('keeps playback and the list intact when activation or deletion is refused', async () => {
  const user = userEvent.setup()
  vi.mocked(AXIOS_INSTANCE.post).mockRejectedValueOnce(refusal(403, 'Profile unavailable'))
  vi.mocked(AXIOS_INSTANCE.delete).mockRejectedValueOnce(refusal(403, 'Profile unavailable'))
  render(<ProfileSelector />)
  await user.click(screen.getByRole('button', { name: 'Use Studio headphones' }))
  await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Profile unavailable'))
  expect(useEqProfilesStore.getState().activeProfileId).toBeNull()
  await user.click(screen.getByRole('button', { name: 'Del' }))
  await waitFor(() => expect(toast.error).toHaveBeenCalledTimes(2))
  expect(useEqProfilesStore.getState().profiles).toHaveLength(1)
})

it('keeps an unsupported profile exportable without activating its data', async () => {
  const user = userEvent.setup()
  const payload = { schemaVersion: 99, futureData: 'preserved' }
  useEqProfilesStore.getState().setProfiles([{ ...profile, payload }])
  render(<ProfileSelector />)
  await user.click(screen.getByRole('button', { name: 'Use Studio headphones' }))
  await waitFor(() => expect(toast.error).toHaveBeenCalledWith(
    'This profile cannot be played by this version. You can still export it.',
  ))
  expect(useEqProfilesStore.getState().activeProfileId).toBeNull()
  expect(screen.getByTestId('export-profile')).toHaveTextContent(JSON.stringify(payload))
})

it.each([false, true])('keeps a draft when an older save finishes after a winning revision (edited during request: %s)', async changed => {
  const user = userEvent.setup()
  let resolve!: (response: unknown) => void
  vi.mocked(AXIOS_INSTANCE.put).mockReturnValueOnce(new Promise(done => { resolve = done }))
  const original = { ...captureEqSettings(), masterGain: 2 }
  useEqProfilesStore.getState().editDraft(profile.publicId, original)
  render(<ProfileSelector />)
  await user.click(screen.getByRole('button', { name: 'Save' }))
  await waitFor(() => expect(AXIOS_INSTANCE.put).toHaveBeenCalled())
  const retained = changed ? { ...original, masterGain: 4 } : original
  act(() => {
    useEqProfilesStore.getState().updateProfile(profile.publicId, { version: 3, payload: { masterGain: 3 } })
    if (changed) useEqProfilesStore.getState().editDraft(profile.publicId, retained)
  })
  await act(async () => { resolve({ data: { data: { ...profile, version: 2, payload: original } } }) })
  expect(useEqProfilesStore.getState().profiles[0].version).toBe(3)
  expect(useEqProfilesStore.getState().drafts[profile.publicId]).toEqual({
    payload: retained, baselineRevision: 1,
  })
})


it('imports an empty historical payload through the explicit archive field', async () => {
  const user = userEvent.setup()
  vi.mocked(AXIOS_INSTANCE.post).mockResolvedValueOnce({ data: { data: { ...profile, publicId: 'archive', payload: [] } } })
  render(<ProfileSelector />)
  await user.click(screen.getByRole('button', { name: 'Import archived profile' }))
  expect(AXIOS_INSTANCE.post).toHaveBeenCalledWith('/api/user/eq-profiles/', {
    name: 'Archived', icon: 'custom', archivedLegacyPayload: [],
  })
  expect(useEqProfilesStore.getState().profiles.find(item => item.publicId === 'archive')?.payload).toEqual([])
})

it('resumes the complete newer draft after a save response replaces the playing settings', async () => {
  const user = userEvent.setup()
  const processor = {
    setCompression: vi.fn(),
    setMasterGain: vi.fn(),
    setNormalization: vi.fn(),
    setStereoWidth: vi.fn(),
    setCrossfeed: vi.fn(),
    setLoudnessContour: vi.fn(),
    rebuildChain: vi.fn(),
    updateEQBands: vi.fn(),
    updateParametricEQ: vi.fn(),
  }
  vi.mocked(audioService.getProcessor).mockReturnValue(processor as unknown as ReturnType<typeof audioService.getProcessor>)
  let finishSave!: (response: unknown) => void
  vi.mocked(AXIOS_INSTANCE.put).mockReturnValueOnce(new Promise(resolve => { finishSave = resolve }))
  render(<><EqProfileReconciler userPublicId="listener-one" /><ProfileSelector /></>)
  act(() => {
    useEqProfilesStore.getState().selectProfile(profile.publicId)
    useEqProcessingStore.getState().setMasterGain(2)
  })
  await user.click(screen.getByRole('button', { name: 'Save' }))
  await waitFor(() => expect(AXIOS_INSTANCE.put).toHaveBeenCalled())
  const savedPayload = vi.mocked(AXIOS_INSTANCE.put).mock.calls[0][1] as { payload: Record<string, unknown> }
  act(() => {
    useEqProcessingStore.getState().setMasterGain(4)
    useEqProcessingStore.getState().setStereoWidth(1.5)
  })
  const retained = useEqProfilesStore.getState().drafts[profile.publicId].payload
  await act(async () => {
    finishSave({ data: { data: { ...profile, version: 2, payload: savedPayload.payload } } })
  })
  expect(useEqProcessingStore.getState().masterGain).toBe(2)
  expect(useEqProfilesStore.getState().drafts[profile.publicId].payload).toEqual(retained)

  await act(async () => {
    useEqProcessingStore.getState().setMasterGain(6)
    useEqProcessingStore.getState().setStereoWidth(0.5)
  })
  expect(processor.setMasterGain).toHaveBeenLastCalledWith(2)
  expect(useEqProcessingStore.getState().stereoWidth).toBe(savedPayload.payload.stereoWidth)
  expect(useEqProfilesStore.getState().drafts[profile.publicId].payload).toEqual(retained)
  expect(toast.error).toHaveBeenCalledWith('Resume your retained draft before editing this profile.')

  await user.click(screen.getByRole('button', { name: 'Resume draft' }))
  expect(useEqProcessingStore.getState().masterGain).toBe(4)
  expect(useEqProcessingStore.getState().stereoWidth).toBe(1.5)
  act(() => { useEqProcessingStore.getState().setStereoWidth(1.2) })
  expect(useEqProfilesStore.getState().drafts[profile.publicId]).toMatchObject({
    payload: { masterGain: 4, stereoWidth: 1.2 },
    baselineRevision: 1,
  })
})
