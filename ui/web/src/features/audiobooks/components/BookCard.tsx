import { useRef } from 'react'
import { VideoContextActions } from '@/features/catalog/components/VideoActionMenu'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { FinishedMark } from '@/features/spoken-audio/components/FinishedMark'
import { isFinished, leftText, lengthText } from '@/features/spoken-audio/lib/listening'
import { Card, CardLine, CardLink, CardText, CoverButton, NamesLine } from '@/shared/components/media-cards'
import { useOpenByKey } from '@/shared/hooks/use-open-by-key'
import { ContentText, ContentTextList } from '@/shared/typography'
import type { Audiobook } from '../api/types'
import { useBookActions } from '../hooks/use-book-actions'
import { usePlayAction } from '../hooks/use-played-book'
import { bookRoute } from '../lib/audiobook-routes'
import { bookFullName, placeText } from '../lib/book-text'
import { BookCover } from './BookCover'

/** What stands below the title: who wrote the book, or where it belongs on the page of its series or author. */
type BookCardLine = 'authors' | 'place' | 'series'

function Line({ book, shows }: { book: Audiobook; shows: BookCardLine }) {
  const { authors, series } = book
  const place = placeText(book)

  if (shows === 'authors') {
    return authors.length > 0 && <NamesLine><ContentTextList names={authors} textRole="caption" /></NamesLine>
  }
  if (shows === 'place') return place && <NamesLine>{place}</NamesLine>

  return series && (
    <NamesLine>
      <ContentText text={series} textRole="caption" />
      {book.seriesPlace && `, book ${book.seriesPlace}`}
    </NamesLine>
  )
}

interface BookCardProps {
  book: Audiobook
  shows?: BookCardLine
}

/** A book among others: a click previews it, Enter opens it. */
export function BookCard({ book, shows = 'authors' }: BookCardProps) {
  const cover = useRef<HTMLButtonElement>(null)
  const openByKey = useOpenByKey(bookRoute(book.publicId))
  const actions = useBookActions(book, cover)
  const select = useSelectionStore(state => state.select)
  const selected = useSelectionStore(state => state.selectedType === 'audiobook' && state.selectedId === book.publicId)

  return (
    <VideoContextActions actions={actions}>
      <Card data-selected={selected} aria-label={bookFullName(book)}>
        <CoverButton
          ref={cover}
          type="button"
          aria-label={`Preview ${bookFullName(book)}`}
          aria-pressed={selected}
          onClick={() => select(book.publicId, 'audiobook')}
          onKeyDown={openByKey}
        >
          <BookCover source={book.coverUrl} />
        </CoverButton>
        <CardText>
          <CardLink to={bookRoute(book.publicId)}>
            <ContentText text={book.title} textRole="body-sm" />
          </CardLink>
          <Line book={book} shows={shows} />
          {isFinished(book.listening) ? <FinishedMark /> : <CardLine>{leftText(book) ?? lengthText(book.durationMs)}</CardLine>}
        </CardText>
      </Card>
    </VideoContextActions>
  )
}

/** A started book under Continue Listening, where a click goes on listening. */
export function ContinueListeningCard({ book }: { book: Audiobook }) {
  const cover = useRef<HTMLButtonElement>(null)
  const actions = useBookActions(book, cover)
  const play = usePlayAction(book)

  return (
    <VideoContextActions actions={actions}>
      <Card aria-label={bookFullName(book)}>
        <CoverButton
          ref={cover}
          type="button"
          aria-label={`${play.label} ${bookFullName(book)}`}
          onClick={play.run}
        >
          <BookCover source={book.coverUrl} />
        </CoverButton>
        <CardText>
          <CardLink to={bookRoute(book.publicId)}>
            <ContentText text={book.title} textRole="body-sm" />
          </CardLink>
          <Line book={book} shows="authors" />
          <CardLine>{leftText(book)}</CardLine>
        </CardText>
      </Card>
    </VideoContextActions>
  )
}
