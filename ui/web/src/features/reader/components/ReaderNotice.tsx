import type { ReactNode } from 'react'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'

const Place = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: var(--space-md);
  padding: var(--space-lg);
  text-align: center;
`

const Name = styled.h1`
  ${textRole('title')}
  margin: 0;
`

const Reason = styled.p`
  ${textRole('body')}
  margin: 0;
  color: var(--color-destructive);
`

const Actions = styled.div`
  display: flex;
  flex-wrap: wrap;
  justify-content: center;
  gap: var(--space-sm);
`

/** What stands in the place of the reader when there is nothing to read. */
export function ReaderNotice({ name, reason, children }: { name?: string; reason: string; children: ReactNode }) {
  return (
    <Place>
      {name && <Name>{name}</Name>}
      <Reason role="alert">{reason}</Reason>
      <Actions>{children}</Actions>
    </Place>
  )
}
