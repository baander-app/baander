import styled from 'styled-components'
import { Sheet, SheetContent, SheetTitle } from '@/shared/components/ui/sheet'
import { useTranslation } from '@/shared/i18n'
import { useNarrowLayout, usePartyViewAvailable } from '../hooks/use-party-view'
import { usePartyViewStore } from '../stores/party-view-store'
import { PartyPanel } from './PartyPanel'
import { VisuallyHidden } from './party-styles'

const Content = styled(SheetContent)`
  max-height: 85dvh;
  padding: var(--space-md);
  border-top: 1px solid var(--color-border);
  border-radius: var(--radius-xl) var(--radius-xl) 0 0;
`

/**
 * The party below the context panel's width, where the panel stays closed: a bottom sheet over
 * the page. It shows only while the window is that narrow.
 */
export function PartySheet() {
  const { t } = useTranslation()
  const narrow = useNarrowLayout()
  const open = usePartyViewStore(state => state.sheetOpen)
  const available = usePartyViewAvailable()
  const closeSheet = usePartyViewStore(state => state.closeSheet)

  return (
    <Sheet open={narrow && open && available} onOpenChange={next => { if (!next) closeSheet() }}>
      <Content side="bottom" aria-describedby={undefined}>
        <SheetTitle asChild>
          <VisuallyHidden>{t('party.tab')}</VisuallyHidden>
        </SheetTitle>
        <PartyPanel />
      </Content>
    </Sheet>
  )
}
