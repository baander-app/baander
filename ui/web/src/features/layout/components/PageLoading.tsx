import styled from 'styled-components'
import { useTranslation } from 'react-i18next'
import { Spinner } from '@/shared/components/ui/spinner'

const Page = styled.main`
  display: grid;
  height: 100dvh;
  place-content: center;
  background-color: var(--color-background);
`

/** Shown while the app starts at an address whose page loads its own code first. */
export function PageLoading() {
  const { t } = useTranslation()

  return (
    <Page aria-busy="true" aria-label={t('common.loading')}>
      <Spinner />
    </Page>
  )
}
