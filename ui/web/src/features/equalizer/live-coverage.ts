import type { LiveCoverageDescriptor } from '@/shared/live/coverage-types'

export const equalizerLiveCoverage = [
  {
    id: "equalizer.preferences",
    family: "preferences",
    policy: {
      kind: "stored",
      reason: "Authenticated playback refreshes saved profiles and preserves local drafts when a newer revision reaches the graph.",
    },
    audiences: ["user"],
    sourceTables: [
      "audio_preferences",
      "player_preferences",
      "layout_preferences",
      "preference_history",
      "user_theme_moods",
      "user_accent_colors",
      "user_settings",
      "user_sidebar_configs",
      "eq_device_profiles",
      "notification_preferences",
    ],
    deploymentTables: [],
    sources: ["'/api/user/eq-profiles/'"],
    keyVariants: [],
    dependentFamilies: [],
    mirrors: ["src/features/equalizer/stores/eq-profiles-store.ts"],
    responseCaches: ["authoritative-read"],
    consumers: ["src/features/equalizer/components/EqProfileReconciler.tsx#AXIOS_INSTANCE.get:'/api/user/eq-profiles/'"],
    coverageVerification: ["tests/live-updates/coverage.test.ts"],
    behaviorVerification: {
      unitProofs: ["tests/live-updates/preferences-consumers.test.tsx"],
    },
  },
] as const satisfies readonly LiveCoverageDescriptor[]
