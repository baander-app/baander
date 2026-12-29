#pragma once

#include "playback/sample_tap.h"

#include <QList>
#include <QObject>
#include <QQueue>
#include <QSet>
#include <QTimer>

#include <functional>
#include <memory>

namespace baander::playback {

/**
 * Levels of the music as decoded, before the equalizer and every gain. The filter that runs the sound chain hands the
 * samples to tap(), which measures them with filters of FFmpeg, on mpv's thread. mpv has no part in it: a change of its
 * own filters while music plays can cost it a block of the samples.
 *
 * It measures only while a viewer watches, and never on the bit-perfect path, where mpv runs no filter at all. mpv works
 * ahead of the output by the audio buffer, so a frame is held until the playhead reaches it.
 */
class AudioAnalysis : public QObject
{
    Q_OBJECT
    /** False on the bit-perfect path. */
    Q_PROPERTY(bool available READ isAvailable NOTIFY availableChanged)
    /** The centre frequencies of `bands` in Hz: thirds of an octave around 1 kHz. */
    Q_PROPERTY(QList<double> frequencies READ frequencies CONSTANT)
    /** The peak of each band in dBFS over the frame. */
    Q_PROPERTY(QList<double> bands READ bands NOTIFY updated)
    /** RMS levels in dBFS of left, right, their mean (mid) and half their difference (side). */
    Q_PROPERTY(double leftDb READ leftDb NOTIFY updated)
    Q_PROPERTY(double rightDb READ rightDb NOTIFY updated)
    Q_PROPERTY(double midDb READ midDb NOTIFY updated)
    Q_PROPERTY(double sideDb READ sideDb NOTIFY updated)
    /** -1 (opposite) to 1 (identical channels); 0 for silence. */
    Q_PROPERTY(double correlation READ correlation NOTIFY updated)
    /** EBU R128 loudness of the last 400 ms. */
    Q_PROPERTY(double momentaryLufs READ momentaryLufs NOTIFY updated)

public:
    /** Reported for silence and while nothing plays. */
    static constexpr double kFloorDb = -120.0;
    static constexpr qsizetype kBandCount = 31;

    explicit AudioAnalysis(QObject *parent = nullptr);
    ~AudioAnalysis() override;

    /** Measures the song that it is given to. */
    SampleTap tap() const;
    void setAvailable(bool available);
    /** Where the listener is in the track; frames ahead of it wait. */
    void setPlayhead(std::function<double()> playhead) { playhead_ = std::move(playhead); }
    /** Drops the waiting frames and reports silence. */
    void reset();

    /** Measures while `viewer` exists and has not been removed with unwatch(). */
    Q_INVOKABLE void watch(QObject *viewer);
    Q_INVOKABLE void unwatch(QObject *viewer);
    bool isWatched() const { return !viewers_.isEmpty(); }

    bool isAvailable() const { return available_; }
    static QList<double> frequencies();
    QList<double> bands() const { return current_.bands; }
    double leftDb() const { return current_.levels.at(0); }
    double rightDb() const { return current_.levels.at(1); }
    double midDb() const { return current_.levels.at(2); }
    double sideDb() const { return current_.levels.at(3); }
    double correlation() const;
    double momentaryLufs() const { return current_.momentaryLufs; }

signals:
    void availableChanged();
    void watchedChanged();
    void updated();

private:
    struct Frame
    {
        /** Its position in the track. */
        double seconds = 0;
        QList<double> bands = QList<double>(kBandCount, kFloorDb);
        QList<double> levels = QList<double>(4, kFloorDb);
        double momentaryLufs = kFloorDb;
    };

    /** Takes the frames over from the threads that measure. */
    struct Arrivals;
    class Measurement;

    void receive();
    void showDueFrames();

    const std::shared_ptr<Arrivals> arrivals_;
    QQueue<Frame> waiting_;
    Frame current_;
    QTimer timer_;
    std::function<double()> playhead_;
    QSet<QObject *> viewers_;
    bool available_ = true;
};

} // namespace baander::playback
