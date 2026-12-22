#pragma once

#include "baander/client/media/loudness.h"

#include <QMetaType>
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

/** The client core's LoudnessCache in a file of this device. */
class LoudnessCache
{
public:
    explicit LoudnessCache(QString path = {});

    static QString defaultPath();

    QString path() const { return path_; }
    bool load(QString *error = nullptr);
    bool save(QString *error = nullptr) const;
    std::optional<LoudnessMeasurement> measurement(const QString &trackId) const;
    void store(const QString &trackId, const LoudnessMeasurement &measurement);
    void remove(const QString &trackId);
    void clear();
    int count() const { return static_cast<int>(entries_.size()); }

private:
    QString path_;
    client::LoudnessCache entries_;
};

} // namespace baander::playback

Q_DECLARE_METATYPE(baander::playback::LoudnessMeasurement)
