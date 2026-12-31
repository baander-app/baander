import { useCallback, useEffect, useMemo, useSyncExternalStore } from 'react'
import { captureOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { PagePictures, type PagePicture, type ShownPages } from './page-pictures'
import type { PictureLine } from './picture-line'
import { SmallPictures } from './small-pictures'

/** The pages of a joined list, which an effect compares by value. */
function pagesIn(joined: string): number[] {
  return joined === '' ? [] : joined.split(',').map(Number)
}

/** The pictures of an issue, which go with the component and when the member's access changes. */
function useOwnPictures<T extends PictureLine>(Pictures: new (issueId: string) => T, issueId: string): T {
  const { generation } = useSyncExternalStore(subscribeOwnership, captureOwnership)
  // eslint-disable-next-line react-hooks/exhaustive-deps -- a new generation needs pictures of its own.
  const pictures = useMemo(() => new Pictures(issueId), [Pictures, issueId, generation])
  useEffect(() => () => pictures.clear(), [pictures])

  return pictures
}

/** The pictures for the pages that are shown. */
export function usePagePictures(issueId: string, { pages, pageCount, forward, large }: ShownPages): PagePictures {
  const pictures = useOwnPictures(PagePictures, issueId)
  const shown = pages.join()
  const sharpened = large.join()

  useEffect(() => {
    pictures.show({ pages: pagesIn(shown), pageCount, forward, large: pagesIn(sharpened) })
  }, [pictures, shown, pageCount, forward, sharpened])

  return pictures
}

export function usePagePicture(pictures: PagePictures, page: number): PagePicture {
  const picture = useCallback(() => pictures.picture(page), [pictures, page])

  return useSyncExternalStore(pictures.subscribe, picture)
}

/**
 * The small pictures of `pages`, which stand in the order of need. What leaves again within a frame,
 * as while the overview goes to its place or is thrown past many rows, is not asked for.
 */
export function useSmallPictures(issueId: string, pages: readonly number[]): SmallPictures {
  const pictures = useOwnPictures(SmallPictures, issueId)
  const wanted = pages.join()

  useEffect(() => {
    const frame = requestAnimationFrame(() => {
      pictures.show(pagesIn(wanted))
    })

    return () => cancelAnimationFrame(frame)
  }, [pictures, wanted])

  return pictures
}

export function useSmallPicture(pictures: SmallPictures, page: number): string | null {
  const src = useCallback(() => pictures.src(page), [pictures, page])

  return useSyncExternalStore(pictures.subscribe, src)
}
