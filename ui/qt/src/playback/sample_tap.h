#pragma once

#include <functional>
#include <span>

struct AVChannelLayout;

namespace baander::playback {

/** Gets the decoded samples of a song, interleaved, and the position of the first one in seconds. */
using SampleListener = std::function<void(std::span<const float> samples, double seconds)>;

/** Makes a listener for a song of this format, or none. This and the listener run on the thread where mpv filters. */
using SampleTap = std::function<SampleListener(int sampleRate, const AVChannelLayout &layout)>;

} // namespace baander::playback
