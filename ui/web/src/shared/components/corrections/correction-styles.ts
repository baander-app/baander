import styled from 'styled-components'
import { textRole } from '@/shared/theme'

export const Field = styled.label`
  ${textRole('body-sm')}
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
  font-weight: 500;
`

export const Hint = styled.p`
  ${textRole('caption')}
  margin: 0;
  color: var(--color-muted-foreground);
`

export const Problem = styled(Hint)`
  color: var(--color-destructive);
`

/** The fields of a longer form, in two columns where the dialog is wide. */
export const Fields = styled.div`
  display: grid;
  gap: var(--space-md);
  min-width: 0;

  @media (min-width: 640px) {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: start;
  }
`

/** A field with a short one beside it. */
export const Pair = styled.div`
  display: grid;
  grid-template-columns: minmax(0, 1fr) 5.5rem;
  align-items: start;
  gap: var(--space-sm);
`

export const Wide = styled.div`
  @media (min-width: 640px) {
    grid-column: 1 / -1;
  }
`
