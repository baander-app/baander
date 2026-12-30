import { Fragment } from 'react'
import { TextLink } from '@/shared/components/page-layout'
import { ContentText } from '@/shared/typography'
import { authorRoute } from '../lib/audiobook-routes'

/** The authors of a book, each leading to their books. */
export function AuthorLinks({ authors }: { authors: readonly string[] }) {
  return authors.map((author, index) => (
    <Fragment key={author}>
      {index > 0 && ', '}
      <TextLink to={authorRoute(author)}>
        <ContentText text={author} textRole="body-sm" />
      </TextLink>
    </Fragment>
  ))
}
