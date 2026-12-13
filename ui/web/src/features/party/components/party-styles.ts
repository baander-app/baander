import styled from 'styled-components'
import { ContentText } from '@/shared/typography'
import { textRole } from '@/shared/theme'

/** One part of the party panel; the panel stays flat, so parts are set apart by space alone. */
export const PanelSection = styled.section`
  display: flex;
  flex-direction: column;
  gap: var(--space-sm);
  min-width: 0;
`

export const SectionLabel = styled.h3`
  margin: 0;
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

export const ItemList = styled.ul`
  display: flex;
  flex-direction: column;
  gap: 2px;
  margin: 0;
  padding: 0;
  list-style: none;
`

/** A standard list row: 48px tall at least, growing with taller scripts instead of clipping them. */
export const ItemRow = styled.li`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-height: 3rem;
  min-width: 0;
  padding: var(--space-xs) var(--space-sm);
  border-radius: var(--radius-md);
`

export const ItemText = styled.div`
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
`

export const ItemLine = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;
`

/** A content name in a row: one line, cut with an ellipsis, in the item's own language. */
export const ItemName = styled(ContentText)`
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-foreground);
`

export const ItemDetail = styled(ContentText)`
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-muted-foreground);
`

export const Muted = styled.p`
  margin: 0;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

export const ErrorText = styled.p`
  margin: 0;
  ${textRole('caption')}
  color: var(--color-destructive);
`

export const Actions = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
`

export const VisuallyHidden = styled.span`
  position: absolute;
  width: 1px;
  height: 1px;
  margin: -1px;
  padding: 0;
  overflow: hidden;
  clip: rect(0, 0, 0, 0);
  white-space: nowrap;
  border: 0;
`
