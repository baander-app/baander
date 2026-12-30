import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

/** The one line at the top of a page about one book, author or series. */
export const Header = styled.header`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;
`

/** One line where the facts fit beside the title; on a phone they go below it. */
export const Names = styled.div`
  display: flex;
  flex: 1;
  flex-wrap: wrap;
  align-items: baseline;
  column-gap: var(--space-md);
  min-width: 0;
`

export const Title = styled(ContentText)`
  min-width: 0;
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

export const Fact = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
  font-variant-numeric: tabular-nums;
`
