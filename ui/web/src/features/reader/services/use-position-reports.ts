import { useEffect, useEffectEvent, useRef, useState } from 'react'
import { PositionReporter } from './position-reporter'

/**
 * Reports where the member stands.
 *
 * @param path where the server takes the reports
 * @param place null until there is something to report, and the same object as long as it is the same place
 * @param onRefused gets the reason of a report that the server will never take
 * @returns whether the last reports have failed, so that the place is known here alone
 */
export function usePositionReports<Place extends object, Reading>(
  path: string,
  place: Place | null,
  onReported: (reading: Reading) => void,
  onRefused: (error: unknown) => void = () => undefined,
): boolean {
  const [isLost, setIsLost] = useState(false)
  const reporter = useRef<PositionReporter<Place, Reading> | null>(null)
  const report = useEffectEvent(onReported)
  const refuse = useEffectEvent(onRefused)

  useEffect(() => {
    const reports = new PositionReporter<Place, Reading>(path, reading => report(reading), error => refuse(error), setIsLost)
    reporter.current = reports

    return () => {
      reports.close()
      reporter.current = null
      setIsLost(false)
    }
  }, [path])

  useEffect(() => {
    if (place !== null) reporter.current?.stand(place)
  }, [path, place])

  return isLost
}
