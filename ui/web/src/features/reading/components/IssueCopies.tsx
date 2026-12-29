import type { MouseEvent } from 'react'
import styled from 'styled-components'
import { formatFileSize } from '@/features/library/utils/format'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import type { IssueCopy } from '../api/types'

const List = styled.ul`
  display: grid;
  gap: var(--space-md);
  margin: 0;
  padding: 0;
  list-style: none;
`

const Copy = styled.li`
  display: grid;
  justify-items: start;
  gap: var(--space-xs);
  min-width: 0;
`

const Path = styled.span`
  ${textRole('mono-sm')}
  min-width: 0;
  overflow-wrap: anywhere;
`

const Facts = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

interface IssueCopiesProps {
  copies: IssueCopy[]
  onSeparate: (copy: IssueCopy, control: HTMLElement) => void
}

export function IssueCopies({ copies, onSeparate }: IssueCopiesProps) {
  return (
    <List aria-label="Copies">
      {copies.map(copy => (
        <Copy key={copy.publicId}>
          <Path>{copy.path}</Path>
          <Facts>{copy.available ? formatFileSize(copy.size) : `${formatFileSize(copy.size)}, not available`}</Facts>
          {copies.length > 1 && (
            <Button
              variant="outline"
              size="sm"
              aria-label={`Separate copy ${copy.path}`}
              onClick={(event: MouseEvent<HTMLButtonElement>) => onSeparate(copy, event.currentTarget)}
            >
              Separate copy
            </Button>
          )}
        </Copy>
      ))}
    </List>
  )
}
