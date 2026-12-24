import { useState } from 'react'
import styled from 'styled-components'
import { HardDrive } from 'lucide-react'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { Button } from '@/shared/components/ui/button'
import { ErrorBanner } from '@/shared/components/error-banner'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { StatCard } from '@/shared/components/stat-card'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/shared/components/ui/table'
import { formatBytes, formatDurationHuman } from '@/shared/utils/format-human'
import type { AdminDownloadResource } from '@/shared/api-client/gen/endpoints'
import { DiscardDownloadDialog } from '../components/downloads/DiscardDownloadDialog'
import { useAdminDownloads } from '../hooks/use-admin-downloads'

const DISCARDABLE_STATES: readonly AdminDownloadResource['state'][] = [
  'queued',
  'preparing',
  'paused',
  'ready',
  'fetched',
]

const Container = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding: 1.5rem;
`

const Heading = styled.h2`
  margin: 0;
  ${textRole('subtitle')}
`

const Subtitle = styled.p`
  margin: 0.25rem 0 0;
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

const TableCard = styled.div`
  overflow-x: auto;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
`

const HolderCell = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
  min-width: 8rem;
`

const MutedCode = styled.span`
  ${textRole('mono-sm')}
  color: var(--color-muted-foreground);
`

const TitleCell = styled(ContentText)`
  display: inline-block;
  max-width: 18rem;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const StateText = styled.span`
  ${textRole('caption')}
  color: var(--color-foreground);
`

const Empty = styled.p`
  margin: 0;
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

const LoadMore = styled(Button)`
  align-self: center;
`

const LoadingStack = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

const LoadingRow = styled(Skeleton)`
  height: 2.5rem;
`

export function AdminDownloadsPage() {
  const { t } = useTranslation()
  const downloads = useAdminDownloads()
  const [selected, setSelected] = useState<AdminDownloadResource | null>(null)
  const rows = downloads.data?.downloads ?? []
  const meta = downloads.data?.meta

  return (
    <Container>
      <div>
        <Heading>{t('admin.media.downloads.heading')}</Heading>
        <Subtitle>{t('admin.media.downloads.subtitle')}</Subtitle>
      </div>

      {downloads.isPending ? (
        <LoadingStack aria-busy="true" aria-label={t('admin.media.downloads.loading')}>
          <LoadingRow />
          <LoadingRow />
          <LoadingRow />
        </LoadingStack>
      ) : downloads.isError && !downloads.isFetchNextPageError ? (
        <ErrorBanner
          message={t('admin.media.downloads.loadFailed')}
          onRetry={() => downloads.refetch()}
        />
      ) : (
        <>
          {meta && (
            <StatCard
              label={t('admin.media.downloads.storageInUse')}
              value={formatBytes(meta.storageInUseBytes)}
              sub={t('admin.media.downloads.storageLimit', { limit: formatBytes(meta.storageLimitBytes) })}
              icon={HardDrive}
            />
          )}

          {rows.length === 0 ? (
            <Empty>{t('admin.media.downloads.empty')}</Empty>
          ) : (
            <TableCard>
              <Table aria-label={t('admin.media.downloads.tableLabel')} aria-busy={downloads.isFetching}>
                <TableHeader>
                  <TableRow>
                    <TableHead scope="col">{t('admin.media.downloads.holder')}</TableHead>
                    <TableHead scope="col">{t('admin.media.downloads.title')}</TableHead>
                    <TableHead scope="col">{t('admin.media.downloads.device')}</TableHead>
                    <TableHead scope="col">{t('admin.media.downloads.state')}</TableHead>
                    <TableHead scope="col">{t('admin.media.downloads.reason')}</TableHead>
                    <TableHead scope="col">{t('admin.media.downloads.size')}</TableHead>
                    <TableHead scope="col">{t('admin.media.downloads.age')}</TableHead>
                    <TableHead scope="col">{t('admin.media.downloads.action')}</TableHead>
                  </TableRow>
                </TableHeader>
                <TableBody>
                  {rows.map((download) => {
                    const title = download.title ?? '—'
                    return (
                      <TableRow key={download.id}>
                        <TableCell>
                          <HolderCell>
                            {download.userName === null ? (
                              <MutedCode>—</MutedCode>
                            ) : (
                              <ContentText textRole="body-sm" text={download.userName} />
                            )}
                            {download.userId && <MutedCode>{download.userId}</MutedCode>}
                          </HolderCell>
                        </TableCell>
                        <TableCell>
                          <TitleCell textRole="body-sm" text={title} />
                        </TableCell>
                        <TableCell>
                          <MutedCode>{download.device}</MutedCode>
                        </TableCell>
                        <TableCell>
                          <StateText>{t(`admin.media.downloads.stateLabel.${download.state}`)}</StateText>
                        </TableCell>
                        <TableCell>
                          {download.reason === null
                            ? '—'
                            : t(`admin.media.downloads.reasonLabel.${download.reason}`)}
                        </TableCell>
                        <TableCell>
                          <MutedCode>{formatBytes(download.sizeBytes)}</MutedCode>
                        </TableCell>
                        <TableCell>
                          <MutedCode>{formatDurationHuman(download.ageSeconds)}</MutedCode>
                        </TableCell>
                        <TableCell>
                          {DISCARDABLE_STATES.includes(download.state) ? (
                            <Button
                              variant="outline"
                              size="xs"
                              aria-label={t('admin.media.downloads.discardLabel', { title })}
                              onClick={() => setSelected(download)}
                            >
                              {t('admin.media.downloads.discard')}
                            </Button>
                          ) : (
                            '—'
                          )}
                        </TableCell>
                      </TableRow>
                    )
                  })}
                </TableBody>
              </Table>
            </TableCard>
          )}
          {downloads.isFetchNextPageError && (
            <ErrorBanner message={t('admin.media.downloads.loadMoreFailed')} onRetry={() => downloads.fetchNextPage()} />
          )}
          {downloads.hasNextPage && !downloads.isFetchNextPageError && (
            <LoadMore variant="outline" size="sm" disabled={downloads.isFetchingNextPage} onClick={() => downloads.fetchNextPage()}>
              {downloads.isFetchingNextPage ? t('admin.media.downloads.loadingMore') : t('admin.media.downloads.loadMore')}
            </LoadMore>
          )}
        </>
      )}

      <DiscardDownloadDialog download={selected} onDone={() => setSelected(null)} />
    </Container>
  )
}
