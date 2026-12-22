#include "playback/audio_analysis.h"
#include "playback/mpv_player.h"

#include <QFile>
#include <QRegularExpression>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QUdpSocket>

#include <algorithm>
#include <cmath>
#include <limits>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

/** A tone at -18.06 dBFS peak in both channels, changed by `volume`. */
QString tone(int frequency, double seconds, const QString &volume = u"0dB"_s)
{
    return u"av://lavfi:sine=frequency=%1:sample_rate=48000:duration=%2,volume=%3,pan=stereo|c0=c0|c1=c0,aformat=sample_fmts=s16"_s
        .arg(frequency).arg(seconds).arg(volume);
}

QMap<QString, QString> options(const QString &filter)
{
    return {{u"config"_s, u"no"_s}, {u"vo"_s, u"null"_s}, {u"vid"_s, u"no"_s}, {u"idle"_s, u"yes"_s},
            {u"ao"_s, u"null"_s}, {u"af"_s, filter}};
}

void send(quint16 port, const QByteArray &text)
{
    QUdpSocket socket;
    socket.writeDatagram(text, QHostAddress::LocalHost, port);
    socket.waitForBytesWritten();
}

quint16 portOf(const AudioAnalysis &analysis)
{
    static const QRegularExpression expression(u"127\\.0\\.0\\.1\\\\\\\\:(\\d+)"_s);
    return expression.match(analysis.mpvAudioFilter()).captured(1).toUShort();
}

QByteArray frame(double seconds, double level)
{
    QByteArray text = "frame:1    pts:48000   pts_time:" + QByteArray::number(seconds) + "\nlavfi.r128.M="
        + QByteArray::number(level) + '\n';
    for (int channel = 1; channel <= 4; ++channel) {
        text += "lavfi.astats." + QByteArray::number(channel) + ".RMS_level=" + QByteArray::number(level) + '\n';
    }
    for (int band = 1; band <= AudioAnalysis::kBandCount; ++band) {
        text += "lavfi.astats." + QByteArray::number(band) + ".Peak_level=" + QByteArray::number(level) + '\n';
    }
    return text;
}

} // namespace

class AudioAnalysisTest : public QObject
{
    Q_OBJECT

private slots:
    void aToneOf1KhzPeaksInThe1KhzBand()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        AudioAnalysis analysis;
        QObject viewer;
        analysis.watch(&viewer);
        MpvPlayer player;
        analysis.setPlayhead([&player] { return player.position(); });
        QString error;
        QVERIFY2(player.initialize(options(analysis.mpvAudioFilter()), &error), qPrintable(error));
        QVERIFY(player.load(tone(1000, 4), 0, false));
        const qsizetype reference = AudioAnalysis::frequencies().indexOf(1000.0);
        const auto band = [&analysis, reference](int distance) { return analysis.bands().at(reference + distance); };
        // The start of the tone reaches all bands for a moment.
        QTRY_VERIFY(std::abs(band(0) + 18.06) < 0.2 && band(-1) < band(0) - 10 && band(1) < band(0) - 10);
        const QList<double> bands = analysis.bands();
        QCOMPARE(std::ranges::max_element(bands) - bands.begin(), reference);
        // A sine's RMS is 3 dB below its peak, and equal channels have no side.
        QVERIFY(std::abs(analysis.leftDb() + 21.07) < 0.2);
        QVERIFY(std::abs(analysis.rightDb() + 21.07) < 0.2);
        QVERIFY(std::abs(analysis.midDb() + 21.07) < 0.2);
        QCOMPARE(analysis.sideDb(), AudioAnalysis::kFloorDb);
        QVERIFY(std::abs(analysis.correlation() - 1.0) < 0.01);
        // BS.1770 counts both channels, so a stereo sine reads 3 dB above its RMS; K-weighting is flat at 1 kHz.
        QTRY_VERIFY(std::abs(analysis.momentaryLufs() + 18.06) < 0.5);
        player.stop();
    }

    void theSamplesThatPlayAreTheOnesThatWereDecoded()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        const auto render = [this, &directory](const QString &name, const QString &filter) {
            const QString path = directory.filePath(name);
            QMap<QString, QString> rendering = options(filter);
            rendering.insert(u"ao"_s, u"pcm"_s);
            rendering.insert(u"ao-pcm-file"_s, path);
            rendering.insert(u"ao-pcm-waveheader"_s, u"no"_s);
            {
                MpvPlayer player;
                bool ended = false;
                connect(&player, &MediaBackend::endFile, this, [&ended] { ended = true; });
                if (!player.initialize(rendering) || !player.load(tone(997, 2, u"15dB"_s), 0, false)
                    || !QTest::qWaitFor([&ended] { return ended; }, 10000)) {
                    return QByteArray();
                }
            }
            QFile file(path);
            return file.open(QIODevice::ReadOnly) ? file.readAll() : QByteArray();
        };
        AudioAnalysis analysis;
        QObject viewer;
        analysis.watch(&viewer);
        const QByteArray plain = render(u"plain.pcm"_s, {});
        QVERIFY(plain.size() > 1.9 * 48000 * 4);
        QVERIFY(render(u"analysed.pcm"_s, analysis.mpvAudioFilter()) == plain);
    }

    void framesWaitForThePlayhead()
    {
        AudioAnalysis analysis;
        QObject viewer;
        analysis.watch(&viewer);
        double playhead = 9.9;
        analysis.setPlayhead([&playhead] { return playhead; });
        const quint16 port = portOf(analysis);
        QVERIFY(port > 0);

        // A frame counts once the next one begins, and a datagram ends anywhere in a line.
        const QByteArray frames = frame(10.0, -20) + frame(10.04, -30) + frame(10.08, -40);
        send(port, frames.first(700));
        send(port, frames.sliced(700));
        QTest::qWait(80);
        QCOMPARE(analysis.leftDb(), AudioAnalysis::kFloorDb);
        playhead = 10.01;
        QTRY_COMPARE(analysis.leftDb(), -20.0);
        QCOMPARE(analysis.bands().last(), -20.0);
        QCOMPARE(analysis.momentaryLufs(), -20.0);
        playhead = 10.05;
        QTRY_COMPARE(analysis.leftDb(), -30.0);

        // After a jump back the frames of the old position are not shown.
        playhead = 1;
        send(port, frame(1.0, -10) + frame(1.04, -10));
        QTRY_COMPARE(analysis.leftDb(), -10.0);
        analysis.reset();
        QCOMPARE(analysis.leftDb(), AudioAnalysis::kFloorDb);
    }

    void onlyAViewerKeepsTheFilter()
    {
        AudioAnalysis analysis;
        QSignalSpy changed(&analysis, &AudioAnalysis::filterChanged);
        QVERIFY(analysis.mpvAudioFilter().isEmpty());
        QObject first;
        analysis.watch(&first);
        {
            QObject second;
            analysis.watch(&second);
            analysis.watch(&second);
            QCOMPARE(changed.count(), 1);
            QVERIFY(!analysis.mpvAudioFilter().isEmpty());
        }
        QVERIFY(analysis.isWatched());
        analysis.unwatch(&first);
        QVERIFY(analysis.mpvAudioFilter().isEmpty());
        QCOMPARE(changed.count(), 2);
        analysis.watch(&first);
        QVERIFY(portOf(analysis) > 0);
    }
};

QTEST_GUILESS_MAIN(AudioAnalysisTest)
#include "tst_audio_analysis.moc"
