import {
  BookHeadphones,
  BookOpen,
  Film,
  Mic2,
  Music,
  Podcast,
  Tv,
  type LucideIcon,
} from 'lucide-react'
import type { MediaType } from './stores/media-mode-store'

/** The icon of each kind of media, in the row that chooses one and in place of a missing picture. */
export const MEDIA_TYPE_ICONS: Record<MediaType, LucideIcon> = {
  music: Music,
  movies: Film,
  tv: Tv,
  podcasts: Podcast,
  audiobooks: BookHeadphones,
  concerts: Mic2,
  ebooks: BookOpen,
}
