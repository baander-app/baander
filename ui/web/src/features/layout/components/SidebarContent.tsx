import { useLocation } from 'react-router-dom'
import styled from 'styled-components'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { hasDownloadBridge } from '@/features/downloads/services/download-bridge'
import { useLibraries } from '@/features/library/hooks/use-libraries'
import { useSidebarStore, type SidebarItemData } from '../stores/sidebar-store'
import { MEDIA_TYPE_LABELS, useMediaModeStore, type MediaType } from '../stores/media-mode-store'
import { currentItem } from '../schemas/current-item'
import { shownSections } from '../schemas/shown-sections'
import { SidebarSection } from './SidebarSection'
import { SidebarRecentItems } from './SidebarRecentItems'
import { useRecentItems } from '../hooks/use-recent-items'

const Nav = styled.nav`
  min-height: 0;
  flex: 1;
  position: relative;
  overflow-y: auto;

  & > * + * {
    margin-top: 0.125rem;
  }
`

/** The media types whose home lists what was begun, and which the history of plays does not hold. */
const KEEPS_ITS_OWN_PLACES: ReadonlySet<MediaType> = new Set(['podcasts', 'audiobooks', 'ebooks'])

interface SidebarContentProps {
  onItemClick?: (item: SidebarItemData) => void
}

interface SectionsProps extends SidebarContentProps {
  tvLibraries?: SidebarItemData[]
}

function Sections({ onItemClick, tvLibraries }: SectionsProps) {
  const activeMedia = useMediaModeStore((s) => s.activeMedia)
  const sections = useSidebarStore((s) => s.schemas[activeMedia].sections)
  const guest = useAuthStore((s) => s.user?.guest === true)
  const location = useLocation()
  const audience = {
    guest,
    downloads: hasDownloadBridge(),
  }

  const shown = shownSections(sections, audience, tvLibraries)
  const current = currentItem(shown, location)

  return shown.map((section, index) => (
    <SidebarSection
      key={section.id}
      id={section.id}
      label={section.label}
      items={section.items}
      current={current}
      isFirst={index === 0}
      onItemClick={onItemClick}
    />
  ))
}

/** The member's TV libraries are not stored with the sections, because nobody can customize them. */
function TvSections({ onItemClick }: SidebarContentProps) {
  const { data: libraries = [] } = useLibraries('tv_show')
  const items = libraries.map((library): SidebarItemData => ({
    id: library.publicId,
    type: 'page_link',
    label: library.name,
    icon: '',
    config: { route: `/tv/shows?library=${encodeURIComponent(library.publicId)}` },
  }))

  return <Sections tvLibraries={items} onItemClick={onItemClick} />
}

function RecentlyPlayed({ media }: { media: MediaType }) {
  const { items, isLoading } = useRecentItems({ limit: 5, mediaType: media })

  return <SidebarRecentItems items={items} isLoading={isLoading} />
}

export function SidebarContent({ onItemClick }: SidebarContentProps) {
  const activeMedia = useMediaModeStore((s) => s.activeMedia)

  return (
    <Nav aria-label={MEDIA_TYPE_LABELS[activeMedia]}>
      {activeMedia === 'tv'
        ? <TvSections onItemClick={onItemClick} />
        : <Sections onItemClick={onItemClick} />}
      {!KEEPS_ITS_OWN_PLACES.has(activeMedia) && <RecentlyPlayed media={activeMedia} />}
    </Nav>
  )
}
