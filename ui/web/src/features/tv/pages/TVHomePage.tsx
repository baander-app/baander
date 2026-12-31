import { MediaTypeHomePage } from '@/shared/components/media-type-home-page'

export function TVHomePage() {
  return (
    <MediaTypeHomePage
      title="TV Shows"
      subtitle="Your TV show collection"
      mediaType="tv"
      recentLabel="Continue Watching"
      emptyText="No shows watched yet"
    />
  )
}
