#include "system_probes.h"
#include "system_probe_factories.h"

#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/playback_queue.h"
#include "playback/loudness_measure.h"
#include "playback/mpv_player.h"
#include "playback/music_engine.h"
#include "playback/music_preferences.h"

#include <QCoreApplication>
#include <QDataStream>
#include <QDateTime>
#include <QDir>
#include <QElapsedTimer>
#include <QFile>
#include <QFileInfo>
#include <QHostAddress>
#include <QJsonDocument>
#include <QJsonObject>
#include <QProcessEnvironment>
#include <QRegularExpression>
#include <QTcpServer>
#include <QTcpSocket>
#include <QTemporaryDir>
#include <QThread>

#include <cmath>
#include <functional>
#include <memory>

namespace baander::qualify {

namespace {

struct AudioSinkInfo
{
    bool present = false;
    bool hdmi = false;
    QString description;
};

AudioSinkInfo detectAudioSink(const QProcessEnvironment &environment)
{
    AudioSinkInfo sink;
    QStringList descriptions;

    QFile cards(QStringLiteral("/proc/asound/cards"));
    if (cards.open(QIODevice::ReadOnly | QIODevice::Text)) {
        static const QRegularExpression cardLine(
            QStringLiteral("^\\s*\\d+\\s+\\[([^\\]]+)\\]:\\s*(.*)$"));
        for (const QString &line : QString::fromUtf8(cards.readAll()).split(QLatin1Char('\n'))) {
            const QRegularExpressionMatch match = cardLine.match(line);
            if (!match.hasMatch()) continue;
            sink.present = true;
            const QString name = match.captured(2).trimmed();
            const QString entry = match.captured(1).trimmed()
                + (name.isEmpty() ? QString() : QStringLiteral(" - ") + name);
            if (!descriptions.contains(entry)) descriptions.append(entry);
        }
    }

    QFile pcm(QStringLiteral("/proc/asound/pcm"));
    if (pcm.open(QIODevice::ReadOnly | QIODevice::Text)) {
        for (const QString &line : QString::fromUtf8(pcm.readAll()).split(QLatin1Char('\n'))) {
            const QString trimmed = line.trimmed();
            if (trimmed.isEmpty() || !trimmed.contains(QStringLiteral("playback"), Qt::CaseInsensitive)) continue;
            sink.present = true;
            if (trimmed.contains(QStringLiteral("HDMI"), Qt::CaseInsensitive)
                || trimmed.contains(QStringLiteral("DisplayPort"), Qt::CaseInsensitive)) {
                sink.hdmi = true;
            }
        }
    }

    const QDir snd(QStringLiteral("/dev/snd"));
    if (snd.exists() && !snd.entryList(QDir::AllEntries | QDir::System | QDir::NoDotAndDotDot).isEmpty()) {
        sink.present = true;
    }

    const QString runtime = environment.value(QStringLiteral("XDG_RUNTIME_DIR"));
    if (!runtime.isEmpty()) {
        if (QFileInfo::exists(runtime + QStringLiteral("/pipewire-0"))) {
            sink.present = true;
            if (!descriptions.contains(QStringLiteral("PipeWire"))) descriptions.append(QStringLiteral("PipeWire"));
        }
        if (QFileInfo::exists(runtime + QStringLiteral("/pulse/native"))) {
            sink.present = true;
            if (!descriptions.contains(QStringLiteral("PulseAudio"))) descriptions.append(QStringLiteral("PulseAudio"));
        }
    }

    sink.description = descriptions.isEmpty() ? (sink.present ? QStringLiteral("audio output") : QString())
                                               : descriptions.join(QStringLiteral(", "));
    return sink;
}

class LoopbackDeliveryServer : public QObject
{
public:
    explicit LoopbackDeliveryServer(QByteArray wav, QObject *parent = nullptr)
        : QObject(parent)
        , wav_(std::move(wav))
    {
        connect(&server_, &QTcpServer::newConnection, this, [this] {
            while (QTcpSocket *socket = server_.nextPendingConnection()) serve(socket);
        });
        if (!server_.listen(QHostAddress::LocalHost, 0)) {
            qWarning("baander-qualify: could not listen on a loopback port for the audio probe");
        }
    }

    QUrl baseUrl() const
    {
        return QUrl(QStringLiteral("http://127.0.0.1:%1").arg(server_.serverPort()));
    }

    QString trackUrl() const
    {
        return QStringLiteral("http://127.0.0.1:%1/track.wav?exp=4102444800&sig=qualify").arg(server_.serverPort());
    }

private:
    void serve(QTcpSocket *socket)
    {
        auto buffer = std::make_shared<QByteArray>();
        auto handled = std::make_shared<bool>(false);
        connect(socket, &QTcpSocket::readyRead, this, [this, socket, buffer, handled] {
            if (*handled) return;
            buffer->append(socket->readAll());
            const qsizetype headerEnd = buffer->indexOf("\r\n\r\n");
            if (headerEnd < 0) return;
            const QList<QByteArray> lines = buffer->left(headerEnd).split('\n');
            if (lines.isEmpty()) return;
            const QList<QByteArray> requestLine = lines.first().trimmed().split(' ');
            if (requestLine.size() < 2) return;
            const QByteArray target = requestLine.at(1);
            const qsizetype query = target.indexOf('?');
            const QByteArray path = query >= 0 ? target.left(query) : target;

            qsizetype contentLength = 0;
            for (int i = 1; i < lines.size(); ++i) {
                const QByteArray line = lines.at(i).trimmed();
                const qsizetype colon = line.indexOf(':');
                if (colon <= 0) continue;
                if (line.left(colon).trimmed().toLower() == "content-length") {
                    bool ok = false;
                    const qlonglong parsed = line.mid(colon + 1).trimmed().toLongLong(&ok);
                    if (ok) contentLength = static_cast<qsizetype>(parsed);
                }
            }
            if (buffer->size() < headerEnd + 4 + contentLength) return;
            *handled = true;

            int status = 200;
            QByteArray contentType;
            QByteArray body;
            if (path == "/api/stream/delivery") {
                contentType = "application/json";
                body = QJsonDocument(QJsonObject{
                    {QStringLiteral("kind"), QStringLiteral("original")},
                    {QStringLiteral("url"), trackUrl()},
                    {QStringLiteral("requestId"), QJsonValue::Null},
                }).toJson(QJsonDocument::Compact);
            } else if (path.startsWith("/api/user/")) {
                status = 204;
            } else if (path == "/track.wav") {
                contentType = "audio/wav";
                body = wav_;
            } else {
                status = 404;
                body = "{}";
                contentType = "application/json";
            }

            QByteArray response = "HTTP/1.1 " + QByteArray::number(status) + " OK\r\n";
            if (!contentType.isEmpty()) response += "Content-Type: " + contentType + "\r\n";
            response += "Content-Length: " + QByteArray::number(body.size()) + "\r\n";
            response += "Connection: close\r\n\r\n";
            response += body;
            socket->write(response);
            socket->disconnectFromHost();
        });
        connect(socket, &QTcpSocket::disconnected, socket, &QObject::deleteLater);
    }

    QTcpServer server_;
    QByteArray wav_;
};

QByteArray toneWav(int sampleRate, double seconds)
{
    const int frames = static_cast<int>(sampleRate * seconds);
    const quint32 dataSize = static_cast<quint32>(frames * 2 * 2);
    QByteArray data;
    data.reserve(static_cast<qsizetype>(44 + dataSize));
    QDataStream stream(&data, QIODevice::WriteOnly);
    stream.setByteOrder(QDataStream::LittleEndian);
    stream.writeRawData("RIFF", 4);
    stream << static_cast<quint32>(36 + dataSize);
    stream.writeRawData("WAVE", 4);
    stream.writeRawData("fmt ", 4);
    stream << static_cast<quint32>(16);
    stream << static_cast<quint16>(1);
    stream << static_cast<quint16>(2);
    stream << static_cast<quint32>(sampleRate);
    stream << static_cast<quint32>(sampleRate * 2 * 2);
    stream << static_cast<quint16>(4);
    stream << static_cast<quint16>(16);
    stream.writeRawData("data", 4);
    stream << dataSize;
    for (int frame = 0; frame < frames; ++frame) {
        const double sample = std::sin(2.0 * M_PI * 1000.0 * frame / sampleRate);
        const qint16 value = static_cast<qint16>(std::lround(sample * 1200.0));
        stream << value << value;
    }
    return data;
}

class NullMeasurer final : public playback::LoudnessMeasurer
{
public:
    playback::LoudnessMeasurement measure(const QString &) override { return {}; }
};

playback::MusicAudioPreferences transparentAudioPreferences()
{
    playback::MusicAudioPreferences preferences = playback::MusicAudioPreferences::defaults();
    preferences.eqEnabled = false;
    preferences.normalizationEnabled = false;
    preferences.masterGain = 0.0;
    preferences.compressionEnabled = false;
    preferences.stereoEnabled = false;
    preferences.crossfeedEnabled = false;
    preferences.loudnessContourEnabled = false;
    return preferences;
}

class SystemPassthroughProbe final : public PassthroughProbe
{
public:
    explicit SystemPassthroughProbe(QProcessEnvironment environment = QProcessEnvironment::systemEnvironment())
        : environment_(std::move(environment))
    {
    }

    PassthroughObservation inspect() override
    {
        PassthroughObservation observation;
        const AudioSinkInfo sink = detectAudioSink(environment_);
        observation.outputDevice = sink.description;
        if (!sink.present) {
            observation.available = false;
            observation.skipReason = QStringLiteral("No audio output device found.");
            return observation;
        }
        if (!playback::MpvPlayer::available()) {
            observation.available = false;
            observation.skipReason = QStringLiteral("This build has no libmpv; audio passthrough cannot be probed.");
            return observation;
        }

        observation.available = true;
        if (!sink.hdmi) {
            observation.detail = QStringLiteral("No HDMI or DisplayPort playback device was listed in /proc/asound/pcm.");
            return observation;
        }

        QString lastError;
        QString acceptedAo;
        for (const QString &ao : {QStringLiteral("pipewire"), QStringLiteral("pulse"), QStringLiteral("alsa")}) {
            QMap<QString, QString> options;
            options.insert(QStringLiteral("config"), QStringLiteral("no"));
            options.insert(QStringLiteral("vo"), QStringLiteral("null"));
            options.insert(QStringLiteral("ao"), ao);
            options.insert(QStringLiteral("idle"), QStringLiteral("yes"));
            options.insert(QStringLiteral("force-window"), QStringLiteral("no"));
            options.insert(QStringLiteral("audio-spdif"), QStringLiteral("ac3,eac3,dts,dts-hd,truehd"));
            playback::MpvPlayer player;
            QString error;
            if (player.initialize(options, &error)) {
                acceptedAo = ao;
                break;
            }
            lastError = error;
        }
        if (acceptedAo.isEmpty()) {
            observation.detail = QStringLiteral("mpv could not initialize an audio output: %1").arg(lastError);
            return observation;
        }

        observation.codecs = {QStringLiteral("ac3"), QStringLiteral("eac3"), QStringLiteral("dts-hd"),
                              QStringLiteral("truehd")};
        observation.detail = QStringLiteral(
            "mpv accepted audio-spdif=ac3,eac3,dts,dts-hd,truehd on ao=%1; confirm the receiver or TV shows the "
            "bitstream format while playing.").arg(acceptedAo);
        observation.metrics.insert(QStringLiteral("ao"), acceptedAo);
        return observation;
    }

private:
    QProcessEnvironment environment_;
};

class SystemBitPerfectProbe final : public BitPerfectProbe
{
public:
    explicit SystemBitPerfectProbe(QProcessEnvironment environment = QProcessEnvironment::systemEnvironment())
        : environment_(std::move(environment))
    {
    }

    BitPerfectObservation inspect(int sampleRate) override
    {
        BitPerfectObservation observation;
        const AudioSinkInfo sink = detectAudioSink(environment_);
        observation.outputDevice = sink.description;
        if (!sink.present) {
            observation.available = false;
            observation.skipReason = QStringLiteral("No audio output device found.");
            return observation;
        }
        if (!playback::MpvPlayer::available()) {
            observation.available = false;
            observation.skipReason = QStringLiteral("This build has no libmpv; bit-perfect output cannot be probed.");
            return observation;
        }
        observation.available = true;

        QTemporaryDir directory;
        if (!directory.isValid()) {
            observation.failureReason = QStringLiteral("Could not create a temporary directory for the bit-perfect probe.");
            return observation;
        }
        core::FileKeyStore keys(QDir(directory.path()).filePath(QStringLiteral("keys")));
        QString keyError;
        const auto key = keys.create(QStringLiteral("qualify"), &keyError);
        if (!key) {
            observation.failureReason = QStringLiteral("Could not create a probe key: %1").arg(keyError);
            return observation;
        }

        LoopbackDeliveryServer server(toneWav(sampleRate, 2.0));
        core::ApiClient api;
        api.setBaseUrl(server.baseUrl());
        api.setClientId(QStringLiteral("baander_tv_device"));
        api.setDpopKey(key);
        core::TokenPair tokens;
        tokens.accessToken = QStringLiteral("qualify-access");
        tokens.refreshToken = QStringLiteral("qualify-refresh");
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);

        core::PlaybackQueue queue;
        playback::MusicEngine engine;
        engine.setQueue(&queue);
        engine.setApiClient(&api);
        engine.setLoudnessCachePath(QDir(directory.path()).filePath(QStringLiteral("loudness.json")));
        engine.setLoudnessMeasurer(std::make_shared<NullMeasurer>());
        engine.setAudioPreferences(transparentAudioPreferences());
        engine.setPlayerPreferences(playback::PlayerPreferences::defaults());

        QString engineError;
        QObject::connect(&engine, &playback::MusicEngine::errorOccurred, &engine,
                         [&engineError](const QString &message) { engineError = message; });
        const QVariantList tracks{
            QVariantMap{{QStringLiteral("publicId"), QStringLiteral("qualify-%1").arg(sampleRate)},
                        {QStringLiteral("title"), QStringLiteral("Qualification tone")}},
        };
        if (!queue.startPlaylist(QStringLiteral("qualify"), QStringLiteral("Qualification"), tracks)) {
            observation.failureReason = QStringLiteral("Could not start the qualification playlist.");
            return observation;
        }

        QElapsedTimer timer;
        timer.start();
        while (timer.elapsed() < 12000) {
            QCoreApplication::processEvents(QEventLoop::AllEvents, 20);
            if (engine.bitPerfect()) {
                observation.bitPerfect = true;
                break;
            }
            if (engine.state() == QStringLiteral("error") || !engineError.isEmpty()) break;
            QThread::msleep(10);
        }
        observation.outputMode = engine.outputMode();
        if (observation.bitPerfect) {
            observation.detail = QStringLiteral("MusicEngine outputMode=bit-perfect; output params matched the %1 Hz s16 stereo source.")
                                     .arg(sampleRate);
        } else if (!engineError.isEmpty()) {
            observation.failureReason = QStringLiteral("MusicEngine playback failed at %1 Hz: %2")
                                            .arg(sampleRate)
                                            .arg(engineError);
        } else {
            observation.detail = QStringLiteral(
                "MusicEngine stayed in %1 output after %2 ms; PipeWire may be resampling the source rate or the output format differs.")
                                     .arg(observation.outputMode)
                                     .arg(timer.elapsed());
        }
        engine.stop();
        QCoreApplication::processEvents(QEventLoop::AllEvents, 20);
        return observation;
    }

private:
    QProcessEnvironment environment_;
};

} // namespace

std::shared_ptr<PassthroughProbe> makeSystemPassthroughProbe()
{
    return std::make_shared<SystemPassthroughProbe>();
}

std::shared_ptr<BitPerfectProbe> makeSystemBitPerfectProbe()
{
    return std::make_shared<SystemBitPerfectProbe>();
}

} // namespace baander::qualify
