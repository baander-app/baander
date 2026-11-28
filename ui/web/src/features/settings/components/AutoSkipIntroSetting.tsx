import { AUTO_SKIP_INTRO_KEY } from '../auto-skip-intro'
import { VideoBooleanSetting } from './VideoBooleanSetting'

export function AutoSkipIntroSetting() {
  return (
    <VideoBooleanSetting
      settingKey={AUTO_SKIP_INTRO_KEY}
      label="Automatically skip intros"
      description="Skip verified episode intros during playback. Off by default."
      failureLabel="intro"
    />
  )
}
