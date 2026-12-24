import { Volume2, VolumeX } from 'lucide-react'
import { usePlayerVolume } from '@/features/player/hooks/use-player-volume'
import { Button } from '@/shared/components/ui/button'

export function PlayerVolume() {
  const { silent, toggleMute } = usePlayerVolume()

  return (
    <Button variant="ghost" size="icon-xs" onClick={toggleMute} aria-label={silent ? 'Unmute' : 'Mute'}>
      {silent ? <VolumeX size={12} /> : <Volume2 size={12} />}
    </Button>
  )
}
