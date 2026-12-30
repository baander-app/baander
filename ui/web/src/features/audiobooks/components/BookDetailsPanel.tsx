import type { MouseEvent } from 'react'
import { useMatch } from 'react-router-dom'
import styled from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import {
  Actions,
  Administration,
  AdministrationTitle,
  Facts,
  Names,
  Panel,
} from '@/features/spoken-audio/components/details-styles'
import { FinishedMark } from '@/features/spoken-audio/components/FinishedMark'
import { LabelledLine } from '@/features/spoken-audio/components/LabelledLine'
import { isFinished, leftText, lengthText } from '@/features/spoken-audio/lib/listening'
import { isGone } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage, TextLink } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { Spinner } from '@/shared/components/ui/spinner'
import { ContentText, ContentTextList } from '@/shared/typography'
import { useAdministeredAudiobook, useAudiobook } from '../api/hooks'
import type { AudiobookDetail } from '../api/types'
import { useStartBookCorrection } from '../hooks/book-correction-context'
import { useFinishedMarkActions } from '../hooks/use-book-actions'
import { usePlayAction } from '../hooks/use-played-book'
import { bookRoute, seriesRoute } from '../lib/audiobook-routes'
import { BOOK_CORRECTIONS } from '../lib/book-corrections'
import { fileCountText } from '../lib/book-text'
import { AuthorLinks } from './AuthorLinks'
import { BookCover } from './BookCover'
import { FileRows, FileTexts } from './BookFiles'

const Cover = styled(BookCover)`
  border-radius: var(--radius-lg);
`

/** The paragraphs of a description stand as its source set them. */
const Description = styled(ContentText)`
  margin: 0;
  overflow-wrap: anywhere;
  white-space: pre-line;
`

function Files({ bookId }: { bookId: string }) {
  const book = useAdministeredAudiobook(bookId)

  if (book.isLoadingError) return <RetryNotice message="The files could not be loaded." retry={book.refetch} />
  if (!book.data) return <PageMessage role="status">Loading files…</PageMessage>
  const { files } = book.data.data

  return (
    <>
      <AdministrationTitle>{fileCountText(files.length)}</AdministrationTitle>
      <FileRows label="Files" files={files} tabIndex={0}>{file => <FileTexts file={file} />}</FileRows>
    </>
  )
}

function AdministrationOf({ book }: { book: AudiobookDetail }) {
  const start = useStartBookCorrection()

  return (
    <Administration aria-label="Files and corrections">
      <Files bookId={book.publicId} />
      <Actions>
        {start && BOOK_CORRECTIONS.map(({ kind, label }) => (
          <Button
            key={kind}
            variant="outline"
            size="sm"
            onClick={(event: MouseEvent<HTMLButtonElement>) => start({ kind, book }, event.currentTarget)}
          >
            {label}
          </Button>
        ))}
      </Actions>
    </Administration>
  )
}

function BookDetails({ book }: { book: AudiobookDetail }) {
  const { publicId, authors, narrators, series, seriesPlace, year, publisher, description } = book
  const isAdmin = useIsAdmin()
  const isOpen = useMatch(bookRoute(publicId)) !== null
  const play = usePlayAction(book)
  const marks = useFinishedMarkActions(book)
  const facts = [lengthText(book.durationMs), year, publisher, leftText(book)].filter(fact => fact !== null)

  return (
    <Panel>
      <Cover source={book.coverUrl} />
      <Names>
        <ContentText text={book.title} textRole="title" element="h2" />
        {book.subtitle && <ContentText text={book.subtitle} textRole="subtitle" element="p" />}
        {authors.length > 0 && <LabelledLine label="By"><AuthorLinks authors={authors} /></LabelledLine>}
        {narrators.length > 0 && (
          <LabelledLine label="Read by"><ContentTextList names={narrators} textRole="body-sm" /></LabelledLine>
        )}
        {series && (
          <LabelledLine label={seriesPlace ? `Book ${seriesPlace} of` : 'Part of'}>
            <TextLink to={seriesRoute(series)}><ContentText text={series} textRole="body-sm" /></TextLink>
          </LabelledLine>
        )}
        <Facts>{facts.join(' · ')}</Facts>
        {isFinished(book.listening) && <FinishedMark />}
      </Names>
      <Actions>
        <Button aria-busy={play.isStarting} onClick={play.run}>
          {play.isStarting && <Spinner size={14} />}
          {play.label}
        </Button>
        {marks.map(({ label, run, disabled }) => (
          <Button key={label} variant="outline" disabled={disabled} onClick={run}>{label}</Button>
        ))}
      </Actions>
      {!isOpen && <TextLink to={bookRoute(publicId)}>All chapters</TextLink>}
      {description && <Description text={description} textRole="body-sm" element="p" />}
      {isAdmin && <AdministrationOf book={book} />}
    </Panel>
  )
}

export function BookDetailsPanel({ bookId }: { bookId: string }) {
  const book = useAudiobook(bookId)

  if (isGone(book.error)) return <PageMessage role="status">This audiobook is no longer in your libraries.</PageMessage>
  if (book.isLoadingError) return <RetryNotice message="The audiobook could not be loaded." retry={book.refetch} />
  if (!book.data) return <PageMessage role="status">Loading audiobook…</PageMessage>

  return <BookDetails key={bookId} book={book.data.data} />
}
