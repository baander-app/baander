#pragma once

#include "playback/equalizer_chain.h"
#include "playback/loudness_measure.h"
#include "playback/music_preferences.h"

#include "baander/client/media/equalizer_chain.h"

#include <optional>

/** The filters that mpv gets for a listener's preferences, as when music plays. */
inline baander::playback::FilterGraph soundGraph(const baander::playback::MusicAudioPreferences &preferences,
                                                 const std::optional<baander::playback::LoudnessMeasurement> &measurement,
                                                 double sampleRate, double volumePercent = 100)
{
    return baander::playback::EqualizerChain::build(baander::client::soundStages(
        preferences.toCore(), measurement ? measurement->toCore() : std::nullopt, sampleRate, volumePercent));
}
