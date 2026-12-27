import styled from 'styled-components'
import { Link } from 'react-router-dom'
import type { SidebarItemData } from '../stores/sidebar-store'
import { getSidebarIcon } from '../schemas/icons'
import { noTextSelection, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { sidebarLinkStyles } from './sidebar-link-styles'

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

const PageLink = styled(Link)`
  ${sidebarLinkStyles}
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
  ${sidebarLinkStyles}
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
  /** The item of the whole sidebar that stands for the page shown. */
  current: SidebarItemData | null
  isFirst?: boolean
  onItemClick?: (item: SidebarItemData) => void
}

export function SidebarSection({ id, label, items, current, isFirst = false, onItemClick }: SidebarSectionProps) {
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
            return (
              <PageLink
                key={item.id}
                to={route}
                aria-current={item === current ? 'page' : undefined}
              >
                {item.icon && <NavIcon><Icon /></NavIcon>}
                <NavLinkLabel textRole="body" text={item.label} />
              </PageLink>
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
              <PageLink
                key={item.id}
                to={route}
                aria-current={item === current ? 'page' : undefined}
              >
                <NavIcon><Icon /></NavIcon>
                <NavLinkLabel textRole="body" text={item.label} />
              </PageLink>
            )
          }

          return null
        })}
      </SectionItems>
    </div>
  )
}
