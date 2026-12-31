import { MediaTypeHomePage } from '@/shared/components/media-type-home-page'

export function ConcertsHomePage() {
  return (
    <MediaTypeHomePage
      title="Concerts"
      subtitle="Your concert recordings"
      mediaType="concerts"
      recentLabel="Recently Watched"
      emptyText="No concerts watched yet"
    />
  )
}
