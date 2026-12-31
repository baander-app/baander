import { PrintedCover } from '@/features/reader/components/PrintedCover'
import { Card, CardLine, CardLink, CardText, CoverLink, NamesLine } from '@/shared/components/media-cards'
import { ContentText, ContentTextList } from '@/shared/typography'
import type { BookGroup } from '../api/types'
import { bookCountText } from '../lib/book-text'

/** An author or a series with the cover of its first book. Both open the list of its books. */
export function BookGroupCard({ group, route }: { group: BookGroup; route: string }) {
  return (
    <Card aria-label={group.name}>
      <CoverLink to={route} tabIndex={-1} aria-hidden="true">
        <PrintedCover source={group.coverUrl} />
      </CoverLink>
      <CardText>
        <CardLink to={route}>
          <ContentText text={group.name} textRole="body-sm" />
        </CardLink>
        {group.authors.length > 0 && <NamesLine><ContentTextList names={group.authors} textRole="caption" /></NamesLine>}
        <CardLine>{bookCountText(group.bookCount)}</CardLine>
      </CardText>
    </Card>
  )
}
