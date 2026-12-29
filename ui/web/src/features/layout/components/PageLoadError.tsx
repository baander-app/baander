import styled from 'styled-components'
import { useTranslation } from 'react-i18next'
import { useRouteError } from 'react-router-dom'
import { CrashNotice, ErrorNotice } from '@/shared/components/ErrorBoundary'
import { PageCodeError } from '../page-code-error'

const Page = styled.main<{ $inShell: boolean }>`
  display: grid;
  height: ${({ $inShell }) => $inShell ? '100%' : '100dvh'};
  place-content: center;
  background-color: var(--color-background);
`

/**
 * Shown in place of a page that failed. After an update the server no longer has the files an open
 * page still names; reloading fetches the current ones and opens the same address. `inShell` is for a
 * page beside the navigation and the player, which stay.
 */
export function PageLoadError({ inShell = false }: { inShell?: boolean }) {
  const { t } = useTranslation()
  const error = useRouteError()

  return (
    <Page as={inShell ? 'div' : 'main'} $inShell={inShell}>
      {error instanceof PageCodeError
        ? <ErrorNotice title={t('page.loadFailed')} message={t('page.loadFailedHint')} />
        : <CrashNotice error={error} />}
    </Page>
  )
}
