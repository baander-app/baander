import {
  deletePartyInvitationRevoke,
  deletePartyMemberRemove,
  deletePartySessionDeclineInvitation,
  deletePartySessionEnd,
  postPartyJoinRequestAdmit,
  postPartyJoinRequestDecline,
  postPartyMemberTransferHost,
  postPartyPlaybackCommand,
  postPartyPlaybackReturn,
  postPartyQueueMove,
  postPartyQueueRemove,
  postPartySessionLeave,
  putPartyInvitationInvite,
  type SteerPartyRequestAction,
} from '@/shared/api-client/gen/endpoints'
import { usePartyStore } from '../stores/party-store'
import { usePartyViewStore } from '../stores/party-view-store'
import { activePartySocket } from './party-socket'

// The party panel's actions go over HTTP, so they work while the party socket reconnects; the
// party state they change arrives as the socket's next `party.state`.

/** A command's ID; the server answers the same command sent again with it and changes nothing. */
function requestId(): string {
  return crypto.randomUUID()
}

/** Stops showing the party here at once; the server's `left` or `party_ended` notice follows. */
function forgetParty(): void {
  const socket = activePartySocket()
  if (socket === null) {
    usePartyStore.getState().unfollow()
    return
  }
  socket.unfollow()
}

export async function steerParty(sessionId: string, action: SteerPartyRequestAction, enabled?: boolean): Promise<void> {
  await postPartyPlaybackCommand(sessionId, {
    requestId: requestId(),
    action,
    ...(enabled === undefined ? {} : { enabled }),
  })
}

export async function returnToParty(sessionId: string): Promise<void> {
  await postPartyPlaybackReturn(sessionId, { requestId: requestId() })
}

/** Moves a waiting item to the place among the waiting items, counted from 0. */
export async function moveQueueItem(sessionId: string, itemId: string, index: number): Promise<void> {
  await postPartyQueueMove(sessionId, itemId, {
    requestId: requestId(),
    index,
  })
}

export async function removeQueueItem(sessionId: string, itemId: string): Promise<void> {
  await postPartyQueueRemove(sessionId, itemId, { requestId: requestId() })
}

export async function admitJoinRequest(sessionId: string, userId: string): Promise<void> {
  await postPartyJoinRequestAdmit(sessionId, userId)
}

export async function declineJoinRequest(sessionId: string, userId: string): Promise<void> {
  await postPartyJoinRequestDecline(sessionId, userId)
}

export async function inviteToParty(sessionId: string, userId: string): Promise<void> {
  await putPartyInvitationInvite(sessionId, userId)
}

/** Takes back an invitation; one whose user has joined meanwhile stays, and the request is refused. */
export async function withdrawInvitation(sessionId: string, userId: string): Promise<void> {
  await deletePartyInvitationRevoke(sessionId, userId, { unlessJoined: true })
}

/** Turns down the user's own invitation; they may still join from the party's link. */
export async function declineInvitation(sessionId: string): Promise<void> {
  await deletePartySessionDeclineInvitation(sessionId)
}

export async function transferHost(sessionId: string, userId: string): Promise<void> {
  await postPartyMemberTransferHost(sessionId, { newHostUserId: userId })
}

export async function removeMember(sessionId: string, userId: string): Promise<void> {
  await deletePartyMemberRemove(sessionId, userId)
}

export async function leaveParty(sessionId: string): Promise<void> {
  await postPartySessionLeave(sessionId)
  forgetParty()
}

/** Ends the party and shows its recap here, whether or not the socket hears `party_ended`. */
export async function endParty(sessionId: string): Promise<void> {
  await deletePartySessionEnd(sessionId)
  usePartyViewStore.getState().showRecap({
    sessionId,
    endedByAdministrator: false,
  })
  forgetParty()
}
