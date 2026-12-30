import { act, render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { SidebarEditor } from '@/features/layout/components/SidebarEditor'
import { ALL_SCHEMAS } from '@/features/layout/schemas'
import { SIDEBAR_ICONS } from '@/features/layout/schemas/icons'
import { useSidebarStore } from '@/features/layout/stores/sidebar-store'
import { useMediaModeStore } from '@/features/layout/stores/media-mode-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { TestThemeProvider } from '../../TestThemeProvider'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), put: vi.fn(), delete: vi.fn() },
}))

vi.mock('@/features/library/hooks/use-libraries', () => ({ useLibraries: () => ({ data: [] }) }))

const get = vi.mocked(AXIOS_INSTANCE.get)
const put = vi.mocked(AXIOS_INSTANCE.put)
const reset = vi.mocked(AXIOS_INSTANCE.delete)

/** The server's sidebars, by the path they are read from and saved to. */
const stored = new Map<string, unknown>()
const storedAt = (url: string) => stored.get(url) ?? ALL_SCHEMAS[url.split('/').at(-1) as keyof typeof ALL_SCHEMAS]
const answer = (schema: unknown) => ({ data: { data: schema } })

beforeEach(() => {
  vi.resetAllMocks()
  Element.prototype.scrollIntoView = vi.fn()
  useSidebarStore.setState(useSidebarStore.getInitialState(), true)
  useMediaModeStore.getState().setActiveMedia('music')
  stored.clear()
  get.mockImplementation(async (url) => answer(storedAt(url)))
  put.mockImplementation(async (url, body) => {
    stored.set(url, { ...storedAt(url) as object, ...body as object })
    return answer(storedAt(url))
  })
})

async function openEditor() {
  const user = userEvent.setup()
  render(
    <TestThemeProvider>
      <button type="button" onClick={() => useSidebarStore.getState().setEditorOpen(true)}>Edit sidebar</button>
      <SidebarEditor />
    </TestThemeProvider>,
  )
  await user.click(screen.getByRole('button', { name: 'Edit sidebar' }))
  return user
}

const editor = () => screen.getByRole('dialog', { name: 'Customize sidebar' })
const button = (name: string) => within(editor()).getByRole('button', { name })

async function chooseType(user: ReturnType<typeof userEvent.setup>, name: string) {
  act(() => screen.getByRole('combobox', { name: 'Type' }).focus())
  await user.keyboard('{Enter}')
  await user.click(await screen.findByRole('option', { name }))
}

async function chooseMedia(user: ReturnType<typeof userEvent.setup>, name: string) {
  act(() => screen.getByRole('combobox', { name: 'Media type' }).focus())
  await user.keyboard('{Enter}')
  await user.click(await screen.findByRole('option', { name }))
}

describe('the sidebar editor', () => {
  it('offers no sidebar for a media type that the member has no library for', async () => {
    const user = await openEditor()
    act(() => screen.getByRole('combobox', { name: 'Media type' }).focus())
    await user.keyboard('{Enter}')

    expect(await screen.findByRole('option', { name: 'Concerts' })).toBeInTheDocument()
    expect(screen.queryByRole('option', { name: 'Reading' })).toBeNull()
    expect(screen.queryByRole('option', { name: 'Audiobooks' })).toBeNull()
  })

  it('starts each opening from the current sections, and an old save cannot close a reopened editor', async () => {
    let finish!: (value: unknown) => void
    put.mockReturnValueOnce(new Promise((resolve) => { finish = resolve }))
    const user = await openEditor()
    await user.click(await screen.findByRole('button', { name: 'Remove Radio' }))
    await user.click(button('Save changes'))
    expect(put).toHaveBeenCalledTimes(1)

    act(() => useSidebarStore.getState().setEditorOpen(false))
    act(() => {
      useSidebarStore.getState().setSchema('music', {
        mediaType: 'music',
        sections: [{ id: 'custom', label: 'Fresh schema', type: 'navigation', items: [] }],
      })
      useSidebarStore.getState().setEditorOpen(true)
    })
    expect(screen.getByText('Fresh schema')).toBeInTheDocument()

    await act(async () => {
      finish({ data: {} })
      await Promise.resolve()
    })
    expect(useSidebarStore.getState().isEditorOpen).toBe(true)
  })

  it('closes with Escape and gives the focus back to what opened it', async () => {
    const user = await openEditor()
    expect(editor()).toContainElement(document.activeElement as HTMLElement)

    await user.keyboard('{Escape}')

    expect(screen.queryByRole('dialog')).toBeNull()
    await waitFor(() => expect(screen.getByRole('button', { name: 'Edit sidebar' })).toHaveFocus())
  })

  it('offers no sections until the server has answered, and none when it fails', async () => {
    let fail!: (reason: unknown) => void
    get.mockReturnValueOnce(new Promise((_, reject) => { fail = reject }))
    const user = await openEditor()
    expect(screen.getByRole('status', { name: 'Loading the sidebar' })).toBeInTheDocument()
    expect(screen.queryByText('Quick Jump')).toBeNull()
    expect(screen.queryByRole('button', { name: 'Save changes' })).toBeNull()

    await act(async () => { fail(new Error('Offline')) })

    expect(screen.getByRole('alert')).toHaveTextContent('The sidebar could not be loaded.')
    expect(screen.queryByText('Quick Jump')).toBeNull()
    expect(screen.queryByRole('button', { name: 'Save changes' })).toBeNull()

    await user.click(button('Try again'))

    expect(await screen.findByText('Quick Jump')).toBeInTheDocument()
    expect(screen.queryByRole('alert')).toBeNull()
  })

  it('marks Downloads as an entry of the desktop app and keeps it on saving', async () => {
    const user = await openEditor()
    const downloads = (await screen.findByText('Downloads')).parentElement as HTMLElement
    expect(within(downloads).getByText('Desktop app only')).toBeInTheDocument()

    await user.click(button('Remove Party rooms'))
    await user.click(button('Save changes'))

    expect(put.mock.calls[0][0]).toBe('/api/user/sidebar-config/music')
    const { sections } = put.mock.calls[0][1] as typeof ALL_SCHEMAS.music
    expect(sections.at(-1)?.items.map((item) => item.config.route)).toEqual(['/downloads'])
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('keeps a section that the member emptied, here and in the store', async () => {
    const user = await openEditor()
    await user.click(await screen.findByRole('button', { name: 'Remove Party rooms' }))
    await user.click(button('Remove Downloads'))
    await user.click(button('Save changes'))

    const emptied = { id: 'music-yours', label: 'Yours', type: 'navigation', items: [] }
    expect((put.mock.calls[0][1] as typeof ALL_SCHEMAS.music).sections.at(-1)).toEqual(emptied)
    expect(useSidebarStore.getState().schemas.music.sections.at(-1)).toEqual(emptied)

    await user.click(screen.getByRole('button', { name: 'Edit sidebar' }))
    expect(screen.getByRole('button', { name: /^Yours/ })).toHaveTextContent('Yours0')
    expect(screen.queryByText('Party rooms')).toBeNull()
  })

  it('moves an item, whose buttons say which one it is', async () => {
    const user = await openEditor()
    expect(await screen.findByRole('button', { name: 'Move Albums up' })).toBeDisabled()

    await user.click(button('Move Artists up'))
    await user.click(button('Save changes'))

    const library = (put.mock.calls[0][1] as typeof ALL_SCHEMAS.music).sections[1]
    expect(library.items.map((item) => item.label)).toEqual(['Artists', 'Albums', 'Songs', 'Genres'])
  })

  it('loads the sections of another media type without changing the page', async () => {
    const user = await openEditor()
    await screen.findByText('Quick Jump')
    expect(screen.getByRole('combobox', { name: 'Media type' })).toHaveTextContent('Music')

    await chooseMedia(user, 'Movies')

    expect(await screen.findByText('Directors')).toBeInTheDocument()
    expect(get).toHaveBeenLastCalledWith('/api/user/sidebar-config/movies', expect.anything())
    expect(useMediaModeStore.getState().activeMedia).toBe('music')

    await user.click(button('Remove Directors'))
    await user.click(button('Save changes'))
    expect(put.mock.calls[0][0]).toBe('/api/user/sidebar-config/movies')
  })

  it('asks before it leaves a media type with unsaved edits', async () => {
    const user = await openEditor()
    await user.click(await screen.findByRole('button', { name: 'Remove Radio' }))

    await chooseMedia(user, 'Movies')
    expect(screen.getByRole('alert')).toHaveTextContent('Your changes to Music are not saved.')
    await waitFor(() => expect(button('Keep editing')).toHaveFocus())
    await user.click(button('Keep editing'))
    expect(screen.queryByRole('alert')).toBeNull()
    expect(screen.queryByText('Radio')).toBeNull()

    await chooseMedia(user, 'Movies')
    await user.click(button('Discard changes'))
    expect(await screen.findByText('Directors')).toBeInTheDocument()

    await chooseMedia(user, 'Music')
    expect(await screen.findByText('Radio')).toBeInTheDocument()
    expect(put).not.toHaveBeenCalled()
  })

  it('asks before Escape drops unsaved edits', async () => {
    const user = await openEditor()
    await user.click(await screen.findByRole('button', { name: 'Remove Radio' }))

    await user.keyboard('{Escape}')
    expect(button('Keep editing')).toHaveFocus()
    await user.keyboard('{Escape}')
    expect(screen.queryByRole('alert')).toBeNull()
    expect(editor()).toBeInTheDocument()

    await user.keyboard('{Escape}')
    await user.click(button('Discard changes'))
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('drops the question with the edits it asked about', async () => {
    reset.mockResolvedValueOnce(answer(ALL_SCHEMAS.music))
    const user = await openEditor()
    await user.click(await screen.findByRole('button', { name: 'Remove Radio' }))
    await user.keyboard('{Escape}')
    expect(screen.getByRole('alert')).toBeInTheDocument()

    await user.click(button('Reset'))
    expect(await screen.findByText('Radio')).toBeInTheDocument()
    expect(screen.queryByRole('alert')).toBeNull()

    await user.click(button('Remove Radio'))
    expect(screen.queryByRole('alert')).toBeNull()
  })

  it('keeps the focus at the place of a removed item', async () => {
    const user = await openEditor()
    const first = await screen.findByRole('button', { name: 'Remove Artists' })
    act(() => first.focus())

    await user.keyboard('{Enter}')
    expect(button('Remove Songs')).toHaveFocus()
    await user.click(button('Remove Genres'))
    expect(button('Remove Songs')).toHaveFocus()

    await user.keyboard('{Enter}')
    expect(button('Remove Albums')).toHaveFocus()
    await user.keyboard('{Enter}')
    expect(button('Add item to Library')).toHaveFocus()
  })

  it('keeps the focus on a moved item, on its other button at the end', async () => {
    const user = await openEditor()
    const first = await screen.findByRole('button', { name: 'Move Albums down' })
    act(() => first.focus())

    await user.keyboard('{Enter}{Enter}')
    expect(button('Move Albums down')).toHaveFocus()
    await user.keyboard('{Enter}')
    expect(button('Move Albums down')).toBeDisabled()
    expect(button('Move Albums up')).toHaveFocus()
  })

  it('returns the focus to "Add item" after an item was added or the form was cancelled', async () => {
    const user = await openEditor()
    await user.click(await screen.findByRole('button', { name: 'Add item to Discover' }))
    await user.click(button('Cancel'))
    expect(button('Add item to Discover')).toHaveFocus()

    await user.keyboard('{Enter}')
    await user.type(screen.getByPlaceholderText('Label'), 'Charts')
    await user.click(button('Add'))
    expect(button('Remove Charts')).toBeInTheDocument()
    expect(button('Add item to Discover')).toHaveFocus()
  })

  it.each(['Page link', 'Smart filter'])('stores a %s only with a route', async (type) => {
    const user = await openEditor()
    await user.click(await screen.findByRole('button', { name: 'Add item to Discover' }))
    await user.type(screen.getByPlaceholderText('Label'), 'Charts')
    await chooseType(user, type)
    const route = screen.getByPlaceholderText(/^Route/)
    await user.clear(route)
    await user.type(route, '   ')
    expect(button('Add')).toBeDisabled()

    await user.type(route, '/music/charts ')
    await user.click(button('Add'))
    await user.click(button('Save changes'))

    const discover = (put.mock.calls[0][1] as typeof ALL_SCHEMAS.music).sections[3]
    expect(discover.items.at(-1)).toMatchObject({ label: 'Charts', config: { route: '/music/charts' } })
    // Typed key by key, it takes 1.4 seconds alone and more than the usual limit of 5 beside other work.
  }, 20_000)

  it('asks for no route of a panel action', async () => {
    const user = await openEditor()
    await user.click(await screen.findByRole('button', { name: 'Add item to Discover' }))
    await user.type(screen.getByPlaceholderText('Label'), 'Queue')
    await user.clear(screen.getByPlaceholderText(/^Route/))
    await chooseType(user, 'Panel action')

    expect(screen.queryByPlaceholderText(/^Route/)).toBeNull()
    expect(button('Add')).toBeEnabled()
  })

  it('says that a save failed and keeps the edits', async () => {
    put.mockRejectedValueOnce(new Error('Offline'))
    const user = await openEditor()
    await user.click(await screen.findByRole('button', { name: 'Remove Radio' }))
    await user.click(button('Save changes'))

    expect(await screen.findByRole('alert')).toHaveTextContent('The sidebar could not be saved. Try again.')
    expect(screen.queryByText('Radio')).toBeNull()
    expect(button('Save changes')).toBeEnabled()
  })

  it('offers each icon once', () => {
    const icons = Object.values(SIDEBAR_ICONS)
    expect(new Set(icons).size).toBe(icons.length)
  })
})
