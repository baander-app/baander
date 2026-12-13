/**
 * Starting values for following a party's timeline. They are calibrated from measurement in
 * browsers on the server's network and on a remote connection, so every value lives here.
 *
 * The seek boundaries follow from the sync bound: a member stays within 0.5 s of the party's
 * position and returns within it no later than 5 s after a disturbance. A boundary is the
 * largest drift that the rate nudge at its cap closes to 0.5 s in 5 s, so it is
 * 0.5 + 5 × the cap. Change a cap and its boundary together.
 */
export const PARTY_SYNC = {
  clock: {
    /** Samples kept; the estimate uses the one with the lowest round trip among them. */
    sampleWindow: 8,
    /** Samples after which the estimate counts as settled and sampling slows down. */
    warmUpSamples: 3,
    warmUpIntervalMs: 1_000,
    steadyIntervalMs: 30_000,
  },
  /** How often the following device reports its position, drift and health to the server. */
  reportIntervalMs: 2_000,
  /** Drift at or below this, in seconds, gets no correction. */
  toleranceSeconds: 0.1,
  video: {
    /** The largest change of `playbackRate` away from 1. */
    maxRateNudge: 0.05,
    /** Drift beyond this, in seconds, is closed with a seek instead of a nudge. */
    seekBoundarySeconds: 0.75,
  },
  music: {
    /** The largest change of `playbackRate` away from 1. */
    maxRateNudge: 0.03,
    /** Drift beyond this, in seconds, is closed with a seek instead of a nudge. */
    seekBoundarySeconds: 0.65,
  },
} as const
