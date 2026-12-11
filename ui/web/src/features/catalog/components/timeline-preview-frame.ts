import type { VideoPlaybackInformation } from '../hooks/use-video-playback-information'

/** The geometry of a timeline preview sprite: equal cells, `interval` seconds apart, row by row. */
export type TimelinePreviewSprite = Pick<
  VideoPlaybackInformation['preview'],
  'interval' | 'width' | 'height' | 'columns' | 'count'
>

/** A loaded timeline preview: its geometry and the object URL of its image. */
export interface TimelinePreview {
  sprite: TimelinePreviewSprite
  url: string
}

export interface TimelinePreviewCell {
  column: number
  row: number
}

/** The cell that shows `time`. The sprite may end before the video; later times show its last cell. */
export function timelinePreviewCell(sprite: TimelinePreviewSprite, time: number): TimelinePreviewCell {
  const frame = Math.min(sprite.count - 1, Math.max(0, Math.floor(time / sprite.interval)))

  return {
    column: frame % sprite.columns,
    row: Math.floor(frame / sprite.columns)
  }
}
