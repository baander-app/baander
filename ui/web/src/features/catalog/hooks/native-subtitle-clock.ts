const standaloneTracks = new WeakSet<TextTrack>()

export function registerStandaloneSubtitleTrack(track: TextTrack) {
  standaloneTracks.add(track)
}

export function isStandaloneSubtitleTrack(track: TextTrack): boolean {
  return standaloneTracks.has(track)
}
