import type { ReactNode } from 'react'
import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { VideoActionMenu } from '@/features/catalog/components/VideoActionMenu'
import { CardLine, NamesLine } from '@/shared/components/media-cards'
import { focusVisibleRing } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { markMenu } from '../lib/mark-notices'
import type { MemberMark } from '../lib/marks'
import { Line } from './line-style'
import { MarkLines } from './MarkLines'

const MarkLink = styled(Link)`
  display: grid;
  flex: 1;
  grid-template-columns: 2.5rem minmax(0, 1fr);
  gap: var(--space-md);
  align-items: center;
  padding: var(--space-sm);
  border-radius: var(--radius-md);
  color: var(--color-foreground);
  text-decoration: none;
  ${focusVisibleRing}

  &:hover { background-color: var(--color-hover); }
  &:hover :is(${CardLine}, ${NamesLine}, ${Line}) { color: var(--color-state-muted-foreground); }
`

const Names = styled.span`
  display: grid;
  min-width: 0;
`

const Title = styled(ContentText)`
  overflow: hidden;
  font-weight: 500;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const LongPlace = styled(NamesLine)`
  display: flex;
  gap: 0;

  > :last-child { flex: none; }
`

const LongName = styled.span`
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
`

/** A place behind a name that can be long, such as a story. Only the name is cut where the line is too short. */
export function PlaceBehindName({ name, children }: { name: ReactNode; children?: ReactNode }) {
  return (
    <LongPlace>
      <LongName>{name}</LongName>
      <span>{children}</span>
    </LongPlace>
  )
}

interface MarkRowProps {
  mark: MemberMark
  /** What the mark is in the words of the button for its menu. */
  name: string
  /** Where it leads. */
  route: string
  /** What a screen reader hears of a highlight, whose color says nothing to it. */
  label?: string
  cover: ReactNode
  title: string
  language?: string | null
  place: ReactNode
  onWriteNote: () => void
  onRemove: () => void
}

/** A mark in the list of all issues or books, with the name of what it is in. */
export function MarkRow({ mark, name, route, label, cover, title, language, place, onWriteNote, onRemove }: MarkRowProps) {
  return (
    <VideoActionMenu label={`Actions for the ${name}`} actions={markMenu(mark, onWriteNote, onRemove)}>
      <MarkLink to={route} aria-label={label}>
        {cover}
        <Names>
          <Title text={title} language={language} textRole="body" />
          {place}
          <MarkLines mark={mark} />
        </Names>
      </MarkLink>
    </VideoActionMenu>
  )
}
