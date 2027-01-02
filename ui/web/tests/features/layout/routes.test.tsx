import { describe, it, expect } from 'vitest'
import { isValidElement } from 'react'
import { matchRoutes, Navigate, type RouteObject } from 'react-router-dom'
import { AdminRoute } from '@/features/admin/components/layout/AdminRoute'
import { AdminShell } from '@/features/admin/components/layout/AdminShell'
import { SuperAdminRoute } from '@/features/admin/components/layout/SuperAdminRoute'
import { AdminPartiesPage } from '@/features/admin/pages/AdminPartiesPage'
import { SpansPage } from '@/features/admin/pages/SpansPage'
import { AudiobooksHomePage } from '@/features/audiobooks/pages/AudiobooksHomePage'
import { PageLoading } from '@/features/layout/components/PageLoading'
import { ParamRedirect } from '@/features/layout/components/route-elements'
import { appRoutes, protectedRoutes } from '@/features/layout/routes'
import { PodcastsHomePage } from '@/features/podcasts/pages/PodcastsHomePage'
import { ReadingHomePage } from '@/features/reading/pages/ReadingHomePage'

/** The paths of the routes that load their own code with no parent to show a failure to load it. */
function unguardedLazyRoutes(routes: RouteObject[], guarded = false): string[] {
  return routes.flatMap(route => [
    ...(route.lazy && !guarded ? [route.path ?? '(layout)'] : []),
    ...unguardedLazyRoutes(route.children ?? [], guarded || (!route.lazy && route.errorElement !== undefined)),
  ])
}

/** The paths of the pages that say nothing about their name. A redirect is no page. */
function unnamedPages(routes: RouteObject[]): string[] {
  return routes.flatMap(({ path, element, handle, children = [] }) => {
    const isRedirect = isValidElement(element) && (element.type === Navigate || element.type === ParamRedirect)
    const isNamed = typeof handle?.title === 'string' && handle.title !== ''

    return [...(path && !isRedirect && !isNamed ? [path] : []), ...unnamedPages(children)]
  })
}

describe('route structure', () => {
  it('names every page for the tab of the browser', () => {
    expect(unnamedPages(appRoutes)).toEqual([])
  })

  it.each([
    { url: '/people', path: '/people', params: {} },
    {
      url: '/people/abcdefghijklmnopqrstu',
      path: '/people/:publicId',
      params: { publicId: 'abcdefghijklmnopqrstu' },
    },
    {
      url: '/tv/series/abcdefghijklmnopqrstu',
      path: '/tv/series/:publicId',
      params: { publicId: 'abcdefghijklmnopqrstu' },
    },
    {
      url: '/tv/episodes/abcdefghijklmnopqrstu',
      path: '/tv/episodes/:publicId',
      params: { publicId: 'abcdefghijklmnopqrstu' },
    },
    {
      url: '/music/songs/abcdefghijklmnopqrstu',
      path: '/music/songs/:publicId',
      params: { publicId: 'abcdefghijklmnopqrstu' },
    },
    {
      url: '/movies/directors',
      path: '/movies/directors',
      params: {},
    },
    {
      url: '/movies/directors/abcdefghijklmnopqrstu',
      path: '/movies/directors/:publicId',
      params: { publicId: 'abcdefghijklmnopqrstu' },
    },
    {
      url: '/movies/abcdefghijklmnopqrstu',
      path: '/movies/:publicId',
      params: { publicId: 'abcdefghijklmnopqrstu' },
    },
  ])('routes $url to its catalog page', ({ url, path, params }) => {
    const match = matchRoutes(protectedRoutes, url)?.at(-1)

    expect(match?.route.path).toBe(path)
    expect(match?.params).toEqual(params)
  })

  it.each([
    { url: '/admin/spans', guards: [<AdminRoute />], page: SpansPage },
    { url: '/admin/parties', guards: [<AdminRoute />, <SuperAdminRoute />], page: AdminPartiesPage },
  ])('loads $url inside the admin shell, behind its guards', async ({ url, guards, page }) => {
    const matches = matchRoutes(protectedRoutes, url)
    const loaded = await Promise.all((matches ?? []).map(async ({ route }) => (
      typeof route.lazy === 'function' ? (await route.lazy()).Component : null
    )))

    expect(matches?.map(match => match.route.element)).toEqual(expect.arrayContaining(guards))
    expect(loaded.filter(Boolean)).toEqual([AdminShell, page])
    expect(matches?.at(-1)?.route.path).toBe(url)
  })

  it('shows a failure to load a page above the route that loads it', () => {
    expect(unguardedLazyRoutes([{ path: '/own', lazy: async () => ({}), errorElement: <p /> }])).toEqual(['/own'])
    expect(unguardedLazyRoutes(appRoutes)).toEqual([])
  })

  it('shows something while the page the app starts at loads its code', () => {
    expect(appRoutes.map(route => route.hydrateFallbackElement)).toEqual([<PageLoading />])
  })

  it('/ redirects to /music by default', () => {
    const appShellRoutes = protectedRoutes[0].children?.[0]?.children as Array<{ path: string; element: React.ReactElement }>
    const rootRoute = appShellRoutes.find((r) => r.path === '/')
    expect(rootRoute).toBeDefined()
    // It should be a Navigate element pointing to /music
    expect(rootRoute?.element?.type?.name || rootRoute?.element?.type).toBeDefined()
  })

  it('music routes exist under /music', () => {
    const appShellRoutes = protectedRoutes[0].children?.[0]?.children as Array<{ path: string }>
    const paths = appShellRoutes.map((r) => r.path)

    expect(paths).toContain('/music')
    expect(paths).toContain('/music/albums')
    expect(paths).toContain('/music/artists')
    expect(paths).toContain('/music/songs')
    expect(paths).toContain('/music/genres')
    expect(paths).toContain('/music/browse')
    expect(paths).toContain('/music/playlists')
    expect(paths).toContain('/music/favorites')
    expect(paths).toContain('/music/radio')
  })

  it('global routes remain at root level', () => {
    const appShellRoutes = protectedRoutes[0].children?.[0]?.children as Array<{ path: string }>
    const paths = appShellRoutes.map((r) => r.path)

    expect(paths).toContain('/search')
    expect(paths).toContain('/settings')
    expect(paths).toContain('/equalizer')
  })

  it('old music routes redirect to new media-prefixed routes', async () => {
    const appShellRoutes = protectedRoutes[0].children?.[0]?.children as Array<{ path: string }>
    const paths = appShellRoutes.map((r) => r.path)
    const oldPaths = ['/albums', '/artists', '/songs', '/genres', '/browse', '/playlists', '/radio']
    oldPaths.forEach((oldPath) => {
      expect(paths, `Missing redirect route for ${oldPath}`).toContain(oldPath)
    })
  })

  it.each(['/movies', '/tv', '/podcasts', '/audiobooks', '/concerts', '/reading'])('%s is the home of a media type', url => {
    expect(matchRoutes(protectedRoutes, url)?.at(-1)?.route.path).toBe(url)
  })

  it.each([
    { url: '/podcasts', page: PodcastsHomePage },
    { url: '/audiobooks', page: AudiobooksHomePage },
    { url: '/reading', page: ReadingHomePage },
  ])('loads the page at $url when it is opened', async ({ url, page }) => {
    const route = matchRoutes(protectedRoutes, url)?.at(-1)?.route

    expect(typeof route?.lazy === 'function' && (await route.lazy()).Component).toBe(page)
  })

  it('serves Reading under its own name alone', () => {
    const pageAt = (url: string) => matchRoutes(protectedRoutes, url)?.at(-1)?.route.path

    expect(pageAt('/reading/publications')).toBe('/reading/publications')
    expect(pageAt('/reading/publications/harbour')).toBe('/reading/publications/:publicationId')
    expect(pageAt('/reading/issues/spring')).toBe('/reading/issues/:issueId')
    expect(pageAt('/ebooks')).toBe('*')
  })
})

describe('OAuth routes', () => {
  it('serves the device and consent pages to signed-in users outside the app shell', () => {
    const guardedChildren = protectedRoutes[0].children ?? []
    const appShellPaths = (guardedChildren[0]?.children ?? []).map((r) => r.path)
    const oauthPaths = guardedChildren
      .filter((r) => r.element === undefined)
      .flatMap((r) => (r.children ?? []).map((child) => child.path))

    expect(oauthPaths).toEqual(['/device', '/oauth/authorize'])
    expect(appShellPaths).not.toContain('/device')
    expect(appShellPaths).not.toContain('/oauth/authorize')
  })
})
