import { Podcast } from 'lucide-react'
import { SpokenCover, type CoverProps } from '@/features/spoken-audio/components/SpokenCover'

export function PodcastCover(cover: CoverProps) {
  return <SpokenCover {...cover} icon={Podcast} />
}
