import { LoadingCards } from '@/shared/components/load-notices'

/** The place of cards with square covers. */
export function LoadingBooks({ label }: { label: string }) {
  return <LoadingCards label={label} ratio="7 / 10" />
}
