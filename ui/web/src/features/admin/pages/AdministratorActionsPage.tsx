import { useState } from 'react'
import styled from 'styled-components'
import { useInterfaceLanguage, useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useGetAdminActionsList } from '@/shared/api-client/gen/endpoints'
import { AdminPageHeader } from '../components/layout/AdminPageHeader'
import { describeAdministratorAction } from '../components/security/describe-administrator-action'
import { formatDateTime } from '../components/users/format-date-time'

const PAGE_SIZE = 25

const Container = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding: 1.5rem;
`

const ActionList = styled.ol`
  display: flex;
  flex-direction: column;
  gap: 2px;
  margin: 0;
  padding: 0;
  list-style: none;
`

const ActionRow = styled.li`
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  padding: 0.5rem 1rem;
`

const Sentence = styled.p`
  margin: 0;
  ${textRole('body')}
  overflow-wrap: anywhere;
`

const Facts = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0 1.5rem;
  color: var(--color-muted-foreground);
`

const Time = styled.time`
  ${textRole('caption')}
`

const SubjectId = styled.span`
  ${textRole('mono-sm')}
`

const RowPlaceholder = styled(Skeleton)`
  height: 3.5rem;
  border-radius: var(--radius-lg);
  background-color: var(--color-muted);
`

const ErrorBlock = styled.div`
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 1rem;
`

const ErrorText = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-destructive);
`

const EmptyText = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const Pagination = styled.div`
  ${textRole('body-sm')}
  display: flex;
  align-items: center;
  justify-content: space-between;
  color: var(--color-muted-foreground);
`

const PaginationButtons = styled.div`
  display: flex;
  gap: 0.5rem;
`

export function AdministratorActionsPage() {
  const { t } = useTranslation()
  const language = useInterfaceLanguage()
  const [page, setPage] = useState(0)
  const actions = useGetAdminActionsList(
    { limit: PAGE_SIZE, offset: page * PAGE_SIZE },
    {
      query: {
        // The live client never rereads a kept list when the tab opens again, so none is kept.
        gcTime: 0,
      },
    },
  )
  const total = actions.data?.meta.total ?? 0
  const lastPage = Math.max(Math.ceil(total / PAGE_SIZE) - 1, 0)

  // Records past the year leave the list, so the page can be gone when it is read.
  if (actions.data !== undefined && page > lastPage) {
    setPage(lastPage)
  }


  return (
    <Container>
      <AdminPageHeader title={t('admin.actions.title')} subtitle={t('admin.actions.subtitle')} />

      {actions.isPending ? (
        <ActionList aria-busy="true" aria-label={t('admin.actions.loading')}>
          <RowPlaceholder />
          <RowPlaceholder />
        </ActionList>
      ) : actions.data === undefined ? (
        <ErrorBlock>
          <ErrorText role="alert">{t('admin.actions.loadFailed')}</ErrorText>
          <Button variant="ghost" onClick={() => actions.refetch()} disabled={actions.isFetching}>
            {t('common.retry')}
          </Button>
        </ErrorBlock>
      ) : total === 0 ? (
        <EmptyText>{t('admin.actions.empty')}</EmptyText>
      ) : (
        <ActionList aria-label={t('admin.actions.title')}>
          {actions.data.data.map((action, index) => (
            <ActionRow key={`${page}-${index}`}>
              <Sentence>{describeAdministratorAction(t, action)}</Sentence>
              <Facts>
                <Time dateTime={action.occurredAt}>{formatDateTime(action.occurredAt, language)}</Time>
                {action.subjectId !== null && <SubjectId>{action.subjectId}</SubjectId>}
              </Facts>
            </ActionRow>
          ))}
        </ActionList>
      )}

      {total > PAGE_SIZE && (
        <Pagination>
          <span>
            {t('admin.actions.range', {
              from: page * PAGE_SIZE + 1,
              to: Math.min((page + 1) * PAGE_SIZE, total),
              total,
            })}
          </span>
          <PaginationButtons>
            <Button variant="outline" size="sm" disabled={page === 0} onClick={() => setPage(page - 1)}>
              {t('admin.actions.newer')}
            </Button>
            <Button
              variant="outline"
              size="sm"
              disabled={(page + 1) * PAGE_SIZE >= total}
              onClick={() => setPage(page + 1)}
            >
              {t('admin.actions.older')}
            </Button>
          </PaginationButtons>
        </Pagination>
      )}
    </Container>
  )
}
