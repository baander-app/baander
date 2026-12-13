import { VisuallyHidden } from 'radix-ui'
import styled from 'styled-components'
import { useVideoPresentation } from '@/features/catalog/stores/video-presentation-store'
import { Sheet, SheetContent, SheetTitle } from '@/shared/components/ui/sheet'
import { useTranslation } from '@/shared/i18n'
import { useNarrowLayout, usePartyViewAvailable } from '../hooks/use-party-view'
import { usePartyViewStore } from '../stores/party-view-store'
import { PartyPanel } from './PartyPanel'

/**
 * Beside the watch-party stage the sheet peeks at half the screen's height: the stage keeps the
 * video in its own shape at the top of the main area, above the peek.
 */
const Content = styled(SheetContent)`
  max-height: 85dvh;
  padding: var(--space-md);
  border-top: 1px solid var(--color-border);
  border-radius: var(--radius-xl) var(--radius-xl) 0 0;

  &[data-peek='true'] {
    max-height: 50dvh;
  }
`

/**
 * The party below the context panel's width, where the panel stays closed: a bottom sheet over
 * the page. It shows only while the window is that narrow. While the watch-party stage is on
 * screen the sheet peeks without covering the page, so the video and its controls stay in reach.
 */
export function PartySheet() {
  const { t } = useTranslation()
  const narrow = useNarrowLayout()
  const open = usePartyViewStore(state => state.sheetOpen)
  const available = usePartyViewAvailable()
  const closeSheet = usePartyViewStore(state => state.closeSheet)
  const peek = useVideoPresentation(state => state.stageShown)

  return (
    <Sheet modal={!peek} open={narrow && open && available} onOpenChange={next => { if (!next) closeSheet() }}>
      <Content
        side="bottom"
        aria-describedby={undefined}
        data-peek={peek}
        onInteractOutside={event => {
          if (peek) {
            event.preventDefault()
          }
        }}
      >
        <SheetTitle asChild>
          <VisuallyHidden.Root>{t('party.tab')}</VisuallyHidden.Root>
        </SheetTitle>
        <PartyPanel />
      </Content>
    </Sheet>
  )
}
