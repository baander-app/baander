import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AxiosError, AxiosHeaders } from 'axios'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { customInstance } from '@/shared/api-client/axios-instance'
import type { PartyOverviewResource, PartyRoomResource } from '@/shared/api-client/gen/endpoints'
import { render } from '../../../../../tests/test-utils'
import { AdminPartiesPage } from '../AdminPartiesPage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: {},
  customInstance: vi.fn(),
}))

const request = vi.mocked(customInstance)

const WATCH_PARTY: PartyOverviewResource = {
  publicId: 'WatchPartyPublicId001',
  kind: 'watch_party',
  hostUserId: 'AnnaPublicIdentity001',
  hostName: 'Anna',
  roomId: null,
  roomName: null,
  currentItem: {
    publicId: 'QueueItemPublicId0001',
    mediaKind: 'video',
    mediaId: 'EpisodePublicIdent001',
    title: 'The Long Night',
    subtitle: 'Northern Lights',
  },
  playbackState: 'playing',
  members: [
    { userId: 'AnnaPublicIdentity001', name: 'Anna', role: 'host', state: 'following', joinedAt: '2026-12-13T19:00:00+00:00' },
    { userId: 'BenPublicIdentity0001', name: 'Ben', role: 'member', state: 'stepped_out', joinedAt: '2026-12-13T19:02:00+00:00' },
    { userId: 'KenjiPublicIdentity01', name: 'けんじ', role: 'member', state: 'away', joinedAt: '2026-12-13T19:05:00+00:00' },
  ],
  maxMembers: 10,
  startedAt: '2026-12-13T19:00:00+00:00',
  endedAt: null,
  endedByAdministrator: false,
  runningSeconds: 4325,
  transcodeSlotsInUse: 2,
}

const JAM: PartyOverviewResource = {
  publicId: 'JamPublicIdentity0001',
  kind: 'jam',
  hostUserId: null,
  hostName: null,
  roomId: null,
  roomName: null,
  currentItem: null,
  playbackState: 'stopped',
  members: [
    { userId: 'DeePublicIdentity0001', name: 'Dee', role: 'member', state: 'following', joinedAt: '2026-12-13T20:00:00+00:00' },
  ],
  maxMembers: 4,
  startedAt: '2026-12-13T20:00:00+00:00',
  endedAt: null,
  endedByAdministrator: false,
  runningSeconds: 59,
  transcodeSlotsInUse: 0,
}

const FRIDAY_FILMS: PartyRoomResource = {
  publicId: 'roomFridayFilms000001',
  name: 'Friday films',
  ownerUserId: 'AnnaPublicIdentity001',
  ownerName: 'Anna',
  runningPartyId: 'WatchPartyPublicId001',
  createdAt: '2026-12-01T18:00:00+00:00',
  updatedAt: '2026-12-01T18:00:00+00:00',
}

const SUNDAY_JAMS: PartyRoomResource = {
  publicId: 'roomSundayJams0000001',
  name: 'Sunday jams',
  ownerUserId: 'DeePublicIdentity0001',
  ownerName: 'Dee',
  runningPartyId: null,
  createdAt: '2026-12-02T18:00:00+00:00',
  updatedAt: '2026-12-02T18:00:00+00:00',
}

/** The fake server's running parties; ending or removing changes them as the server would. */
let parties: PartyOverviewResource[]
/** The fake server's party rooms; deleting one also takes it off the party that ran in it. */
let rooms: PartyRoomResource[]
let listFailure: Error | null
let actionFailure: AxiosError | null

function notFound(message: string) {
  const config = { headers: new AxiosHeaders() }

  return new AxiosError('Request failed with status code 404', 'ERR_BAD_REQUEST', config, undefined, {
    data: { error: { code: 404, message } },
    status: 404,
    statusText: 'Not Found',
    headers: {},
    config,
  })
}

function serve() {
  request.mockImplementation(async (url: string, options: { method?: string }) => {
    const method = options.method ?? 'GET'
    if (method === 'GET' && url === '/api/admin/parties') {
      if (listFailure) throw listFailure

      return { data: parties }
    }
    if (method === 'GET' && url === '/api/admin/party-rooms') {
      return { data: rooms }
    }
    const room = /^\/api\/admin\/party-rooms\/([^/]+)$/.exec(url)
    if (method === 'DELETE' && room) {
      if (actionFailure) throw actionFailure
      rooms = rooms.filter((candidate) => candidate.publicId !== room[1])
      parties = parties.map((party) => party.roomId === room[1] ? { ...party, roomId: null, roomName: null } : party)

      return undefined
    }
    const member = /^\/api\/admin\/parties\/([^/]+)\/members\/([^/]+)$/.exec(url)
    if (method === 'DELETE' && member) {
      if (actionFailure) throw actionFailure
      parties = parties.map((party) => party.publicId !== member[1]
        ? party
        : { ...party, members: party.members.filter((candidate) => candidate.userId !== member[2]) })

      return undefined
    }
    const party = /^\/api\/admin\/parties\/([^/]+)$/.exec(url)
    if (method === 'DELETE' && party) {
      if (actionFailure) throw actionFailure
      parties = parties.filter((candidate) => candidate.publicId !== party[1])

      return undefined
    }

    throw new Error(`Unexpected ${method} ${url}`)
  })
}

function calls(method: string, url: string) {
  return request.mock.calls.filter(([calledUrl, options]) =>
    calledUrl === url && ((options as { method?: string }).method ?? 'GET') === method)
}

function renderPage() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false }, mutations: { retry: false } } })

  return render(
    <QueryClientProvider client={client}>
      <AdminPartiesPage />
    </QueryClientProvider>,
  )
}

async function partyCard(kind: string) {
  return (await screen.findByRole('heading', { name: kind })).closest('section') as HTMLElement
}

async function roomsSection() {
  return screen.findByRole('region', { name: 'Party rooms' })
}

function fact(card: HTMLElement, label: string) {
  const term = within(card).getByText(label, { selector: 'dt' })

  return term.nextElementSibling as HTMLElement
}

describe('AdminPartiesPage', () => {
  beforeEach(() => {
    parties = [WATCH_PARTY, JAM]
    rooms = []
    listFailure = null
    actionFailure = null
    request.mockReset()
    serve()
  })

  afterEach(() => {
    cleanup()
  })

  it('lists each running party with its host, kind, current item, members, running time and transcode slots', async () => {
    renderPage()

    const watchParty = await partyCard('Watch party')
    expect(fact(watchParty, 'Host')).toHaveTextContent('Anna')
    expect(fact(watchParty, 'Playback')).toHaveTextContent('Playing')
    expect(fact(watchParty, 'Running for')).toHaveTextContent('01:12:05')
    expect(fact(watchParty, 'Members')).toHaveTextContent('3 of 10')
    expect(fact(watchParty, 'Transcode slots')).toHaveTextContent('2')
    expect(within(watchParty).getByText('The Long Night')).toBeInTheDocument()
    expect(within(watchParty).getByText('Northern Lights')).toBeInTheDocument()
    const members = within(within(watchParty).getByRole('list', { name: 'Members' })).getAllByRole('listitem')
    expect(members.map((row) => row.textContent)).toEqual([
      expect.stringMatching(/^Anna.*Host.*Following/),
      expect.stringMatching(/^Ben.*Member.*Stepped out/),
      expect.stringMatching(/^けんじ.*Member.*Away/),
    ])
    expect(within(watchParty).getByText('けんじ')).toHaveAttribute('lang', 'ja')

    const jam = await partyCard('Jam')
    expect(fact(jam, 'Host')).toHaveTextContent('Nobody')
    expect(fact(jam, 'Playback')).toHaveTextContent('Stopped')
    expect(fact(jam, 'Running for')).toHaveTextContent('00:59')
    expect(fact(jam, 'Members')).toHaveTextContent('1 of 4')
    expect(within(jam).getByText('Nothing is playing.')).toBeInTheDocument()
  })

  it('names the room a party runs in', async () => {
    parties = [{ ...WATCH_PARTY, roomId: FRIDAY_FILMS.publicId, roomName: 'Friday films' }, JAM]
    renderPage()

    expect(fact(await partyCard('Watch party'), 'Room')).toHaveTextContent('Friday films')
    expect(fact(await partyCard('Jam'), 'Room')).toHaveTextContent('None')
  })

  it('lists every party room with its owner and whether a party runs in it', async () => {
    rooms = [FRIDAY_FILMS, SUNDAY_JAMS]
    renderPage()

    const section = await roomsSection()
    const rows = await within(section).findAllByRole('listitem')
    expect(rows.map((row) => row.textContent)).toEqual([
      expect.stringMatching(/^Friday films.*Owner.*Anna.*Party.*Running/),
      expect.stringMatching(/^Sunday jams.*Owner.*Dee.*Party.*Waiting/),
    ])
  })

  it('deletes a room only after confirmation, then refreshes the rooms and the parties', async () => {
    const user = userEvent.setup()
    rooms = [FRIDAY_FILMS, SUNDAY_JAMS]
    parties = [{ ...WATCH_PARTY, roomId: FRIDAY_FILMS.publicId, roomName: 'Friday films' }, JAM]
    renderPage()
    const section = await roomsSection()

    await user.click(await within(section).findByRole('button', { name: 'Delete the room Friday films' }))
    const dialog = await screen.findByRole('dialog', { name: 'Delete this room?' })
    expect(within(dialog).getByText('Friday films')).toBeInTheDocument()
    expect(within(dialog).getByText(/the recaps of its past parties are deleted with it/)).toBeInTheDocument()
    await user.click(within(dialog).getByRole('button', { name: 'Cancel' }))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(calls('DELETE', '/api/admin/party-rooms/roomFridayFilms000001')).toHaveLength(0)

    await user.click(within(section).getByRole('button', { name: 'Delete the room Friday films' }))
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Delete room' }))

    await waitFor(() => expect(within(section).queryByText('Friday films')).not.toBeInTheDocument())
    expect(calls('DELETE', '/api/admin/party-rooms/roomFridayFilms000001')).toHaveLength(1)
    expect(within(section).getByText('Sunday jams')).toBeInTheDocument()
    await waitFor(async () => expect(fact(await partyCard('Watch party'), 'Room')).toHaveTextContent('None'))
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('keeps the room confirmation open with the reason when the server refuses the delete', async () => {
    const user = userEvent.setup()
    rooms = [FRIDAY_FILMS]
    actionFailure = notFound('No party room has the public ID.')
    renderPage()
    const section = await roomsSection()

    await user.click(await within(section).findByRole('button', { name: 'Delete the room Friday films' }))
    const dialog = await screen.findByRole('dialog', { name: 'Delete this room?' })
    await user.click(within(dialog).getByRole('button', { name: 'Delete room' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('The room was not deleted: No party room has the public ID.')
  })

  it('says when nobody has a party room', async () => {
    renderPage()

    expect(await within(await roomsSection()).findByText('Nobody has a party room.')).toBeInTheDocument()
  })

  it('ends a party only after confirmation, then refreshes the list', async () => {
    const user = userEvent.setup()
    renderPage()
    const watchParty = await partyCard('Watch party')

    await user.click(within(watchParty).getByRole('button', { name: 'End party' }))
    const dialog = await screen.findByRole('dialog', { name: 'End this party?' })
    await user.click(within(dialog).getByRole('button', { name: 'Cancel' }))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(calls('DELETE', '/api/admin/parties/WatchPartyPublicId001')).toHaveLength(0)

    const listReads = calls('GET', '/api/admin/parties').length
    await user.click(within(watchParty).getByRole('button', { name: 'End party' }))
    await user.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'End party' }))

    await waitFor(() => expect(screen.queryByRole('heading', { name: 'Watch party' })).not.toBeInTheDocument())
    expect(calls('DELETE', '/api/admin/parties/WatchPartyPublicId001')).toHaveLength(1)
    expect(calls('GET', '/api/admin/parties').length).toBeGreaterThan(listReads)
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
    expect(screen.getByRole('heading', { name: 'Jam' })).toBeInTheDocument()
  })

  it('removes a member only after confirmation, then refreshes the list', async () => {
    const user = userEvent.setup()
    renderPage()
    const watchParty = await partyCard('Watch party')

    await user.click(within(watchParty).getByRole('button', { name: 'Remove Ben from the party' }))
    const dialog = await screen.findByRole('dialog', { name: 'Remove a member' })
    expect(within(dialog).getByText('Ben')).toBeInTheDocument()
    expect(calls('DELETE', '/api/admin/parties/WatchPartyPublicId001/members/BenPublicIdentity0001')).toHaveLength(0)

    const listReads = calls('GET', '/api/admin/parties').length
    await user.click(within(dialog).getByRole('button', { name: 'Remove' }))

    await waitFor(() => expect(within(watchParty).queryByText('Ben')).not.toBeInTheDocument())
    expect(calls('DELETE', '/api/admin/parties/WatchPartyPublicId001/members/BenPublicIdentity0001')).toHaveLength(1)
    expect(calls('GET', '/api/admin/parties').length).toBeGreaterThan(listReads)
    expect(fact(watchParty, 'Members')).toHaveTextContent('2 of 10')
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument()
  })

  it('keeps the confirmation open with the reason when the server refuses the end', async () => {
    const user = userEvent.setup()
    actionFailure = notFound('No party has the public ID.')
    renderPage()
    const watchParty = await partyCard('Watch party')

    await user.click(within(watchParty).getByRole('button', { name: 'End party' }))
    const dialog = await screen.findByRole('dialog', { name: 'End this party?' })
    await user.click(within(dialog).getByRole('button', { name: 'End party' }))

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('The party was not ended: No party has the public ID.')
    expect(screen.getByRole('dialog', { name: 'End this party?' })).toBeInTheDocument()
  })

  it('shows an error with a retry when the list cannot be loaded, and an empty state when no party runs', async () => {
    const user = userEvent.setup()
    listFailure = new Error('Unavailable')
    renderPage()

    expect(await screen.findByRole('alert')).toHaveTextContent('The parties could not be loaded.')
    expect(screen.queryByText('No parties are running.')).not.toBeInTheDocument()

    listFailure = null
    parties = []
    await user.click(screen.getByRole('button', { name: 'Retry' }))

    expect(await screen.findByText('No parties are running.')).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('shows placeholders instead of the empty state while the list loads', () => {
    request.mockImplementation(() => new Promise(() => undefined))
    renderPage()

    expect(screen.getByLabelText('Loading parties')).toHaveAttribute('aria-busy', 'true')
    expect(screen.queryByText('No parties are running.')).not.toBeInTheDocument()
  })
})
