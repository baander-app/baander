import { UserPlus } from 'lucide-react'
import { toast } from 'sonner'
import { Button } from '@/shared/components/ui/button'
import {
  Tooltip,
  TooltipContent,
  TooltipProvider,
  TooltipTrigger,
} from '@/shared/components/ui/tooltip'
import { useTranslation } from '@/shared/i18n'
import { useMayHostParties } from '../hooks/use-may-host'
import { usePartyLanding } from '../hooks/use-party-landing'
import { partyFailureMessage } from '../refusal-messages'
import { requestPartyEntry, type PartyKind, type PartyPlayback } from '../services/party-entry'

interface PartyInviteButtonProps {
  kind: PartyKind
  /** The playback the party starts from, read at the tap; null while nothing plays. */
  playback: () => PartyPlayback | null
  iconSize?: number
  /** Runs once the party exists, before the user is taken to it. */
  onEntered?: () => void
}

/**
 * Invite people: turns the user's playback into a party of the kind, at the same item, position
 * and queue, then opens the party with its link ready to share. Only a user who may host sees it.
 */
export function PartyInviteButton({ kind, playback, iconSize = 16, onEntered }: PartyInviteButtonProps) {
  const { t } = useTranslation()
  const mayHost = useMayHostParties()
  const land = usePartyLanding()
  if (!mayHost) {
    return null
  }

  const invite = () => {
    const from = playback()
    if (from === null) {
      return
    }
    requestPartyEntry({
      entry: {
        action: 'invite',
        kind,
        playback: from,
      },
      onEntered: partyId => {
        onEntered?.()
        land(kind, partyId)
      },
      onFailed: error => {
        toast.error(partyFailureMessage(error, t))
      },
    })
  }

  return (
    <TooltipProvider delayDuration={500}>
      <Tooltip>
        <TooltipTrigger asChild>
          <Button variant="ghost" size="icon" aria-label={t('party.entry.invitePeople')} onClick={invite}>
            <UserPlus size={iconSize} />
          </Button>
        </TooltipTrigger>
        <TooltipContent>{t('party.entry.invitePeople')}</TooltipContent>
      </Tooltip>
    </TooltipProvider>
  )
}
