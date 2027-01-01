import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { EqualizerPanel } from '../components/EqualizerPanel'

const PageContainer = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
`

const PageHeader = styled.div`
  padding: 1rem 1.5rem;
`

const PageTitle = styled.h1`
  ${textRole('title-lg')}
`

const ContentArea = styled.div`
  flex: 1;
  position: relative;
  overflow-y: auto;
  padding: 0 1.5rem 1.5rem;
`

export function EqualizerPage() {
  return (
    <PageContainer>
      <PageHeader>
        <PageTitle>Equalizer</PageTitle>
      </PageHeader>

      <ContentArea>
        <EqualizerPanel />
      </ContentArea>
    </PageContainer>
  )
}
