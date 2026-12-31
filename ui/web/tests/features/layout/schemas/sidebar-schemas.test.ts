import { matchRoutes } from 'react-router-dom'
import { describe, it, expect } from 'vitest'
import { protectedRoutes, publicRoutes } from '@/features/layout/routes'
import { MEDIA_TYPE_ICONS } from '@/features/layout/media-type-icons'
import { ALL_SCHEMAS } from '@/features/layout/schemas'
import { SIDEBAR_ICONS } from '@/features/layout/schemas/icons'
import { MEDIA_ROUTES, MEDIA_TYPES } from '@/features/layout/stores/media-mode-store'

describe('sidebar schemas', () => {
  it('every MediaType has a schema', () => {
    MEDIA_TYPES.forEach((mt) => {
      const schema = ALL_SCHEMAS[mt]
      expect(schema).toBeDefined()
      expect(schema.mediaType).toBe(mt)
    })
  })

  it('every schema starts with its home page', () => {
    MEDIA_TYPES.forEach((mt) => {
      expect(ALL_SCHEMAS[mt].sections[0].items[0].config.route).toBe(MEDIA_ROUTES[mt])
    })
  })

  it('every section has a unique id within its schema', () => {
    MEDIA_TYPES.forEach((mt) => {
      const ids = ALL_SCHEMAS[mt].sections.map((s) => s.id)
      expect(new Set(ids).size).toBe(ids.length)
    })
  })

  it('every item has a unique id within its schema', () => {
    MEDIA_TYPES.forEach((mt) => {
      const ids = ALL_SCHEMAS[mt].sections.flatMap((s) => s.items.map((i) => i.id))
      expect(new Set(ids).size).toBe(ids.length)
    })
  })

  it.each(MEDIA_TYPES)('gives each entry of %s an icon that no other entry and no media type has', (mt) => {
    const icons = ALL_SCHEMAS[mt].sections.flatMap((s) => s.items.map((i) => SIDEBAR_ICONS[i.icon]))
    const rail = [...icons, ...Object.values(MEDIA_TYPE_ICONS)]

    expect(rail).not.toContain(undefined)
    expect(new Set(rail).size).toBe(rail.length)
  })

  it('music schema matches brainstorm spec', () => {
    const music = ALL_SCHEMAS.music
    const sectionLabels = music.sections.map((s) => s.label)
    expect(sectionLabels).toContain('Quick Jump')
    expect(sectionLabels).toContain('Library')
    expect(sectionLabels).toContain('Collections')
    expect(sectionLabels).toContain('Discover')
  })

  it('movies schema matches brainstorm spec', () => {
    const movies = ALL_SCHEMAS.movies
    const sectionLabels = movies.sections.map((s) => s.label)
    expect(sectionLabels).toContain('Quick Jump')
    expect(sectionLabels).toContain('Library')
    expect(sectionLabels).toContain('Collections')
    expect(sectionLabels).toContain('Discover')
  })

  it('every schema ends with the places of the member', () => {
    MEDIA_TYPES.forEach((mt) => {
      expect(ALL_SCHEMAS[mt].sections.at(-1)).toEqual({
        id: `${mt}-yours`,
        label: 'Yours',
        type: 'navigation',
        items: [
          { id: `${mt}-parties`, type: 'page_link', label: 'Party rooms', icon: 'users', config: { route: '/party/rooms' } },
          { id: `${mt}-downloads`, type: 'page_link', label: 'Downloads', icon: 'download', config: { route: '/downloads' } },
        ],
      })
    })
  })

  it('every page_link item has a route in config', () => {
    MEDIA_TYPES.forEach((mt) => {
      ALL_SCHEMAS[mt].sections.forEach((section) => {
        section.items.forEach((item) => {
          if (item.type === 'page_link') {
            expect(item.config?.route).toBeDefined()
            expect(item.config?.route).toMatch(/^\//)
          }
        })
      })
    })
  })

  it('links only pages that exist', () => {
    const links = MEDIA_TYPES.flatMap((mt) => ALL_SCHEMAS[mt].sections.flatMap((s) => s.items.map((i) => i.config.route as string)))
    const missing = links.filter((route) => {
      const page = matchRoutes([...publicRoutes, ...protectedRoutes], route)?.at(-1)?.route.path
      return page === undefined || page === '*'
    })
    expect(missing).toEqual([])
  })
})
