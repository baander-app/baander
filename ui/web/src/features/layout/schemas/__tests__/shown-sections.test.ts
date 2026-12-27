import { describe, expect, it } from 'vitest'
import { ALL_SCHEMAS } from '..'
import { MEDIA_TYPES } from '../../stores/media-mode-store'
import type { SidebarItemData } from '../../stores/sidebar-store'
import type { SidebarSection } from '../types'
import { getSidebarIcon, SIDEBAR_ICONS } from '../icons'
import { shownSections } from '../shown-sections'

const MEMBER = { guest: false, downloads: false }
const GUEST = { guest: true, downloads: false }

const library: SidebarItemData = {
  id: 'orbit',
  type: 'page_link',
  label: 'Orbit',
  icon: '',
  config: { route: '/tv/shows?library=orbit' },
}

const entries = (section: SidebarSection | undefined) => section?.items.map(({ label, config }) => [label, config.route])
const labels = (sections: SidebarSection[]) => sections.map((section) => section.label)

describe('what the navigation shows of the stored sections', () => {
  it.each(MEDIA_TYPES)('ends with the party rooms in %s, without downloads that the browser does not have', (media) => {
    const yours = shownSections(ALL_SCHEMAS[media].sections, MEMBER).at(-1)

    expect(yours?.label).toBe('Yours')
    expect(entries(yours)).toEqual([['Party rooms', '/party/rooms']])
  })

  it('shows downloads where the app keeps them', () => {
    const yours = shownSections(ALL_SCHEMAS.music.sections, { guest: false, downloads: true }).at(-1)

    expect(entries(yours)).toEqual([['Party rooms', '/party/rooms'], ['Downloads', '/downloads']])
  })

  it('shows a guest the invitations in the place of the rooms, wherever that entry is stored', () => {
    const sections: SidebarSection[] = [{
      id: 'music-library',
      label: 'Library',
      type: 'navigation',
      items: [{ id: 'mine', type: 'page_link', label: 'My rooms', icon: 'users', config: { route: '/party/rooms' } }],
    }]

    expect(entries(shownSections(sections, GUEST)[0])).toEqual([['Party invitations', '/party/invitations']])
    expect(entries(sections[0])).toEqual([['My rooms', '/party/rooms']])
  })

  it('puts the TV libraries before "Yours", and at the end where that section is missing', () => {
    const { sections } = ALL_SCHEMAS.tv

    expect(labels(shownSections(sections, MEMBER, [library]))).toEqual(['Quick Jump', 'Library', 'TV libraries', 'Yours'])
    expect(labels(shownSections(sections.slice(0, 1), MEMBER, [library]))).toEqual(['Quick Jump', 'TV libraries'])
    expect(labels(shownSections(sections, MEMBER))).not.toContain('TV libraries')
  })

  it('leaves out a section without anything to show, and keeps it stored', () => {
    const [quickJump, , , , yours] = ALL_SCHEMAS.music.sections
    const emptied = { ...quickJump, items: [] }
    const downloadsAlone = { ...yours, items: yours.items.slice(1) }
    const stored = [emptied, downloadsAlone]

    expect(shownSections(stored, MEMBER)).toEqual([])
    expect(stored).toEqual([emptied, downloadsAlone])
    expect(downloadsAlone.items).toHaveLength(1)
  })
})

describe('sidebar icons', () => {
  it.each([
    ['artists', 'mic-2'],
    ['songs', 'music'],
    ['genres', 'tag'],
    ['playlists', 'list-music'],
    ['favorites', 'star'],
    ['party', 'users'],
    ['movies', 'film'],
    ['podcasts', 'podcast'],
    ['recommended', 'sparkles'],
    ['concerts', 'mic-2'],
    ['ebooks', 'book-open'],
    ['equalizer', 'sliders-horizontal'],
  ])('draws the name %s of the desktop client as %s', (desktop, web) => {
    expect(getSidebarIcon(desktop)).toBe(SIDEBAR_ICONS[web])
  })
})
