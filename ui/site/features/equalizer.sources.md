# Equalizer page claim sources

This ledger covers `equalizer.php`. The account profile and output instructions
refer to the current implementation. The [recorded hardware qualification](../../../docs-book/part-2-developer-guide/testing/equalizer-qualification.md)
verified physical USB/HDMI routing and reload restoration on Linux with full Chrome
for Testing. Acoustic output and physical cable reconnection remain separate checks.

| Page copy | Source and corroboration |
| --- | --- |
| Name, summary, description, headline and lead: shape the sound, save profiles for headphones and speakers, select on another signed-in device and restore an assigned output | [UserPreference: EQ profiles, output assignments and exchange](../../../docs-book/part-2-developer-guide/contexts/user-preference.md#eq-profiles-output-assignments-and-exchange); [profile selector](../../web/src/features/equalizer/components/ProfileSelector.tsx), [output selection](../../web/src/features/equalizer/services/output-selection.ts) |
| Opening observation that headphones and speakers sound different | Reader framing; no claim about application behavior |
| Bands, preset, A/B comparison and graphic or parametric control | [UserPreference](../../../docs-book/part-2-developer-guide/contexts/user-preference.md#eq-profiles-output-assignments-and-exchange); [equalizer panel](../../web/src/features/equalizer/components/EqualizerPanel.tsx), [parametric panel](../../web/src/features/equalizer/components/PEQPanel.tsx), [comparison](../../web/src/features/equalizer/components/ComparePanel.tsx) |
| Compressor, stereo width, crossfeed, loudness contour, master gain and normalization | [UserPreference](../../../docs-book/part-2-developer-guide/contexts/user-preference.md#eq-profiles-output-assignments-and-exchange); [processing store](../../web/src/features/equalizer/stores/eq-processing-store.ts) |
| Named profiles capture settings at creation; Save records later edits; account devices can select them | [UserPreference](../../../docs-book/part-2-developer-guide/contexts/user-preference.md#eq-profiles-output-assignments-and-exchange); [profile selector](../../web/src/features/equalizer/components/ProfileSelector.tsx) |
| Named outputs keep the default route; recognized output selection requires browser support and permission | [UserPreference](../../../docs-book/part-2-developer-guide/contexts/user-preference.md#eq-profiles-output-assignments-and-exchange); [output selection](../../web/src/features/equalizer/services/output-selection.ts) |
| Bånder export preserves the complete profile; correction text carries preamp and supported parametric filters and rejects unsupported commands before import | [UserPreference](../../../docs-book/part-2-developer-guide/contexts/user-preference.md#eq-profiles-output-assignments-and-exchange); [exchange parser](../../web/src/features/equalizer/profile-exchange.ts) |
| Sound processing runs in the browser or the desktop app that plays; saved edits reach sessions using the profile | [Web Audio Testing](../../../docs-book/part-2-developer-guide/testing/web-audio-testing.md#signed-in-profile-and-output-qualification); [Native Client](../../../docs-book/part-2-developer-guide/development/native-client.md#shared-engines); [profile reconciler](../../web/src/features/equalizer/components/EqProfileReconciler.tsx) |
| Input analyzer measures before processing, not the physical output | [Web Audio Testing](../../../docs-book/part-2-developer-guide/testing/web-audio-testing.md#spectrum-and-equalizer-calibration); [audio processor](../../web/src/features/player/services/audio-processor.ts) |
| Source installation, library requirement and guide steps | [Installation guide](../../../docs-book/part-1-operator-guide/getting-started/installation.md); [equalizer panel](../../web/src/features/equalizer/components/EqualizerPanel.tsx) |
| Screenshot descriptions and capture captions | [Capture records](captures.json); the image captions describe captured UI and are not current hardware qualification |

The page adds no computed performance or numerical comparison.
