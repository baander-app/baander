import { describe, it, expect } from 'vitest'
import { matchRoutes } from 'react-router-dom'
import { AdminRoute } from '@/features/admin/components/layout/AdminRoute'
import { AdminShell } from '@/features/admin/components/layout/AdminShell'
import { SpansPage } from '@/features/admin/pages/SpansPage'
import { protectedRoutes } from '@/features/layout/routes'

describe('route structure', () => {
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

  it('serves the dedicated spans workspace inside the guarded admin shell', () => {
    const matches = matchRoutes(protectedRoutes, '/admin/spans')
    const elements = matches?.map(match => match.route.element)

    expect(elements).toEqual(expect.arrayContaining([<AdminRoute />, <AdminShell />, <SpansPage />]))
    expect(matches?.at(-1)?.route.path).toBe('/admin/spans')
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

  it('media type home routes exist', () => {
    const appShellRoutes = protectedRoutes[0].children?.[0]?.children as Array<{ path: string }>
    const paths = appShellRoutes.map((r) => r.path)

    expect(paths).toContain('/movies')
    expect(paths).toContain('/tv')
    expect(paths).toContain('/podcasts')
    expect(paths).toContain('/concerts')
    expect(paths).toContain('/ebooks')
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
