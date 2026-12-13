import { useEffect } from 'react'
import { toast } from 'sonner'
import { Button } from '@/shared/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { useTranslation } from '@/shared/i18n'
import {
  isOwnPartyNotice,
  isPartyRefusal,
  ownPartyNoticeMessage,
  partyRefusalMessage,
} from '../refusal-messages'
import { confirmPartySwitch } from '../services/party-entry'
import { usePartyEntryStore } from '../stores/party-entry-store'
import { usePartyStore } from '../stores/party-store'

/** Asks before a join or a start takes the user out of the party they are in. */
function PartySwitchPrompt() {
  const { t } = useTranslation()
  const pending = usePartyEntryStore(state => state.pendingSwitch)
  const dismiss = usePartyEntryStore(state => state.dismissSwitch)
  const joining = pending?.entry.action === 'join'

  return (
    <Dialog
      open={pending !== null}
      onOpenChange={open => {
        if (!open) {
          dismiss()
        }
      }}
    >
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t(joining ? 'party.entry.switch.joinTitle' : 'party.entry.switch.startTitle')}</DialogTitle>
          <DialogDescription>{t('party.entry.switch.body')}</DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <Button variant="ghost" onClick={dismiss}>{t('party.entry.switch.cancel')}</Button>
          <Button onClick={confirmPartySwitch}>
            {t(joining ? 'party.entry.switch.join' : 'party.entry.switch.start')}
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}

/**
 * Tells the user why their own part in a party ended, and what a party refused over the socket.
 * The other members hear of a removal from the party panel; an ended party opens its recap.
 */
function usePartyOwnNotices(): void {
  const { t } = useTranslation()

  useEffect(() => usePartyStore.subscribe((state, previous) => {
    const notice = state.notice
    if (notice !== null && notice !== previous.notice && isOwnPartyNotice(notice.notice)
      && notice.notice !== 'party_ended' && notice.notice !== 'party_ended_by_administrator') {
      toast.error(ownPartyNoticeMessage(notice.notice, t))
    }
    const refusal = state.refusal
    if (refusal !== null && refusal !== previous.refusal && isPartyRefusal(refusal.reason)) {
      toast.error(partyRefusalMessage(refusal.reason, t))
    }
  }), [t])
}

/** The prompts and notices that come with joining and starting parties, mounted once in the app shell. */
export function PartyEntryPrompts() {
  usePartyOwnNotices()
  return <PartySwitchPrompt />
}
