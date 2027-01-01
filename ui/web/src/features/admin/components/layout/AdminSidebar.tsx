import { useEffect, useRef } from 'react'
import styled, { css } from 'styled-components'
import { NavLink, useLocation } from 'react-router-dom'
import { useAdminCheck } from '@/features/auth/hooks/use-admin-check'
import { MEDIA_ROUTES, useMediaModeStore } from '@/features/layout/stores/media-mode-store'
import { ChevronLeft } from 'lucide-react'
import { interactiveTransition, focusVisibleRing, textRole } from '@/shared/theme'
import { useTranslation } from '@/shared/i18n'

interface NavItem {
  to: string
  /** Translation key of the entry's label. */
  label: string
  end?: boolean
  superAdminOnly?: boolean
}

const navItems: NavItem[] = [
  { to: '/admin', label: 'admin.nav.overview', end: true },
  { to: '/admin/library', label: 'admin.nav.library' },
  { to: '/admin/security', label: 'admin.nav.security' },
  { to: '/admin/media', label: 'admin.nav.media' },
  { to: '/admin/radio', label: 'admin.nav.radio' },
  { to: '/admin/analytics', label: 'admin.nav.analytics' },
  { to: '/admin/parties', label: 'admin.nav.parties', superAdminOnly: true },
  { to: '/admin/logs', label: 'admin.nav.logs', superAdminOnly: true },
  { to: '/admin/spans', label: 'admin.nav.spans', superAdminOnly: true },
  { to: '/admin/settings', label: 'admin.nav.settings', superAdminOnly: true },
]

const Sidebar = styled.aside`
  display: flex;
  height: 100%;
  width: 13rem;
  flex-shrink: 0;
  flex-direction: column;
  border-right: 1px solid color-mix(in srgb, var(--color-border) 50%, transparent);
  background-color: var(--color-sidebar);

  @media (max-width: 640px) {
    width: 100%;
    height: auto;
    max-height: 40vh;
    border-right: 0;
  }
`

const BrandBar = styled.div`
  display: flex;
  height: 3rem;
  align-items: center;
  gap: 0.5rem;
  border-bottom: 1px solid color-mix(in srgb, var(--color-border) 40%, transparent);
  padding: 0 1rem;
`

const BrandLogo = styled.img`
  height: 1.5rem;
  width: 1.5rem;
`

const BrandText = styled.span`
  ${textRole('body')}
  font-weight: 600;
  color: var(--color-sidebar-foreground);
`

const Nav = styled.nav`
  flex: 1;
  padding: 0.5rem 0.25rem;
  position: relative;
  overflow-y: auto;

  & > a {
    display: block;
    margin-bottom: 0.125rem;
  }

  /* One row that scrolls sideways: wrapped, the entries take a third of a phone's height. */
  @media (max-width: 640px) {
    display: flex;
    flex: none;
    gap: 0.25rem;
    overflow-x: auto;
    overflow-y: hidden;
    scrollbar-width: none;

    & > a {
      flex: none;
      margin-bottom: 0;
      white-space: nowrap;
    }
  }
`

const NavLinkStyled = styled(NavLink)<{ $active: boolean }>`
  text-decoration: none;
  display: block;
  border-radius: var(--radius-md);
  padding: 0.375rem 0.625rem;
  ${textRole('body')}
  ${focusVisibleRing}
  ${interactiveTransition(['color', 'background-color'])}

  ${({ $active }) => $active
    ? css`
        background-color: var(--color-muted);
        color: var(--color-accent-text);
        font-weight: 600;
      `
    : css`
        color: var(--color-muted-foreground);
        &:hover {
          background-color: var(--color-muted);
          color: var(--color-foreground);
        }
      `
  }
`

const BottomSection = styled.div`
  border-top: 1px solid color-mix(in srgb, var(--color-border) 40%, transparent);
  padding: 0.5rem;
`

const BackLink = styled(NavLink)`
  text-decoration: none;
  display: flex;
  align-items: center;
  gap: 0.5rem;
  border-radius: var(--radius-md);
  padding: 0.375rem 0.625rem;
  ${textRole('body')}
  color: var(--color-muted-foreground);
  ${focusVisibleRing}
  ${interactiveTransition(['color', 'background-color'])}

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 40%, transparent);
    color: var(--color-highlight-foreground);
  }
`

export function AdminSidebar() {
  const { t } = useTranslation()
  const location = useLocation()
  const { isSuperAdmin } = useAdminCheck()
  const activeMedia = useMediaModeStore((state) => state.activeMedia)
  const nav = useRef<HTMLElement>(null)

  useEffect(() => {
    nav.current?.querySelector('[aria-current="page"]')?.scrollIntoView?.({ block: 'nearest', inline: 'nearest' })
  }, [location.pathname])

  return (
    <Sidebar>
      <BrandBar>
        <BrandLogo src="/logo.svg" alt="Bånder" />
        <BrandText>{t('admin.nav.title')}</BrandText>
      </BrandBar>

      <Nav ref={nav}>
        {navItems.map(({ to, label, end, superAdminOnly }) => {
          if (superAdminOnly && !isSuperAdmin) return null

          const isActive = end
            ? location.pathname === to
            : location.pathname.startsWith(to)

          return (
            <NavLinkStyled key={to} to={to} end={end} $active={isActive}>
              {t(label)}
            </NavLinkStyled>
          )
        })}
      </Nav>

      <BottomSection>
        <BackLink to={MEDIA_ROUTES[activeMedia]}>
          <ChevronLeft size={15} strokeWidth={1.5} />
          {t('admin.nav.backToApp')}
        </BackLink>
      </BottomSection>
    </Sidebar>
  )
}
