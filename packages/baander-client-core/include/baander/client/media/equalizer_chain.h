#pragma once

#include "baander/client/media/loudness.h"
#include "baander/client/media/music_preferences.h"
#include "baander/client/media/sound_stage.h"

#include <optional>
#include <vector>

namespace baander::client {

/** The coefficients at a sample rate; 48 kHz for a rate that is no positive number. */
Biquad biquad(const EqualizerFilter &filter, double sampleRate);

/** What the preamp and the equalizer do to a frequency, in decibels; 0 while the equalizer is off. */
double equalizerResponseDb(const AudioPreferences &preferences, double frequency, double sampleRate);

/** The gain that brings a track to the target loudness, from -20 to +6.02 dB; 0 for a track without a loudness and for silence. */
double normalizationGainDb(const AudioPreferences &preferences, const std::optional<Loudness> &loudness);

/**
 * The processing of a track in the member's order: preamp, the reorderable steps, and the loudness
 * normalisation with its limiter. A step that is off has no stage, and the compressor is followed by the gain that
 * makes up for a part of what it takes. The volume in percent decides the
 * boost of the loudness contour. With every step off one neutral gain is left.
 */
std::vector<SoundStage> soundStages(const AudioPreferences &preferences, const std::optional<Loudness> &loudness,
                                    double sampleRate, double volumePercent);

} // namespace baander::client
