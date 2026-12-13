import { useEffect } from 'react'
import { Navigate } from 'react-router-dom'
import type { PartyKind } from '../services/party-entry'
import { activePartySocket } from '../services/party-socket'
import { openPartyView } from '../services/party-view'
import { usePartyStore } from '../stores/party-store'
import { PartyStage } from './PartyStage'

interface PartyMemberHomeProps {
  publicId: string
  kind: PartyKind
}

/**
 * What the party's link shows a member: a watch party's stage in the main area, or for a jam the
 * library home with the party beside it. Either way the party opens in the panel.
 */
export function PartyMemberHome({ publicId, kind }: PartyMemberHomeProps) {
  useEffect(() => {
    if (usePartyStore.getState().sessionId !== publicId) {
      activePartySocket()?.follow(publicId)
    }
    openPartyView()
  }, [publicId])

  if (kind === 'jam') {
    return <Navigate to="/music" replace />
  }
  return <PartyStage publicId={publicId} />
}
