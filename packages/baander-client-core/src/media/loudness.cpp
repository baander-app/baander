#include "baander/client/media/loudness.h"

#include <aac.h>

#include <memory>
#include <utility>

namespace baander::client {

std::optional<Loudness> Loudness::fromJson(const Json &json)
{
    const std::optional<double> integrated = json["integratedLufs"].maybeNumber();
    if (!integrated) return std::nullopt;
    return Loudness{
        .integratedLufs = *integrated,
        .samplePeakDbfs = json["samplePeakDbfs"].number(),
        .truePeakDbtp = json["truePeakDbtp"].number(),
        .sampleRate = static_cast<int>(json["sampleRate"].integer()),
        .channels = static_cast<int>(json["channels"].integer()),
        .sampleFormat = json["sampleFormat"].string(),
    };
}

Json Loudness::toJson() const
{
    return Json::object({
        {"integratedLufs", integratedLufs},
        {"samplePeakDbfs", samplePeakDbfs},
        {"truePeakDbtp", truePeakDbtp},
        {"sampleRate", sampleRate},
        {"channels", channels},
        {"sampleFormat", sampleFormat},
    });
}

std::optional<Loudness> measureLoudness(int sampleRate, int channels, const SampleSource &source)
{
    const std::unique_ptr<AacLoudnessMeter, decltype(&aac_loudness_destroy)> meter(aac_loudness_create(sampleRate, channels),
                                                                                  &aac_loudness_destroy);
    if (!meter) return std::nullopt;
    const bool complete = source([&meter, channels](std::span<const float> samples) {
        aac_loudness_feed(meter.get(), samples.data(), static_cast<int>(samples.size() / static_cast<std::size_t>(channels)));
    });
    AacLoudnessInfo info{};
    if (!complete || aac_loudness_result(meter.get(), &info) != AAC_OK) return std::nullopt;
    return Loudness{
        .integratedLufs = info.integrated_lkfs,
        .samplePeakDbfs = info.sample_peak_dbfs,
        .truePeakDbtp = info.true_peak_dbtp,
        .sampleRate = sampleRate,
        .channels = channels,
        .sampleFormat = {},
    };
}

LoudnessCache::LoudnessCache(const Json &stored)
{
    for (const auto &[trackId, entry] : stored["tracks"].members()) {
        if (auto loudness = Loudness::fromJson(entry)) store(trackId, *std::move(loudness));
    }
}

Json LoudnessCache::toJson() const
{
    Json tracks = Json::object();
    for (const auto &[trackId, loudness] : tracks_) tracks.set(trackId, loudness.toJson());
    return Json::object({{"version", 1}, {"tracks", tracks}});
}

std::optional<Loudness> LoudnessCache::find(std::string_view trackId) const
{
    const auto found = tracks_.find(trackId);
    return found == tracks_.end() ? std::nullopt : std::optional(found->second);
}

void LoudnessCache::store(std::string trackId, Loudness loudness)
{
    tracks_.insert_or_assign(std::move(trackId), std::move(loudness));
}

bool LoudnessCache::remove(std::string_view trackId)
{
    const auto found = tracks_.find(trackId);
    if (found == tracks_.end()) return false;
    tracks_.erase(found);
    return true;
}

} // namespace baander::client
