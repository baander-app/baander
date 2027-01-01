import { focusVisibleRing, textRole } from '@/shared/theme'
import { useTranslation } from '@/shared/i18n'
import { ContentText } from '@/shared/typography'
import { notificationCategoryColors } from '@/features/notification/category-colors'
import { partyRoute } from '@/features/party/party-route'
import { episodeRoute, showRoute } from '@/features/podcasts/lib/podcast-routes'
import { useNavigate } from 'react-router-dom'
import { toast } from 'sonner'
import styled, { css } from 'styled-components'
import { useNotificationStore } from '../stores/notification-store'
import { useNotificationActions } from '../hooks/use-notification-actions'
import type { NotificationItem as NotificationItemType } from '../api/notification-api'
import { formatRelativeTime } from '@/shared/utils/format-relative-time'

function navigateFor({ eventType, party, podcast }: NotificationItemType): string | null {
  if (party !== null) return partyRoute(party)
  if (podcast) return podcast.episode === null ? showRoute(podcast.show) : episodeRoute(podcast.episode)
  if (eventType.startsWith('security.')) return '/admin/security?tab=users'
  if (eventType.startsWith('background_jobs.')) return '/admin?tab=jobs'
  if (eventType.startsWith('library.')) return '/admin/library'
  if (eventType.startsWith('user.')) return '/admin'
  if (eventType.startsWith('admin_operations.')) return '/admin'
  // A party notification that names no party opens the invitations, where each has Join.
  if (eventType.startsWith('party.')) return '/party/invitations'
  return null
}

const ItemButton = styled.button<{ $unread: boolean }>`
  ${focusVisibleRing}
  border: 0;
  background-color: transparent;
  color: var(--color-foreground);
  display: flex;
  width: 100%;
  align-items: flex-start;
  gap: 0.625rem;
  padding: 0.5rem 0.75rem;
  text-align: left;
  transition: color var(--duration-hover) ease-out, background-color var(--duration-hover) ease-out;

  &:hover {
    background: color-mix(in srgb, var(--color-highlight) 50%, transparent);
  }

  ${({ $unread }) => $unread && css`
    background: color-mix(in srgb, var(--color-highlight) 20%, transparent);
  `}
`

const ColorBar = styled.div<{ $color: string }>`
  margin-top: 0.375rem;
  min-height: 1px;
  width: 0.125rem;
  flex-shrink: 0;
  align-self: stretch;
  border-radius: 9999px;
  background-color: ${({ $color }) => $color};
`

const ContentArea = styled.div`
  min-width: 0;
  flex: 1;
`

const Title = styled(ContentText)`
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-foreground);
`

const Body = styled(ContentText)`
  margin: 0;
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  overflow-wrap: anywhere;
  color: var(--well-secondary-text, var(--color-muted-foreground));
`

const Time = styled.p`
  margin: 0;
  ${textRole('caption')}
  color: var(--well-secondary-text, var(--color-muted-foreground));
`

const Join = styled.span`
  flex-shrink: 0;
  align-self: center;
  ${textRole('body-sm')}
  color: var(--color-accent-text);
`

export function NotificationItem({ notification }: { notification: NotificationItemType }) {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const { markRead } = useNotificationActions()
  const barColor = notificationCategoryColors[notification.category] ?? 'var(--color-muted-foreground)'

  const handleClick = async () => {
    if (!notification.isRead) {
      try {
        await markRead.mutateAsync(notification.publicId)
      } catch {
        toast.error('Could not mark notification as read. Try again.')
        return
      }
    }

    const target = navigateFor(notification)
    if (target) {
      navigate(target)
    }

    // Close popout after navigation
    useNotificationStore.getState().setPopoutOpen(false)
  }

  return (
    <ItemButton onClick={handleClick} disabled={markRead.isPending} $unread={!notification.isRead}>
      <ColorBar $color={barColor} />
      <ContentArea>
        <Title textRole="body-sm" text={notification.title ?? notification.eventType} element="p" />
        {notification.body && <Body textRole="caption" text={notification.body} element="p" />}
        <Time>
          {formatRelativeTime(notification.createdAt)}
        </Time>
      </ContentArea>
      {notification.category === 'party' && <Join>{t('notification.party.join')}</Join>}
    </ItemButton>
  )
}
