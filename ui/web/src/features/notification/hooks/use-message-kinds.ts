import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  getGetNotificationPreferenceIndexQueryKey,
  putNotificationPreferenceUpdate,
  useGetNotificationPreferenceIndex,
  type GetNotificationPreferenceIndex200,
} from '@/shared/api-client/gen/endpoints'
import { useLiveCoordinator } from '@/shared/live/context'
import { useReadOnOpen } from './use-read-on-open'

/** The kinds of messages that a member chooses, in the order of the settings. The others have no choice to make. */
const KINDS = ['podcasts', 'party', 'background_jobs', 'security'] as const
const CHANNELS = ['in_app', 'push', 'email'] as const

export type MessageKindName = (typeof KINDS)[number]
export type MessageChannel = (typeof CHANNELS)[number]

export interface ChannelChoice {
  channel: MessageChannel
  isOn: boolean
}

export interface MessageKind {
  name: MessageKindName
  choices: ChannelChoice[]
}

export interface MessageKinds {
  kinds: MessageKind[]
  /** The channels that at least one kind offers. */
  channels: MessageChannel[]
}

/** The offered choices of each kind. A kind without any is left out. */
function kindsOf({ data = [] }: GetNotificationPreferenceIndex200): MessageKinds {
  const offered = data.filter(({ isOffered }) => isOffered)
  const kinds = KINDS
    .map(name => ({
      name,
      choices: CHANNELS.flatMap(channel => offered
        .filter(choice => choice.category === name && choice.channel === channel)
        .map(({ enabled }) => ({ channel, isOn: enabled }))),
    }))
    .filter(({ choices }) => choices.length > 0)

  return {
    kinds,
    channels: CHANNELS.filter(channel => kinds.some(({ choices }) => choices.some(choice => choice.channel === channel))),
  }
}

export function useMessageKinds() {
  const kinds = useGetNotificationPreferenceIndex({ query: { select: kindsOf } })
  useReadOnOpen(kinds)

  return kinds
}

export function useChooseMessages(kind: MessageKindName, channel: MessageChannel) {
  const client = useQueryClient()
  const coordinator = useLiveCoordinator()
  const queryKey = getGetNotificationPreferenceIndexQueryKey()

  return useMutation({
    // One after the other: the server keeps the choice that comes last.
    scope: { id: `message-choice-${kind}-${channel}` },
    mutationFn: async (isOn: boolean) => {
      const release = coordinator?.beginMutation(['notifications'])
      try {
        await putNotificationPreferenceUpdate({ preferences: [{ category: kind, channel, enabled: isOn }] })
      } finally {
        release?.()
      }
    },
    onSuccess: (_, isOn) => {
      client.setQueryData<GetNotificationPreferenceIndex200>(queryKey, current => current && {
        ...current,
        data: current.data?.map(choice => (
          choice.category === kind && choice.channel === channel ? { ...choice, enabled: isOn } : choice
        )),
      })
      if (!coordinator) return client.invalidateQueries({ queryKey })
    },
  })
}
