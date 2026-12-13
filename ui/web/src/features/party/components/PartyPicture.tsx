import { useState } from 'react'
import styled from 'styled-components'
import { useNavigate } from 'react-router-dom'
import { useVideoPresentation } from '@/features/catalog/stores/video-presentation-store'
import { Button } from '@/shared/components/ui/button'
import { useTranslation } from '@/shared/i18n'
import { useParty } from '../hooks/use-party'
import { usePartyPlayback } from '../hooks/use-party-playback'
import { usePartyVideoClaim, usePartyVideoPresented } from '../hooks/use-party-video'
import { currentQueueItem } from '../party-state'
import { ItemName } from './party-styles'

const Frame = styled.section`
  display: flex;
  flex-direction: column;
  gap: var(--space-sm);
  min-width: 0;
`

const PictureBox = styled.div`
  position: relative;
  width: 100%;
  aspect-ratio: 16 / 9;
  overflow: hidden;
  border-radius: var(--radius-lg);
  background: black;

  > div {
    position: absolute;
    inset: 0;
  }

  video {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
  }
`

const Caption = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;
`

interface PictureFrameProps {
  partyId: string
  title: string
}

function PictureFrame({ partyId, title }: PictureFrameProps) {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const [container, setContainer] = useState<HTMLDivElement | null>(null)
  usePartyVideoClaim('picture', container)
  // Two pictures can be mounted at once, as when the sheet opens over an open panel; the newest shows the video.
  const elsewhere = useVideoPresentation(state => state.partyVideoIn !== null && state.partyVideoIn !== container)

  return (
    <Frame aria-label={t('party.stage.picture')} hidden={elsewhere}>
      <PictureBox ref={setContainer} />
      <Caption>
        <ItemName element="span" textRole="caption" text={title} title={title} />
        <Button size="sm" variant="ghost" onClick={() => navigate(`/party/${encodeURIComponent(partyId)}`)}>
          {t('party.stage.backToVideo')}
        </Button>
      </Caption>
    </Frame>
  )
}

/**
 * The watch party's video as a small picture at the top of the party panel while the member
 * browses away from the stage. It presents the player's one host, so the video keeps playing
 * without a reload, and the stage takes it back when it is on screen again.
 */
export function PartyPicture() {
  const { party } = useParty()
  const { mode } = usePartyPlayback()
  const presented = usePartyVideoPresented(party?.publicId ?? null)
  const stageShown = useVideoPresentation(state => state.stageShown)
  const plays = mode === 'following' || mode === 'stepped-out'

  if (party === null || party.kind !== 'watch_party' || !plays || !presented || stageShown) {
    return null
  }

  const title = currentQueueItem(party)?.title ?? ''
  return <PictureFrame partyId={party.publicId} title={title} />
}
