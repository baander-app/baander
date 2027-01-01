import { useId } from 'react'
import styled from 'styled-components'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { Button } from '@/shared/components/ui/button'
import { formatDuration } from '@/shared/utils/format-duration'
import type {
  PartyOverviewResource,
  PartyOverviewResourceMembersItem,
} from '@/shared/api-client/gen/endpoints'

const Card = styled.section`
  display: flex;
  flex-direction: column;
  gap: 1rem;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  padding: 1rem;
`

const CardHeader = styled.div`
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 1rem;
`

const HeaderText = styled.div`
  display: flex;
  min-width: 0;
  flex-direction: column;
  gap: 0.25rem;
`

const Kind = styled.h2`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const ItemTitle = styled(ContentText)`
  overflow-wrap: anywhere;
`

const ItemSubtitle = styled(ContentText)`
  color: var(--color-muted-foreground);
  overflow-wrap: anywhere;
`

const NothingPlaying = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const Facts = styled.dl`
  display: flex;
  flex-wrap: wrap;
  gap: 1rem 1.5rem;
`

const Fact = styled.div`
  display: flex;
  flex-direction: column;
`

const FactLabel = styled.dt`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const FactValue = styled.dd`
  ${textRole('body-sm')}
`

const FactNumber = styled.dd`
  ${textRole('mono-sm')}
`

const MutedValue = styled.dd`
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

const MembersHeading = styled.h3`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const MemberList = styled.ul`
  display: flex;
  flex-direction: column;
  gap: 2px;
  margin-top: 0.5rem;
  padding: 0;
  list-style: none;
`

const MemberRow = styled.li`
  display: flex;
  min-height: 2rem;
  align-items: center;
  gap: 1rem;
`

const MemberName = styled(ContentText)`
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const MemberStatus = styled.span`
  flex: 1;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

interface PartyOverviewCardProps {
  party: PartyOverviewResource
  onEnd: () => void
  onRemove: (member: PartyOverviewResourceMembersItem) => void
}

/** One running party as a super admin oversees it, with the actions that end it or remove a member. */
export function PartyOverviewCard({ party, onEnd, onRemove }: PartyOverviewCardProps) {
  const { t } = useTranslation()
  const membersHeadingId = useId()

  return (
    <Card>
      <CardHeader>
        <HeaderText>
          <Kind>{t(`admin.parties.kind.${party.kind}`)}</Kind>
          {party.currentItem ? (
            <>
              <ItemTitle textRole="subtitle" element="p" text={party.currentItem.title} />
              {party.currentItem.subtitle && (
                <ItemSubtitle textRole="body-sm" element="p" text={party.currentItem.subtitle} />
              )}
            </>
          ) : (
            <NothingPlaying>{t('admin.parties.nothingPlaying')}</NothingPlaying>
          )}
        </HeaderText>
        <Button variant="outline" size="sm" onClick={onEnd}>
          {t('admin.parties.end.action')}
        </Button>
      </CardHeader>

      <Facts>
        <Fact>
          <FactLabel>{t('admin.parties.facts.host')}</FactLabel>
          {party.hostName === null ? (
            <MutedValue>{t('admin.parties.facts.noHost')}</MutedValue>
          ) : (
            <FactValue>
              <ContentText textRole="body-sm" text={party.hostName} />
            </FactValue>
          )}
        </Fact>
        <Fact>
          <FactLabel>{t('admin.parties.facts.room')}</FactLabel>
          {party.roomName === null ? (
            <MutedValue>{t('admin.parties.facts.noRoom')}</MutedValue>
          ) : (
            <FactValue>
              <ContentText textRole="body-sm" text={party.roomName} />
            </FactValue>
          )}
        </Fact>
        <Fact>
          <FactLabel>{t('admin.parties.facts.playback')}</FactLabel>
          <FactValue>{t(`admin.parties.playback.${party.playbackState}`)}</FactValue>
        </Fact>
        <Fact>
          <FactLabel>{t('admin.parties.facts.runningTime')}</FactLabel>
          <FactNumber>{formatDuration(party.runningSeconds)}</FactNumber>
        </Fact>
        <Fact>
          <FactLabel>{t('admin.parties.facts.members')}</FactLabel>
          <FactValue>
            {t('admin.parties.facts.memberCount', { members: party.members.length, max: party.maxMembers })}
          </FactValue>
        </Fact>
        <Fact>
          <FactLabel>{t('admin.parties.facts.transcodeSlots')}</FactLabel>
          <FactNumber>{party.transcodeSlotsInUse}</FactNumber>
        </Fact>
      </Facts>

      <div>
        <MembersHeading id={membersHeadingId}>{t('admin.parties.membersHeading')}</MembersHeading>
        <MemberList aria-labelledby={membersHeadingId}>
          {party.members.map((member) => (
            <MemberRow key={member.userId}>
              <MemberName textRole="body-sm" text={member.name} />
              <MemberStatus>
                {`${t(`admin.parties.role.${member.role}`)} · ${t(`admin.parties.state.${member.state}`)}`}
              </MemberStatus>
              <Button
                variant="ghost"
                size="xs"
                aria-label={t('admin.parties.remove.actionLabel', { name: member.name })}
                onClick={() => onRemove(member)}
              >
                {t('admin.parties.remove.action')}
              </Button>
            </MemberRow>
          ))}
        </MemberList>
      </div>
    </Card>
  )
}
