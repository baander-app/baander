import { EPISODE_AUTOPLAY_KEY } from '../episode-autoplay'
import { VideoBooleanSetting } from './VideoBooleanSetting'

export function EpisodeAutoplaySetting() {
  return (
    <VideoBooleanSetting
      settingKey={EPISODE_AUTOPLAY_KEY}
      label="Autoplay next episode"
      description="Offer the next episode with a 10-second countdown. On by default."
      failureLabel="autoplay"
    />
  )
}
