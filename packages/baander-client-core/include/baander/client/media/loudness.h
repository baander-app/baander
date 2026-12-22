#pragma once

#include "baander/client/base/json.h"

#include <functional>
#include <map>
#include <optional>
#include <span>
#include <string>
#include <string_view>

namespace baander::client {

/** The loudness of one track. */
struct Loudness
{
    double integratedLufs = 0;
    double samplePeakDbfs = 0;
    double truePeakDbtp = 0;
    int sampleRate = 0;
    int channels = 0;
    /** The format of the source as its decoder names it; the app fills it in. */
    std::string sampleFormat;

    static std::optional<Loudness> fromJson(const Json &json);
    Json toJson() const;

    friend bool operator==(const Loudness &, const Loudness &) = default;
};

/** The meter takes this many channels at most; the app mixes wider audio down to stereo. */
inline constexpr int kMostLoudnessChannels = 6;

/** Takes whole frames of interleaved samples at full scale 1.0, channels in the order L, R, C, LFE, Ls, Rs. */
using SampleSink = std::function<void(std::span<const float> samples)>;
/** Hands a track's samples to the sink in parts of any length. False when it cannot be read to its end. */
using SampleSource = std::function<bool(const SampleSink &sink)>;

/**
 * Integrated loudness, sample peak and true peak per BS.1770-4. Nothing for a source that fails, that
 * is shorter than 400 ms, or that has a sample rate or channel count the meter does not take. It keeps
 * no state and may run on any thread; the source runs on the same one.
 */
std::optional<Loudness> measureLoudness(int sampleRate, int channels, const SampleSource &source);

/** Measured loudness by track, in the form it is kept on the device. */
class LoudnessCache
{
public:
    LoudnessCache() = default;
    /** Entries without a loudness are left out. */
    explicit LoudnessCache(const Json &stored);
    Json toJson() const;

    std::optional<Loudness> find(std::string_view trackId) const;
    void store(std::string trackId, Loudness loudness);
    /** False when the track has none. */
    bool remove(std::string_view trackId);
    std::size_t size() const { return tracks_.size(); }

private:
    std::map<std::string, Loudness, std::less<>> tracks_;
};

} // namespace baander::client
