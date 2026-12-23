#pragma once

#include "baander/client/media/loudness.h"

#include <QString>

#include <optional>

namespace baander::playback {

/** The client core's Loudness in Qt's types; not valid when nothing could be measured. */
struct LoudnessMeasurement
{
    bool valid = false;
    double integratedLufs = 0;
    double samplePeakDbfs = 0;
    double truePeakDbtp = 0;
    int sampleRate = 0;
    int channels = 0;
    QString sampleFormat;

    static LoudnessMeasurement fromCore(const std::optional<client::Loudness> &loudness);
    std::optional<client::Loudness> toCore() const;
};

/** Decodes one track's audio and measures it. */
class LoudnessMeasurer
{
public:
    virtual ~LoudnessMeasurer() = default;
    virtual LoudnessMeasurement measure(const QString &url) = 0;
};

/**
 * Decodes through the exported FFmpeg libraries built from docker/ffmpeg and measures each track in
 * the caller's worker thread. Without FFmpeg it returns an invalid measurement, so playback falls
 * back to 0 dB gain until a measurement exists.
 */
class FfmpegLoudnessMeasurer : public LoudnessMeasurer
{
public:
    static bool available();
    LoudnessMeasurement measure(const QString &url) override;
};

} // namespace baander::playback
