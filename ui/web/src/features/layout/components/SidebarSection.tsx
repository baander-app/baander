import styled, { css } from 'styled-components'
import { NavLink, useSearchParams } from 'react-router-dom'
import type { SidebarItemData } from '../stores/sidebar-store'
import { getSidebarIcon } from '../schemas/icons'
import { noTextSelection, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const SectionHeader = styled.div<{ $isFirst: boolean }>`
  ${noTextSelection}
  ${textRole('label')}
  color: var(--color-muted-foreground);
  padding: ${({ $isFirst }) =>
    $isFirst ? '1rem 1rem 0.25rem' : '0.75rem 1rem 0.25rem'};
`

const SectionItems = styled.div`
  padding: 0 0.5rem;

  & > * + * {
    margin-top: 0.125rem;
  }
`

const navLinkStyles = css`
  display: flex;
  align-items: center;
  gap: 0.5rem;
  border-radius: var(--radius-md);
  padding: 0.375rem 0.625rem;
  ${textRole('body')}
  color: var(--color-muted-foreground);
  text-decoration: none;
  transition: background-color 60ms ease-out, color 60ms ease-out;

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 50%, transparent);
    color: var(--color-highlight-foreground);
  }

  &[aria-current='page'] {
    background-color: var(--color-highlight);
    color: var(--color-highlight-foreground);
  }
`

const StyledNavLink = styled(NavLink)`
  ${navLinkStyles}
`

const NavIcon = styled.span`
  height: 1rem;
  width: 1rem;
  flex-shrink: 0;
  display: inline-flex;

  & > svg {
    width: 100%;
    height: 100%;
  }
`

const NavLinkLabel = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const ActionButton = styled.button`
  ${navLinkStyles}
  width: 100%;
  text-align: left;
  background: none;
  border: none;
  cursor: pointer;
`

interface SidebarSectionProps {
  id: string
  label: string
  items: SidebarItemData[]
  isFirst?: boolean
  onItemClick?: (item: SidebarItemData) => void
}

export function SidebarSection({ id, label, items, isFirst = false, onItemClick }: SidebarSectionProps) {
  const [params] = useSearchParams()
  const selectedLibrary = params.get('library')
  if (items.length === 0) return null

  return (
    <div role="group" aria-labelledby={`${id}-header`}>
      <SectionHeader id={`${id}-header`} $isFirst={isFirst}>
        {label}
      </SectionHeader>
      <SectionItems>
        {items.map((item) => {
          const Icon = getSidebarIcon(item.icon)

          if (item.type === 'page_link') {
            const route = item.config?.route as string | undefined
            if (!route) return null
            const matchesLibrary = item.id === 'tv-shows'
              ? selectedLibrary === null
              : !item.config.library || item.config.library === selectedLibrary
            return (
              <StyledNavLink
                key={item.id}
                to={route}
                end={route === '/' || route === '/music' || route === '/tv'}
                aria-current={matchesLibrary ? 'page' : false}
              >
                {item.icon && <NavIcon><Icon /></NavIcon>}
                <NavLinkLabel textRole="body" text={item.label} />
              </StyledNavLink>
            )
          }

          if (item.type === 'panel_action') {
            return (
              <ActionButton
                key={item.id}
                type="button"
                onClick={() => onItemClick?.(item)}
              >
                <NavIcon><Icon /></NavIcon>
                <NavLinkLabel textRole="body" text={item.label} />
              </ActionButton>
            )
          }

          if (item.type === 'smart_filter') {
            const route = item.config?.route as string | undefined
            if (!route) return null
            return (
              <StyledNavLink
                key={item.id}
                to={route}
              >
                <NavIcon><Icon /></NavIcon>
                <NavLinkLabel textRole="body" text={item.label} />
              </StyledNavLink>
            )
          }

          return null
        })}
      </SectionItems>
    </div>
  )
}
