import { BookHeadphones } from 'lucide-react'
import { SpokenCover, type CoverProps } from '@/features/spoken-audio/components/SpokenCover'

export function BookCover(cover: CoverProps) {
  return <SpokenCover {...cover} icon={BookHeadphones} />
}
