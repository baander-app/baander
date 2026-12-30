import { LoadingCards } from '@/shared/components/load-notices'

/** The place of cards with square covers. */
export function LoadingCovers({ label }: { label: string }) {
  return <LoadingCards label={label} ratio="7 / 10" />
}
