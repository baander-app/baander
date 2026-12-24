/** The name of a frame's quality: the lines of its short side, so an upright 1080x1920 reads 1080p as its tier does. */
export function frameLabel({ width, height }: { width?: number; height?: number }): string | null {
  if (!height) return null
  return `${width ? Math.min(width, height) : height}p`
}
