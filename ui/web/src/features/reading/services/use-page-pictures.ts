import { useCallback, useEffect, useMemo, useSyncExternalStore } from 'react'
import { captureOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { PagePictures, type PagePicture, type ShownPages } from './page-pictures'

/** The pictures of an issue for the pages that are shown. They go when the member's access changes. */
export function usePagePictures(issueId: string, { pages, pageCount, forward, large }: ShownPages): PagePictures {
  const { generation } = useSyncExternalStore(subscribeOwnership, captureOwnership)
  // eslint-disable-next-line react-hooks/exhaustive-deps -- a new generation needs pictures of its own.
  const pictures = useMemo(() => new PagePictures(issueId), [issueId, generation])
  const shown = pages.join()

  useEffect(() => () => pictures.clear(), [pictures])
  useEffect(() => {
    pictures.show({ pages: shown.split(',').map(Number), pageCount, forward, large })
  }, [pictures, shown, pageCount, forward, large])

  return pictures
}

export function usePagePicture(pictures: PagePictures, page: number): PagePicture {
  const picture = useCallback(() => pictures.picture(page), [pictures, page])

  return useSyncExternalStore(pictures.subscribe, picture)
}
