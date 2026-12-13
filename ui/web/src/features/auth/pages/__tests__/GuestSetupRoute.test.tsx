import { describe, expect, it } from 'vitest'
import { matchRoutes } from 'react-router-dom'
import { protectedRoutes, publicRoutes } from '@/features/layout/routes'
import { GuestSetupPage } from '../GuestSetupPage'

describe('guest setup route', () => {
  it('opens the setup page from the link without a session', () => {
    const match = matchRoutes(publicRoutes, '/guest-setup')?.at(-1)

    expect(match?.route.path).toBe('/guest-setup')
    expect(match?.route.element).toEqual(<GuestSetupPage />)
  })

  it('is not behind the sign-in guard', () => {
    const match = matchRoutes(protectedRoutes, '/guest-setup')?.at(-1)

    expect(match?.route.path).not.toBe('/guest-setup')
  })
})
