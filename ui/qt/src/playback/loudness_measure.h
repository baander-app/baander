#pragma once

#include <QJsonObject>
#include <QList>
#include <QMap>
#include <QMetaType>
#include <QString>

#include <cstdint>
#include <functional>
#include <memory>
#include <optional>

namespace baander::playback {

struct LoudnessMeasurement
{
    bool valid = false;
    double integratedLufs = 0;
    double samplePeakDbfs = 0;
    double truePeakDbtp = 0;
    int sampleRate = 0;
    int channels = 0;
    QString sampleFormat;

    QJsonObject toJson() const;
    static std::optional<LoudnessMeasurement> fromJson(const QJsonObject &json);
};

/** Measures BS.1770-4 integrated loudness, sample peak and true peak of interleaved float PCM. */
LoudnessMeasurement measureLoudnessPcm(const float *interleaved, qint64 frames, int sampleRate,
                                       int channels, const QString &sampleFormat = {});

/** Decodes one track's audio and feeds Bånder Audio Core's loudness meter. */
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

/** Persistent per-member box cache of measured track loudness. */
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
    int count() const { return entries_.size(); }

private:
    QString path_;
    QMap<QString, LoudnessMeasurement> entries_;
};

} // namespace baander::playback

Q_DECLARE_METATYPE(baander::playback::LoudnessMeasurement)
