import { SkipLink } from '@/shared/components/skip-link'
import { useContextPanelStore } from '../stores/context-panel-store'

/** The way past the navigation, away while an open issue or book covers it. */
export function SkipNavigation() {
  const isCovered = useContextPanelStore(state => state.isCovered)

  return !isCovered && <SkipLink />
}
