import type { MouseEvent, ReactNode } from 'react'
import { useMatch } from 'react-router-dom'
import styled from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { isGone } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage, TextLink } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import { ContentText, ContentTextList } from '@/shared/typography'
import { useAdministeredAudiobook, useAudiobook } from '../api/hooks'
import type { AudiobookDetail } from '../api/types'
import { useStartBookCorrection } from '../hooks/book-correction-context'
import { playLabel, useFinishedMarkActions } from '../hooks/use-book-actions'
import { bookRoute, seriesRoute } from '../lib/audiobook-routes'
import { BOOK_CORRECTIONS } from '../lib/book-corrections'
import { fileCountText } from '../lib/book-text'
import { isFinished, leftText, lengthText } from '../lib/listening'
import { playAudiobook } from '../services/play-audiobook'
import { AuthorLinks } from './AuthorLinks'
import { BookCover } from './BookCover'
import { FileRows, FileTexts } from './BookFiles'
import { FinishedMark } from './FinishedMark'

const Panel = styled.div`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
  padding-bottom: var(--space-md);
`

const Cover = styled(BookCover)`
  border-radius: var(--radius-lg);
`

const Names = styled.div`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
  overflow-wrap: anywhere;

  h2, p {
    margin: 0;
  }
`

const Line = styled.p`
  ${textRole('body-sm')}
`

const Facts = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Actions = styled.div`
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-sm);
`

/** The paragraphs of a description stand as its source set them. */
const Description = styled(ContentText)`
  margin: 0;
  overflow-wrap: anywhere;
  white-space: pre-line;
`

const Administration = styled.section`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
  border-top: 1px solid var(--color-border);
  padding-top: var(--space-md);
`

const AdministrationTitle = styled.h3`
  ${textRole('body')}
  margin: 0;
  font-weight: 600;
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

function Labelled({ label, children }: { label: string; children: ReactNode }) {
  return <Line>{label} {children}</Line>
}

function BookDetails({ book }: { book: AudiobookDetail }) {
  const { publicId, authors, narrators, series, seriesPlace, year, publisher, description } = book
  const isAdmin = useIsAdmin()
  const isOpen = useMatch(bookRoute(publicId)) !== null
  const marks = useFinishedMarkActions(book)
  const facts = [lengthText(book.durationMs), year, publisher, leftText(book)].filter(fact => fact !== null)

  return (
    <Panel>
      <Cover source={book.coverUrl} />
      <Names>
        <ContentText text={book.title} textRole="title" element="h2" />
        {book.subtitle && <ContentText text={book.subtitle} textRole="subtitle" element="p" />}
        {authors.length > 0 && <Labelled label="By"><AuthorLinks authors={authors} /></Labelled>}
        {narrators.length > 0 && (
          <Labelled label="Read by"><ContentTextList names={narrators} textRole="body-sm" /></Labelled>
        )}
        {series && (
          <Labelled label={seriesPlace ? `Book ${seriesPlace} of` : 'Part of'}>
            <TextLink to={seriesRoute(series)}><ContentText text={series} textRole="body-sm" /></TextLink>
          </Labelled>
        )}
        <Facts>{facts.join(' · ')}</Facts>
        {isFinished(book.listening) && <FinishedMark />}
      </Names>
      <Actions>
        <Button onClick={() => playAudiobook(publicId)}>{playLabel(book)}</Button>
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
