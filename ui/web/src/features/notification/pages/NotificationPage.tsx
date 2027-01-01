import { Navigate, useParams } from 'react-router-dom'
import styled from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { RetryNotice } from '@/shared/components/load-notices'
import { Page, PageMessage, TextLink } from '@/shared/components/page-layout'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useInterfaceLanguage, useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { formatDateTime } from '@/shared/utils/format-date-time'
import type { NotificationItem } from '../api/notification-api'
import { isNotHere, useOpenedMessage } from '../hooks/use-opened-message'
import { administrationPage, messageDestination } from '../lib/message-destination'

const Message = styled.article`
  display: grid;
  gap: var(--space-sm);
  max-width: 40rem;
`

const Title = styled(ContentText)`
  margin: 0;
  overflow-wrap: anywhere;
`

const Text = styled(ContentText)`
  margin: 0;
  overflow-wrap: anywhere;
  white-space: pre-line;
`

const Time = styled.time`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const LoadingLine = styled(Skeleton)<{ $width: string }>`
  width: ${({ $width }) => $width};
  max-width: 100%;
  height: 1.25rem;
`

function MessageText({ message: { title, eventType, body, createdAt } }: { message: NotificationItem }) {
  const { t } = useTranslation()
  const language = useInterfaceLanguage()
  const isAdmin = useIsAdmin()
  const administration = administrationPage({ eventType })

  return (
    <Message>
      <Title element="h1" textRole="title-lg" text={title ?? eventType} />
      {body && <Text element="p" textRole="body" text={body} />}
      <Time dateTime={createdAt}>{formatDateTime(createdAt, language)}</Time>
      {isAdmin && administration !== null && <TextLink to={administration}>{t('notification.openInAdmin')}</TextLink>}
    </Message>
  )
}

/** Goes on to what the message is about when that has a page beside the player. */
export function NotificationPage() {
  const { notificationId = '' } = useParams<{ notificationId: string }>()
  const { t } = useTranslation()
  const { data: message, error, isPending, refetch } = useOpenedMessage(notificationId)

  const destination = message ? messageDestination(message) : null
  if (destination !== null) return <Navigate to={destination} replace />

  return (
    <Page>
      {isPending && (
        <Message as="div" role="status" aria-label={t('notification.opening')}>
          <LoadingLine $width="16rem" />
          <LoadingLine $width="24rem" />
        </Message>
      )}
      {message && <MessageText message={message} />}
      {error && (isNotHere(error)
        ? <PageMessage role="alert">{t('notification.gone')}</PageMessage>
        : <RetryNotice message={t('notification.openFailed')} retry={refetch} />)}
    </Page>
  )
}
