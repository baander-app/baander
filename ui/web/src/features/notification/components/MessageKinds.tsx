import { useId, useState } from 'react'
import { notifyManager } from '@tanstack/react-query'
import styled from 'styled-components'
import { RetryNotice } from '@/shared/components/load-notices'
import { Card, CardContent } from '@/shared/components/ui/card'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { Switch } from '@/shared/components/ui/switch'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import {
  useChooseMessages,
  useMessageKinds,
  type ChannelChoice,
  type MessageChannel,
  type MessageKind,
  type MessageKindName,
} from '../hooks/use-message-kinds'

const Kinds = styled.ul`
  display: flex;
  flex-direction: column;
  gap: var(--space-lg);
  margin: 0;
  padding: 0;
  list-style: none;
`

const Kind = styled.li`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-sm) var(--space-lg);
`

const Words = styled.div`
  flex: 1 1 16rem;
  min-width: 0;
`

const Title = styled.p`
  ${textRole('body')}
  margin: 0;
  font-weight: 500;
`

const About = styled.p`
  ${textRole('caption')}
  margin: 0;
  color: var(--color-muted-foreground);
`

/**
 * One column for each channel, so that the switches of all kinds stand below each other. The last one is as narrow as
 * its switch, which then ends where the switches of the other settings end.
 */
const Choices = styled.div<{ $columns: number }>`
  display: grid;
  grid-template-columns: ${({ $columns }) => `${'minmax(0, 5rem) '.repeat($columns - 1)}minmax(2.25rem, max-content)`};
  gap: var(--space-xs);
`

const Choice = styled.label<{ $column: number }>`
  ${textRole('caption')}
  display: flex;
  grid-row: 1;
  grid-column: ${({ $column }) => $column};
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-xs);
  width: fit-content;
  cursor: pointer;
  user-select: none;
`

/** As wide as the columns without making them wider, which would move the switches. */
const Failure = styled.p`
  ${textRole('caption')}
  grid-column: 1 / -1;
  width: 0;
  min-width: 100%;
  margin: 0;
  color: var(--color-destructive);
`

const LoadingKind = styled(Skeleton)`
  height: 2.5rem;
  border-radius: var(--radius-md);
`

interface ChannelSwitchProps {
  kind: MessageKindName
  choice: ChannelChoice
  column: number
  titleId: string
}

function ChannelSwitch({ kind, choice: { channel, isOn }, column, titleId }: ChannelSwitchProps) {
  const { t } = useTranslation()
  const labelId = useId()
  const choose = useChooseMessages(kind, channel)
  // Rendered before the next press. The mutation reports its `variables` a task later, so a quick second press would
  // turn the old state once more.
  const [wanted, setWanted] = useState<boolean | null>(null)

  function change(next: boolean) {
    setWanted(next)
    // In the same queue as the new choice in the cache, which would otherwise show a moment too late.
    choose.mutate(next, { onSettled: () => notifyManager.schedule(() => setWanted(null)) })
  }

  return (
    <>
      <Choice $column={column}>
        <span id={labelId}>{t(`settings.notifications.channel.${channel}`)}</span>
        <Switch aria-labelledby={`${titleId} ${labelId}`} checked={wanted ?? isOn} onCheckedChange={change} />
      </Choice>
      {choose.isError && <Failure role="alert">{t('settings.notifications.changeFailed')}</Failure>}
    </>
  )
}

interface KindRowProps {
  kind: MessageKind
  channels: MessageChannel[]
}

function KindRow({ kind: { name, choices }, channels }: KindRowProps) {
  const { t } = useTranslation()
  const titleId = useId()
  const aboutId = useId()

  return (
    <Kind>
      <Words>
        <Title id={titleId}>{t(`settings.notifications.kind.${name}.title`)}</Title>
        <About id={aboutId}>{t(`settings.notifications.kind.${name}.about`)}</About>
      </Words>
      <Choices role="group" aria-labelledby={titleId} aria-describedby={aboutId} $columns={channels.length}>
        {choices.map(choice => (
          <ChannelSwitch
            key={choice.channel}
            kind={name}
            choice={choice}
            column={channels.indexOf(choice.channel) + 1}
            titleId={titleId}
          />
        ))}
      </Choices>
    </Kind>
  )
}

/** For each kind of message, where it comes. */
export function MessageKinds() {
  const { t } = useTranslation()
  const { data, isPending, isLoadingError, refetch } = useMessageKinds()

  return (
    <Card size="sm">
      <CardContent>
        {isPending && (
          <Kinds as="div" role="status" aria-label={t('settings.notifications.loading')}>
            {[0, 1, 2, 3].map(index => <LoadingKind key={index} />)}
          </Kinds>
        )}
        {isLoadingError && <RetryNotice message={t('settings.notifications.loadFailed')} retry={refetch} />}
        {data && (
          <Kinds>
            {data.kinds.map(kind => <KindRow key={kind.name} kind={kind} channels={data.channels} />)}
          </Kinds>
        )}
      </CardContent>
    </Card>
  )
}
