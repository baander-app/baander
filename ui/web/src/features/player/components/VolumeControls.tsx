import type { ReactNode } from 'react'
import { SlidersHorizontal, Volume2, VolumeX } from 'lucide-react'
import { useNavigate } from 'react-router-dom'
import styled from 'styled-components'
import { PlaybackDestinationSelector } from '@/features/session/components/PlaybackDestinationSelector'
import { Button } from '@/shared/components/ui/button'
import { DropdownMenuItem } from '@/shared/components/ui/dropdown-menu'
import { Slider } from '@/shared/components/ui/slider'
import { usePlayerVolume } from '../hooks/use-player-volume'
import { VolumeGroup, VolumeSliderWrap } from './player-bar-styles'

/** A button the bar has room for only in a wide window. */
const WideBarButton = styled(Button)`
  @media (max-width: 1199px) {
    display: none;
  }
`

function EqualizerButton() {
  const navigate = useNavigate()

  return (
    <WideBarButton variant="ghost" size="icon" onClick={() => { navigate('/equalizer') }} aria-label="Equalizer">
      <SlidersHorizontal size={16} />
    </WideBarButton>
  )
}

/** Leads to the equalizer from a menu, where the bar has no room for the button. */
export function EqualizerEntry() {
  const navigate = useNavigate()

  return (
    <DropdownMenuItem onSelect={() => { navigate('/equalizer') }}>
      Equalizer
    </DropdownMenuItem>
  )
}

interface VolumeControlsProps {
  /** What stands between the volume and the devices. */
  before?: ReactNode
  /** What stands after the devices. */
  children?: ReactNode
}

/** The right end of the player bar: the volume, the equalizer and the devices. */
export function VolumeControls({ before, children }: VolumeControlsProps) {
  const { silent, toggleMute, slider } = usePlayerVolume()

  return (
    <VolumeGroup>
      <Button
        variant="ghost"
        size="icon"
        onClick={toggleMute}
        aria-label={silent ? 'Unmute' : 'Mute'}
      >
        {silent ? <VolumeX size={16} /> : <Volume2 size={16} />}
      </Button>
      <VolumeSliderWrap>
        <Slider {...slider} aria-label="Volume" />
      </VolumeSliderWrap>
      {before}
      <EqualizerButton />
      <PlaybackDestinationSelector compact>
        <EqualizerEntry />
      </PlaybackDestinationSelector>
      {children}
    </VolumeGroup>
  )
}
