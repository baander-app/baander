import styled, { css } from 'styled-components'
import { CardLine, CardLink } from '@/shared/components/media-cards'

/** The year is the part of a name that an ellipsis in one line would cut off, and a story can be long. */
const twoLines = css`
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  overflow-wrap: anywhere;
  white-space: normal;
`

/** The name of an issue that leads to it. */
export const IssueLink = styled(CardLink)`
  ${twoLines}

  /* A story is as heavy as the numbers and dates beside it in a list. */
  > span { font-weight: inherit; }
`

/** The name of an issue below that of its title. */
export const IssueLine = styled(CardLine)`
  ${twoLines}
`
