import { useRef } from 'react'
import { PrintedPicture } from '@/features/reader/components/PrintedCover'
import { useHasBeenSeen } from '@/shared/hooks/use-has-been-seen'
import { useSmallPicture, useSmallPictures } from '../services/use-page-pictures'

interface PageCoverProps {
  issueId: string
  page: number
  className?: string
}

/** The small picture of a page in the place of a cover. It is asked for once it is on the screen. */
export function PageCover({ issueId, page, className }: PageCoverProps) {
  const cell = useRef<HTMLSpanElement>(null)
  const isSeen = useHasBeenSeen(cell, `${issueId} ${page}`)
  const pictures = useSmallPictures(issueId, isSeen ? [page] : [])

  return <PrintedPicture ref={cell} src={useSmallPicture(pictures, page)} className={className} />
}
