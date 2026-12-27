import type { ReactElement } from 'react'
import { Settings, Shield, type LucideIcon } from 'lucide-react'
import { Popover } from 'radix-ui'
import { NavLink } from 'react-router-dom'
import styled, { css } from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { NotificationBell } from '@/features/notification/components/NotificationBell'
import { NotificationPopout } from '@/features/notification/components/NotificationPopout'
import { useNotificationStore } from '@/features/notification/stores/notification-store'
import { useCombinedUnreadCount } from '@/features/notification/stores/unread-count'
import { Tooltip, TooltipContent, TooltipProvider, TooltipTrigger } from '@/shared/components/ui/tooltip'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { useTranslation } from '@/shared/i18n'
import { sidebarLinkStyles } from './sidebar-link-styles'

const PHONE_QUERY = '(max-width: 767px)'

const footerEntrySize = css`
  min-height: 2.125rem;

  @media ${PHONE_QUERY} {
    min-height: 2.75rem;
    min-width: 2.75rem;
  }
`

const FooterNav = styled.nav<{ $iconsOnly: boolean }>`
  display: flex;
  flex-shrink: 0;
  flex-direction: ${({ $iconsOnly }) => $iconsOnly ? 'column' : 'row'};
  align-items: center;
  gap: 0.125rem;
  margin-top: auto;
  border-top: 1px solid var(--color-border);
  padding: 0.5rem;

  @media ${PHONE_QUERY} { padding: 0.375rem; }
`

const FooterLink = styled(NavLink)`
  ${sidebarLinkStyles}
  ${footerEntrySize}
  flex-shrink: 0;
  justify-content: center;
  padding: 0 0.5rem;
`

const FooterBell = styled(NotificationBell)<{ iconOnly: boolean }>`
  ${footerEntrySize}
  margin-left: ${({ iconOnly }) => iconOnly ? '0' : 'auto'};

  @media ${PHONE_QUERY} { padding: 0 0.875rem 0 0.125rem; }
`

interface PinnedLink {
  label: string
  route: string
  icon: LucideIcon
}

function PinnedEntry({ link, iconsOnly }: { link: PinnedLink; iconsOnly: boolean }): ReactElement {
  if (!iconsOnly) return <FooterLink to={link.route}>{link.label}</FooterLink>

  return (
    <Tooltip>
      <TooltipTrigger asChild>
        <FooterLink to={link.route} aria-label={link.label}>
          <link.icon size={16} aria-hidden="true" />
        </FooterLink>
      </TooltipTrigger>
      <TooltipContent side="right">{link.label}</TooltipContent>
    </Tooltip>
  )
}

/**
 * The entries at the bottom of the sidebar, the same for every media type. On a phone with the
 * navigation closed they are icons under each other.
 */
export function SidebarPinnedFooter({ collapsed = false }: { collapsed?: boolean }) {
  const { t } = useTranslation()
  const isAdmin = useIsAdmin()
  const isOpen = useNotificationStore((s) => s.isPopoutOpen)
  const setOpen = useNotificationStore((s) => s.setPopoutOpen)
  const unread = useCombinedUnreadCount()
  const iconsOnly = useMediaQuery(PHONE_QUERY) && collapsed
  const links: PinnedLink[] = [{ label: t('nav.settings'), route: '/settings', icon: Settings }]
  if (isAdmin) links.push({ label: t('nav.admin'), route: '/admin', icon: Shield })

  return (
    <FooterNav aria-label={t('nav.footer')} data-sidebar-utilities $iconsOnly={iconsOnly}>
      <TooltipProvider delayDuration={300}>
        {links.map((link) => <PinnedEntry key={link.route} link={link} iconsOnly={iconsOnly} />)}
      </TooltipProvider>
      <Popover.Root open={isOpen} onOpenChange={setOpen}>
        <Popover.Trigger asChild>
          <FooterBell unread={unread} iconOnly={iconsOnly} tooltipSide={iconsOnly ? 'right' : 'top'} />
        </Popover.Trigger>
        <NotificationPopout />
      </Popover.Root>
    </FooterNav>
  )
}
