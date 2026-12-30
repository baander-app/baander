import {
  Home,
  Disc,
  Mic2,
  Music,
  Tag,
  ListMusic,
  Star,
  Sparkles,
  Radio,
  Play,
  TrendingUp,
  MapPin,
  Book,
  BookOpen,
  Bookmark,
  Layers,
  Settings,
  SlidersHorizontal,
  Search,
  Clock,
  Film,
  Tv,
  Podcast,
  Users,
  Download,
  type LucideIcon,
} from 'lucide-react'

/** Each icon that a sidebar item can have, under the one name the editor offers. */
const SIDEBAR_ICONS: Record<string, LucideIcon> = {
  home: Home,
  disc: Disc,
  'mic-2': Mic2,
  music: Music,
  tag: Tag,
  'list-music': ListMusic,
  star: Star,
  sparkles: Sparkles,
  radio: Radio,
  play: Play,
  'trending-up': TrendingUp,
  'map-pin': MapPin,
  book: Book,
  'book-open': BookOpen,
  bookmark: Bookmark,
  layers: Layers,
  settings: Settings,
  'sliders-horizontal': SlidersHorizontal,
  search: Search,
  clock: Clock,
  film: Film,
  tv: Tv,
  podcast: Podcast,
  users: Users,
  download: Download,
}

/** The names that the desktop client writes for some of the same icons. */
const DESKTOP_ICON_NAMES: Record<string, string> = {
  browse: 'disc',
  albums: 'disc',
  artists: 'mic-2',
  songs: 'music',
  genres: 'tag',
  playlists: 'list-music',
  favorites: 'star',
  recommended: 'sparkles',
  party: 'users',
  movies: 'film',
  podcasts: 'podcast',
  concerts: 'mic-2',
  ebooks: 'book-open',
  equalizer: 'sliders-horizontal',
}

export function getSidebarIcon(key: string): LucideIcon {
  return SIDEBAR_ICONS[DESKTOP_ICON_NAMES[key] ?? key] ?? Disc
}

export { SIDEBAR_ICONS }
