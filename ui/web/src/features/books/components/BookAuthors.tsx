import { Fragment } from 'react'
import { TextLink } from '@/shared/components/page-layout'
import { ContentText } from '@/shared/typography'
import { bookAuthorRoute } from '../lib/book-routes'

/** The authors of a book, each leading to their books. */
export function BookAuthors({ authors }: { authors: readonly string[] }) {
  return authors.map((author, index) => (
    <Fragment key={author}>
      {index > 0 && ', '}
      <TextLink to={bookAuthorRoute(author)}>
        <ContentText text={author} textRole="body-sm" />
      </TextLink>
    </Fragment>
  ))
}
