#include "playback/audio_analysis.h"

#include <QDebug>
#include <QHostAddress>
#include <QNetworkDatagram>
#include <QStringList>

#include <algorithm>
#include <chrono>
#include <cmath>
#include <limits>
#include <utility>

namespace baander::playback {

namespace {

using namespace std::chrono_literals;

/** The band around 1 kHz; the lowest is 20 Hz and the highest 20 kHz. */
constexpr int kReferenceBand = 17;
/** 40 ms at the 48 kHz the branch is resampled to. */
constexpr int kFrameSamples = 1920;
/** The width of a third of an octave. */
constexpr double kThirdOctaveQ = 4.318473;
/** A frame further ahead than the audio buffer reaches belongs to a position the listener left. */
constexpr double kLongestLeadSeconds = 3.0;
/** One line of measurements is short; more without a line end is not ours. */
constexpr qsizetype kLongestLine = 4096;

double decibels(const QByteArray &value)
{
    bool ok = false;
    const double number = value.toDouble(&ok);
    return ok && !std::isnan(number) ? std::clamp(number, AudioAnalysis::kFloorDb, 24.0) : AudioAnalysis::kFloorDb;
}

double power(double db)
{
    return db <= AudioAnalysis::kFloorDb ? 0.0 : std::pow(10.0, db / 10.0);
}

} // namespace

AudioAnalysis::AudioAnalysis(QObject *parent)
    : QObject(parent)
    , playhead_([] { return std::numeric_limits<double>::infinity(); })
{
    timer_.setInterval(20ms);
    connect(&timer_, &QTimer::timeout, this, &AudioAnalysis::showDueFrames);
    connect(&socket_, &QUdpSocket::readyRead, this, &AudioAnalysis::receive);
}

QList<double> AudioAnalysis::frequencies()
{
    QList<double> centres;
    for (int band = 0; band < kBandCount; ++band) centres.append(1000.0 * std::exp2((band - kReferenceBand) / 3.0));
    return centres;
}

QString AudioAnalysis::mpvAudioFilter() const
{
    if (viewers_.isEmpty() || socket_.state() != QAbstractSocket::BoundState) return {};
    // Each band gets a channel of its own, because one `bandpass` filters only the channel `c` names.
    const QList<double> centres = frequencies();
    QStringList channels;
    QStringList copies;
    QStringList filters;
    for (qsizetype band = 0; band < centres.size(); ++band) {
        const QString channel = QStringLiteral("USR%1").arg(100 + band);
        channels.append(channel);
        copies.append(QStringLiteral("c%1=0.5*c0+0.5*c1").arg(band));
        filters.append(QStringLiteral("bandpass=f=%1:t=q:w=%2:c=%3").arg(centres.at(band), 0, 'f', 4).arg(kThirdOctaveQ).arg(channel));
    }
    const QStringList branch{
        QStringLiteral("aresample=48000"),
        QStringLiteral("aformat=channel_layouts=stereo"),
        QStringLiteral("ebur128=metadata=1"),
        QStringLiteral("asetnsamples=n=%1:p=0").arg(kFrameSamples),
        QStringLiteral("pan=quad|c0=c0|c1=c1|c2=0.5*c0+0.5*c1|c3=0.5*c0-0.5*c1"),
        QStringLiteral("astats=metadata=1:reset=1:measure_perchannel=RMS_level:measure_overall=none"),
        QStringLiteral("pan=%1|%2").arg(channels.join(QLatin1Char('+')), copies.join(QLatin1Char('|'))),
        filters.join(QLatin1Char(',')),
        filters.join(QLatin1Char(',')),
        QStringLiteral("astats=metadata=1:reset=1:measure_perchannel=Peak_level:measure_overall=none"),
        QStringLiteral("ametadata=mode=print:file=udp\\\\://127.0.0.1\\\\:%1").arg(socket_.localPort()),
        QStringLiteral("anullsink"),
    };
    return QStringLiteral("@analysis:lavfi=[asplit=2[a][m];[a]%1;[m]anull]").arg(branch.join(QLatin1Char(',')));
}

void AudioAnalysis::setAvailable(bool available)
{
    if (available_ == available) return;
    available_ = available;
    if (!available) reset();
    emit availableChanged();
}

void AudioAnalysis::reset()
{
    waiting_.clear();
    timer_.stop();
    current_ = {};
    emit updated();
}

void AudioAnalysis::watch(QObject *viewer)
{
    if (viewer == nullptr || viewers_.contains(viewer)) return;
    viewers_.insert(viewer);
    connect(viewer, &QObject::destroyed, this, &AudioAnalysis::unwatch);
    if (viewers_.size() > 1) return;
    unread_.clear();
    arriving_ = {};
    if (!socket_.bind(QHostAddress::LocalHost)) {
        qWarning().noquote() << "The audio analysis has no local port:" << socket_.errorString();
    }
    emit filterChanged();
}

void AudioAnalysis::unwatch(QObject *viewer)
{
    if (!viewers_.remove(viewer)) return;
    disconnect(viewer, &QObject::destroyed, this, &AudioAnalysis::unwatch);
    if (!viewers_.isEmpty()) return;
    socket_.close();
    emit filterChanged();
    reset();
}

double AudioAnalysis::correlation() const
{
    // With mid = (L+R)/2 and side = (L-R)/2, the mean of L*R is the mean of mid² - side².
    const double channels = std::sqrt(power(leftDb()) * power(rightDb()));
    return channels > 0 ? std::clamp((power(midDb()) - power(sideDb())) / channels, -1.0, 1.0) : 0.0;
}

void AudioAnalysis::receive()
{
    while (socket_.hasPendingDatagrams()) unread_.append(socket_.receiveDatagram().data());
    qsizetype start = 0;
    for (qsizetype end = unread_.indexOf('\n'); end >= 0; end = unread_.indexOf('\n', start)) {
        readLine(unread_.sliced(start, end - start));
        start = end + 1;
    }
    unread_.remove(0, start);
    if (unread_.size() > kLongestLine) unread_.clear();
}

void AudioAnalysis::readLine(const QByteArray &line)
{
    if (line.startsWith("frame:")) {
        // The previous frame is complete once the next one begins.
        if (arriving_.seconds >= 0) waiting_.enqueue(std::exchange(arriving_, {}));
        const qsizetype time = line.indexOf("pts_time:");
        arriving_.seconds = time < 0 ? 0 : std::max(0.0, line.sliced(time + 9).trimmed().toDouble());
        if (!timer_.isActive()) timer_.start();
        return;
    }
    const qsizetype equals = line.indexOf('=');
    if (equals < 0) return;
    const QByteArray value = line.sliced(equals + 1).trimmed();
    if (line.startsWith("lavfi.r128.M=")) {
        arriving_.momentaryLufs = decibels(value);
        return;
    }
    const QList<QByteArray> key = line.first(equals).split('.');
    if (key.size() != 4 || key.at(1) != "astats") return;
    QList<double> &target = key.at(3) == "RMS_level" ? arriving_.levels : arriving_.bands;
    const int channel = key.at(2).toInt() - 1;
    if (channel >= 0 && channel < target.size()) target[channel] = decibels(value);
}

void AudioAnalysis::showDueFrames()
{
    const double now = playhead_();
    bool shown = false;
    while (!waiting_.isEmpty() && (waiting_.head().seconds <= now || waiting_.head().seconds > now + kLongestLeadSeconds)) {
        const Frame frame = waiting_.dequeue();
        if (frame.seconds > now) continue;
        current_ = frame;
        shown = true;
    }
    if (waiting_.isEmpty()) timer_.stop();
    if (shown) emit updated();
}

} // namespace baander::playback
