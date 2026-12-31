import { useEffect, useEffectEvent, useRef } from 'react'
import { PositionReporter } from './position-reporter'

/**
 * Reports where the member stands.
 *
 * @param path where the server takes the reports
 * @param place null until there is something to report, and the same object as long as it is the same place
 * @param onRefused gets the reason of a report that the server will never take
 */
export function usePositionReports<Place extends object, Reading>(
  path: string,
  place: Place | null,
  onReported: (reading: Reading) => void,
  onRefused: (error: unknown) => void = () => undefined,
): void {
  const reporter = useRef<PositionReporter<Place, Reading> | null>(null)
  const report = useEffectEvent(onReported)
  const refuse = useEffectEvent(onRefused)

  useEffect(() => {
    const reports = new PositionReporter<Place, Reading>(path, reading => report(reading), error => refuse(error))
    reporter.current = reports

    return () => {
      reports.close()
      reporter.current = null
    }
  }, [path])

  useEffect(() => {
    if (place !== null) reporter.current?.stand(place)
  }, [path, place])
}
