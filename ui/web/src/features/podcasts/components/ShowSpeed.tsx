import { Gauge } from 'lucide-react'
import styled from 'styled-components'
import { SpeedControl } from '@/features/player/components/SpeedControl'
import { useSpokenStore } from '@/features/player/stores/spoken-store'
import { requestPlayback } from '@/features/session/services/playback-execution'
import { kindOf } from '@/features/session/services/spoken-item'
import { useUserSetting } from '@/features/settings/hooks/use-user-settings'
import { LISTENING_SPEED_KEY } from '@/features/settings/listening-speed'
import { Button } from '@/shared/components/ui/button'
import { Popover, PopoverContent, PopoverTrigger } from '@/shared/components/ui/popover'
import { useTranslation } from '@/shared/i18n'
import { createLogger } from '@/shared/lib/logger'
import { textRole } from '@/shared/theme'
import { readEpisode, useSetShowSpeed } from '../api/hooks'
import type { ShowDetail } from '../api/types'

const logger = createLogger('ShowSpeed')

const Title = styled.h2`
  ${textRole('body')}
  font-weight: 600;
  margin: 0 0 var(--space-sm);
`

const Reset = styled(Button)`
  margin-top: var(--space-sm);
`

/** An episode of the show that the player has open goes on at the new speed of its show. */
async function followInPlayer(showId: string, rate: number): Promise<void> {
  const { item } = useSpokenStore.getState()
  if (item === null || kindOf(item) !== 'episode') return
  const { data } = await readEpisode(item.publicId)
  if (data.show.publicId === showId) await requestPlayback({ action: 'rate', rate })
}

/** The speed that all episodes of a show play at, or the member's default one. */
export function ShowSpeed({ show: { publicId, choice } }: { show: ShowDetail }) {
  const { t } = useTranslation()
  const percent = useUserSetting(LISTENING_SPEED_KEY).data?.value
  const defaultSpeed = typeof percent === 'number' ? percent / 100 : 1
  const set = useSetShowSpeed(publicId)
  const chosen = set.isPending ? set.variables : choice.speed
  const speed = chosen ?? defaultSpeed

  function change(next: number | null) {
    set.mutate(next, {
      onSuccess: () => {
        followInPlayer(publicId, next ?? defaultSpeed).catch((error: unknown) => {
          logger.warn('The speed of the episode in the player could not be changed:', error)
        })
      },
    })
  }

  return (
    <Popover>
      <PopoverTrigger asChild>
        <Button variant="ghost" size="sm">
          <Gauge size={14} aria-hidden="true" />
          {t('player.spoken.speed.hint', { rate: speed })}
        </Button>
      </PopoverTrigger>
      <PopoverContent align="start" aria-label="Speed of this show">
        <Title>Speed of this show</Title>
        <SpeedControl aria-label={t('player.spoken.speed.title')} value={speed} onChange={change} />
        {chosen !== null && (
          <Reset variant="ghost" size="sm" onClick={() => change(null)}>
            Use the default speed, {t('player.spoken.speed.value', { rate: defaultSpeed })}
          </Reset>
        )}
      </PopoverContent>
    </Popover>
  )
}
