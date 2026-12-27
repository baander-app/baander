/** How long a job ran or waited, from the seconds that the server gives: `850ms`, `1.4s`, `2m 5s`. */
export function jobTimeText(seconds: number): string {
  if (seconds > 0 && seconds < 0.001) return '<1ms'
  if (seconds < 1) return `${(seconds * 1000).toFixed(0)}ms`
  if (seconds < 60) return `${seconds.toFixed(1)}s`

  const whole = Math.round(seconds)
  return `${Math.floor(whole / 60)}m ${whole % 60}s`
}
