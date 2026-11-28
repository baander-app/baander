import type { IntroPlacement } from '../../api/intro-admin-api'

export function introStatus(placement: IntroPlacement) {
  if (placement.noIntro) {
    return 'No intro — manual decision'
  }
  if (placement.startSeconds === null || placement.endSeconds === null) {
    return 'No verified intro yet'
  }
  const source = placement.source === 'manual' ? 'Manual correction'
    : placement.source === 'chapter' ? 'Chapter' : 'Audio match'
  return `${placement.startSeconds}–${placement.endSeconds} seconds · ${source}`
}
