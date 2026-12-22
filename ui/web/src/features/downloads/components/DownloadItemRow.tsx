import type { ReactNode } from 'react'
import styled from 'styled-components'
import { ProgressBar } from '@/shared/components/progress-bar'
import { textRole } from '@/shared/theme'

const Row = styled.li`
  display: grid;
  gap: var(--space-sm);
  padding: var(--space-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
`

const Header = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  justify-content: space-between;
  gap: var(--space-sm);
`

const Title = styled.p`
  ${textRole('body')}
  min-width: 0;
  overflow-wrap: anywhere;
`

const Status = styled.p`
  ${textRole('body-sm')}
`

const Detail = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Actions = styled.div`
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-xs);
`

interface DownloadItemRowProps {
  title: string
  status: string
  detail?: string | null
  percent?: number | null
  actions: ReactNode
}

export function DownloadItemRow({ title, status, detail, percent, actions }: DownloadItemRowProps) {
  return (
    <Row>
      <Header>
        <Title>{title}</Title>
        <Status>{status}</Status>
      </Header>
      {detail ? <Detail>{detail}</Detail> : null}
      {percent !== null && percent !== undefined ? (
        <ProgressBar value={percent} label="Transfer progress" />
      ) : null}
      <Actions>{actions}</Actions>
    </Row>
  )
}
