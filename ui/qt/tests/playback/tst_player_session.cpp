#include "playback/video_player_session.h"

#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/member_store.h"
#include "core/watch_together.h"
#include "core/watch_together_reporter.h"

#include "../core/local_http_server.h"

#include <QDateTime>
#include <QDir>
#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QTemporaryDir>
#include <QTest>
#include <QUrl>
#include <QUrlQuery>

#include <cmath>
#include <functional>
#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

namespace {

LocalHttpServer::Response jsonResponse(int status, const QJsonObject &object)
{
    return LocalHttpServer::Response{
        status,
        {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
        QJsonDocument(object).toJson(QJsonDocument::Compact),
    };
}

QJsonObject requestBody(const LocalHttpServer::Request &request)
{
    return QJsonDocument::fromJson(request.body).object();
}

QString queryValue(const QByteArray &target, const QString &key)
{
    const QUrl url(QStringLiteral("http://localhost") + QString::fromUtf8(target));
    return QUrlQuery(url).queryItemValue(key);
}

QJsonObject audioTrack(const QString &key, int index, const QString &language,
                       int channels = 6, bool isDefault = false, bool commentary = false)
{
    return QJsonObject{
        {u"key"_s, key}, {u"index"_s, index}, {u"language"_s, language},
        {u"title"_s, language.toUpper()}, {u"codec"_s, u"truehd"_s}, {u"channels"_s, channels},
        {u"isDefault"_s, isDefault}, {u"isCommentary"_s, commentary},
    };
}

QJsonObject subtitleTrack(const QString &key, int index, const QString &language, bool sdh = false)
{
    return QJsonObject{
        {u"key"_s, key}, {u"sourceKind"_s, u"embedded"_s}, {u"listingRevision"_s, u"rev-1"_s},
        {u"index"_s, index}, {u"language"_s, language}, {u"title"_s, language.toUpper()},
        {u"codec"_s, u"subrip"_s}, {u"isDefault"_s, false}, {u"isForced"_s, false},
        {u"isSdh"_s, sdh}, {u"isText"_s, true},
    };
}

QJsonObject sidecarTrack(const QString &key, const QString &language, const QString &title,
                         const QJsonArray &fontKeys = QJsonArray())
{
    return QJsonObject{
        {u"key"_s, key}, {u"sourceKind"_s, u"sidecar"_s}, {u"listingRevision"_s, u"rev-listing"_s},
        {u"fontKeys"_s, fontKeys},
        {u"index"_s, QJsonValue::Null}, {u"language"_s, language}, {u"title"_s, title},
        {u"codec"_s, u"webvtt"_s}, {u"isDefault"_s, false}, {u"isForced"_s, false},
        {u"isSdh"_s, false}, {u"isText"_s, true},
    };
}

QString testSidecarKey(QChar digit)
{
    return QStringLiteral("x") + QString(32, digit);
}

QJsonObject information(const QJsonArray &audio, const QJsonArray &subtitles,
                        const QJsonArray &qualities = QJsonArray())
{
    return QJsonObject{
        {u"qualityChoices"_s, qualities},
        {u"audioTracks"_s, audio},
        {u"subtitleTracks"_s, subtitles},
        {u"chapters"_s, QJsonArray{}},
        {u"preview"_s, QJsonObject{}},
    };
}

QJsonObject audioSelection(int version, const QString &effective, const QString &source,
                           const QJsonValue &choice = QJsonValue::Null)
{
    return QJsonObject{
        {u"version"_s, version},
        {u"choice"_s, choice},
        {u"effectiveTrackKey"_s, effective.isEmpty() ? QJsonValue(QJsonValue::Null) : QJsonValue(effective)},
        {u"source"_s, source},
    };
}

QJsonObject subtitleSelection(int version, const QString &effective, const QString &source,
                              const QJsonValue &choice = QJsonValue::Null)
{
    return QJsonObject{
        {u"version"_s, version},
        {u"choice"_s, choice},
        {u"effectiveTrackKey"_s, effective.isEmpty() ? QJsonValue(QJsonValue::Null) : QJsonValue(effective)},
        {u"source"_s, source},
    };
}

QJsonObject trackChoice(const QString &language, bool commentary = false)
{
    return QJsonObject{
        {u"language"_s, language}, {u"channels"_s, 2}, {u"commentary"_s, commentary},
    };
}

QJsonObject subtitleChoice(const QString &language, bool sdh = false, const QString &title = {})
{
    return QJsonObject{
        {u"mode"_s, u"track"_s}, {u"language"_s, language}, {u"forced"_s, false},
        {u"sdh"_s, sdh},
        {u"title"_s, title.isEmpty() ? QJsonValue(QJsonValue::Null) : QJsonValue(title)},
    };
}

QJsonObject viewingRow(const QString &episodeId, const QString &videoId, const QString &title)
{
    return QJsonObject{
        {u"titleKind"_s, u"episode"_s}, {u"titleId"_s, episodeId}, {u"videoId"_s, videoId},
        {u"title"_s, title}, {u"seriesTitle"_s, u"Severance"_s},
        {u"seasonNumber"_s, 1}, {u"episodeNumber"_s, 2}, {u"positionSeconds"_s, 0},
        {u"posterUrl"_s, QJsonValue::Null}, {u"lastPlayedAt"_s, QJsonValue::Null},
        {u"expiresAt"_s, QJsonValue::Null},
    };
}

class FakeMediaBackend : public MediaBackend
{
public:
    struct LoadCall
    {
        QString url;
        double start = 0;
        bool paused = false;
    };

    bool isAvailable() const override { return true; }

    bool initialize(const QMap<QString, QString> &options, QString *error) override
    {
        initializedOptions = options;
        if (error) error->clear();
        return true;
    }

    bool load(const QString &url, double startSeconds, bool paused) override
    {
        loads.append(LoadCall{url, startSeconds, paused});
        position_ = startSeconds;
        paused_ = paused;
        emit fileLoaded();
        return true;
    }

    void stop() override
    {
        ++stopCount;
        position_ = 0;
        paused_ = false;
    }

    void setPaused(bool paused) override
    {
        if (paused_ == paused) return;
        paused_ = paused;
        emit pauseChanged(paused_);
    }

    void seek(double seconds) override
    {
        seeks.append(seconds);
        position_ = seconds;
        emit positionChanged(position_);
    }

    bool selectTrackByStreamIndex(const QString &type, int streamIndex) override
    {
        selections.append({type, streamIndex});
        return true;
    }

    bool selectSubtitleTrack(int trackId) override
    {
        subtitleSelections.append(trackId);
        return true;
    }

    bool addSubtitleFile(const QString &filePath, const QString &title, const QString &language) override
    {
        QFile file(filePath);
        QByteArray bytes;
        if (file.open(QIODevice::ReadOnly)) bytes = file.readAll();
        addedSubtitlePaths.append(filePath);
        addedSubtitleBytes.append(bytes);
        addedSubtitleTitles.append(title);
        addedSubtitleLanguages.append(language);
        return true;
    }

    bool removeExternalSubtitles() override
    {
        ++removeSubtitleCalls;
        return true;
    }

    bool setPropertyString(const QString &name, const QString &value) override
    {
        properties.insert(name, value);
        return true;
    }

    double position() const override { return position_; }
    double duration() const override { return duration_; }
    bool isPaused() const override { return paused_; }
    QVariantList tracks() const override { return {}; }
    QVariant property(const QString &name) const override { return values.value(name); }
    QString propertyString(const QString &name) const override { return strings.value(name); }
    double propertyDouble(const QString &name, double fallback) const override
    {
        return doubles.contains(name) ? doubles.value(name) : fallback;
    }

    void setDuration(double duration) { duration_ = duration; }

    void emitPosition(double position)
    {
        position_ = position;
        emit positionChanged(position);
    }

    void emitEndAt(double position, double duration)
    {
        position_ = position;
        duration_ = duration;
        emit durationChanged(duration_);
        emit positionChanged(position);
        emit endFile(QStringLiteral("eof"));
    }

    QMap<QString, QString> initializedOptions;
    QMap<QString, QString> strings;
    QMap<QString, QVariant> values;
    QMap<QString, double> doubles;
    QList<LoadCall> loads;
    QList<QPair<QString, int>> selections;
    QList<int> subtitleSelections;
    QList<QString> addedSubtitlePaths;
    QList<QByteArray> addedSubtitleBytes;
    QList<QString> addedSubtitleTitles;
    QList<QString> addedSubtitleLanguages;
    QMap<QString, QString> properties;
    QList<double> seeks;
    int stopCount = 0;
    int removeSubtitleCalls = 0;

private:
    double position_ = 0;
    double duration_ = 120;
    bool paused_ = false;
};

struct ActivityRecord
{
    QString memberId;
    QString path;
    QJsonObject body;
};

struct Fixture {
    QTemporaryDir directory;
    FileKeyStore keys;
    MemberStore members;
    LocalHttpServer server;
    ApiClient api;
    ApiClient apiB;
    VideoPlaybackEngine engine;
    VideoPlayerSession session;
    FakeMediaBackend *backend = nullptr;
    QList<ActivityRecord> activity;
    QMap<QString, QString> upNextByMember;

    QMap<QString, QJsonObject> info;
    QMap<QString, QJsonObject> audioPrefs;
    QMap<QString, QJsonObject> subtitlePrefs;
    QMap<QString, QJsonObject> intros;
    QMap<QString, QJsonObject> upNext;
    bool autoSkipIntroSetting = false;
    bool autoplaySetting = true;
    QList<QJsonObject> deliveryRequests;
    QList<QJsonObject> audioPutBodies;
    QList<QJsonObject> subtitlePutBodies;
    bool sourceQualityAvailable = false;
    bool deliveryFails = false;
    QString unavailableQuality;
    QStringList subSignRequests;
    QStringList subAssetReads;
    std::function<LocalHttpServer::Response(const LocalHttpServer::Request &, const QJsonObject &)> onPutAudio;
    std::function<LocalHttpServer::Response(const LocalHttpServer::Request &, const QJsonObject &)> onPutSubtitle;

    explicit Fixture()
        : keys(directory.filePath(u"keys"_s))
        , members(directory.filePath(u"members"_s))
    {
        const auto key = keys.create(u"key-a"_s);
        const auto keyB = keys.create(u"key-b"_s);
        Q_ASSERT(key != nullptr && keyB != nullptr);
        api.setBaseUrl(server.baseUrl());
        api.setClientId(u"baander_tv_device_001"_s);
        api.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access-a"_s;
        tokens.refreshToken = u"refresh-a"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);
        apiB.setBaseUrl(server.baseUrl());
        apiB.setClientId(u"baander_tv_device_001"_s);
        apiB.setDpopKey(keyB);
        TokenPair tokensB;
        tokensB.accessToken = u"access-b"_s;
        tokensB.refreshToken = u"refresh-b"_s;
        tokensB.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        apiB.setTokens(tokensB);
        Member memberA;
        memberA.id = u"member-a"_s;
        memberA.subject = u"subject-a"_s;
        memberA.displayName = u"Alice"_s;
        memberA.keyId = u"key-a"_s;
        memberA.keyBackend = KeyBackend::File;
        members.add(memberA);
        Member memberB;
        memberB.id = u"member-b"_s;
        memberB.subject = u"subject-b"_s;
        memberB.displayName = u"Ben"_s;
        memberB.keyId = u"key-b"_s;
        memberB.keyBackend = KeyBackend::File;
        members.add(memberB);

        auto fake = std::make_unique<FakeMediaBackend>();
        backend = fake.get();
        engine.setApiClient(&api);
        engine.setBackend(std::move(fake));
        engine.setMpvOptionOverrides({{u"vo"_s, u"null"_s}, {u"ao"_s, u"null"_s}});
        OutputCapabilities capabilities;
        capabilities.compositorColorManagement = true;
        capabilities.vulkan = true;
        engine.setOutputCapabilities(capabilities);
        session.setApiClient(&api);
        session.setEngine(&engine);

        server.setHandler([this](const LocalHttpServer::Request &request) {
            return handle(request);
        });
    }

    LocalHttpServer::Response handle(const LocalHttpServer::Request &request)
    {
        const QString path = QString::fromUtf8(request.path);
        const QString method = QString::fromUtf8(request.method);
        if (method == "POST" && path.startsWith(QStringLiteral("/api/activity/videos/"))) {
            const QString authorization = QString::fromUtf8(request.headers.value("authorization"));
            const QString memberId = authorization.contains(u"access-b"_s)
                ? QStringLiteral("member-b") : QStringLiteral("member-a");
            const QJsonObject body = requestBody(request);
            activity.append(ActivityRecord{memberId, path, body});
            if (path.endsWith(QStringLiteral("/credits"))) {
                upNextByMember.insert(memberId, QStringLiteral("episode-2"));
                return LocalHttpServer::Response{204, {}, QByteArray()};
            }
            if (memberId == QStringLiteral("member-a")
                && body.value(u"positionSeconds"_s).toDouble() >= 108.0) {
                upNextByMember.insert(memberId, QStringLiteral("episode-2"));
            }
            return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"recorded"_s, true}}}});
        }
        if (path == "/api/stream/delivery" && method == "POST") {
            const QJsonObject body = requestBody(request);
            deliveryRequests.append(body);
            if (deliveryFails) return jsonResponse(500, QJsonObject{});
            if (!unavailableQuality.isEmpty()
                && body.value(u"qualityTier"_s).toString() == unavailableQuality) {
                return jsonResponse(200, QJsonObject{
                    {u"kind"_s, u"incompatible"_s},
                    {u"reason"_s, u"requested_quality_unavailable"_s},
                    {u"requestId"_s, body.value(u"requestId"_s).toString()},
                });
            }
            QJsonObject selection{
                {u"container"_s, u"matroska"_s}, {u"transport"_s, u"file"_s},
                {u"videoStreamIndex"_s, 0},
                {u"audioStreamIndex"_s, body.contains(u"audioStreamIndex"_s)
                    ? body.value(u"audioStreamIndex"_s).toInt() : 1},
            };
            QJsonObject answer{
                {u"kind"_s, u"original"_s},
                {u"url"_s, u"https://media.baander.app/api/stream/video?id=%1&sig=sig&exp=4102444800"_s.arg(body.value(u"id"_s).toString())},
                {u"requestId"_s, body.value(u"requestId"_s).toString()},
                {u"reason"_s, QJsonValue::Null},
                {u"selection"_s, selection},
                {u"subtitleDelivery"_s, body.contains(u"selectedSubtitleKey"_s) ? u"independent"_s : u"off"_s},
            };
            if (sourceQualityAvailable) answer.insert(u"sourceQualityAvailable"_s, true);
            if (body.contains(u"selectedSubtitleKey"_s)) {
                answer.insert(u"selectedSubtitleKey"_s, body.value(u"selectedSubtitleKey"_s));
            }
            return jsonResponse(200, answer);
        }
        if (path == "/api/user/settings" && method == "GET") {
            return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{
                QJsonObject{{u"key"_s, u"video.auto_skip_intro"_s}, {u"value"_s, autoSkipIntroSetting}},
                QJsonObject{{u"key"_s, u"video.autoplay_next_episode"_s}, {u"value"_s, autoplaySetting}},
            }}});
        }
        const QString videoId = queryValue(request.target, u"videoId"_s);
        const QString episodeId = queryValue(request.target, u"episodeId"_s);
        const QString prefKey = videoId + QLatin1Char('|') + episodeId;
        if (path == "/api/user/audio-track-preferences" && method == "GET") {
            const QJsonObject data = audioPrefs.contains(prefKey)
                ? audioPrefs.value(prefKey)
                : audioSelection(0, u"a1-en"_s, u"source"_s);
            return jsonResponse(200, QJsonObject{{u"data"_s, data}});
        }
        if (path == "/api/user/subtitle-preferences" && method == "GET") {
            const QJsonObject data = subtitlePrefs.contains(prefKey)
                ? subtitlePrefs.value(prefKey)
                : subtitleSelection(0, QString(), u"source"_s);
            return jsonResponse(200, QJsonObject{{u"data"_s, data}});
        }
        if (path == "/api/user/audio-track-preferences/series" && method == "PUT") {
            const QJsonObject body = requestBody(request);
            audioPutBodies.append(body);
            if (onPutAudio) return onPutAudio(request, body);
            return jsonResponse(200, QJsonObject{{u"data"_s, audioSelection(
                body.value(u"expectedVersion"_s).toInt() + 1,
                body.value(u"trackKey"_s).toString(), u"series"_s,
                trackChoice(u"dan"_s))}});
        }
        if (path == "/api/user/subtitle-preferences/series" && method == "PUT") {
            const QJsonObject body = requestBody(request);
            subtitlePutBodies.append(body);
            if (onPutSubtitle) return onPutSubtitle(request, body);
            const QJsonValue key = body.value(u"trackKey"_s);
            return jsonResponse(200, QJsonObject{{u"data"_s, subtitleSelection(
                body.value(u"expectedVersion"_s).toInt() + 1,
                key.isString() ? key.toString() : QString(), u"series"_s,
                key.isString() ? QJsonValue(subtitleChoice(u"dan"_s)) : QJsonValue(QJsonObject{{u"mode"_s, u"off"_s}, {u"language"_s, QJsonValue::Null}, {u"forced"_s, QJsonValue::Null}, {u"sdh"_s, QJsonValue::Null}, {u"title"_s, QJsonValue::Null}}))}});
        }
        const QString prefix = QStringLiteral("/api/videos/");
        if (path.startsWith(prefix) && path.contains(QStringLiteral("/subtitle-assets/"))) {
            QString rest = path.mid(prefix.size());
            const qsizetype marker = rest.indexOf(QStringLiteral("/subtitle-assets/"));
            const QString videoId = QUrl::fromPercentEncoding(rest.left(marker).toUtf8());
            QString tail = rest.mid(marker + QStringLiteral("/subtitle-assets/").size());
            const bool sign = tail.endsWith(QStringLiteral("/sign"));
            if (sign) tail.chop(QStringLiteral("/sign").size());
            const QString key = QUrl::fromPercentEncoding(tail.toUtf8());
            if (sign && method == "POST") {
                subSignRequests.append(videoId + QLatin1Char('|') + key);
                const QString url = QStringLiteral("/api/videos/%1/subtitle-assets/%2?principal=user-1&revision=rev-1&format=vtt&sig=abc&exp=4102444800")
                                        .arg(videoId, key);
                return jsonResponse(200, QJsonObject{
                    {u"url"_s, url},
                    {u"sig"_s, u"abc"_s},
                    {u"exp"_s, qint64{4102444800LL}},
                    {u"revision"_s, u"rev-asset"_s},
                    {u"sourceRevision"_s, u"src-1"_s},
                    {u"format"_s, u"vtt"_s},
                    {u"mimeType"_s, u"text/vtt"_s},
                });
            }
            if (!sign && method == "GET") {
                subAssetReads.append(videoId + QLatin1Char('|') + key);
                return LocalHttpServer::Response{
                    200, {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("text/vtt")}},
                    QByteArrayLiteral("WEBVTT\n\n00:01.000 --> 00:02.000\n") + (videoId + QLatin1Char('|') + key).toUtf8()};
            }
            return jsonResponse(404, QJsonObject{});
        }
        if (path.startsWith(prefix) && path.endsWith(QStringLiteral("/playback-information"))
            && method == "GET") {
            QString id = path.mid(prefix.size());
            id.chop(QStringLiteral("/playback-information").size());
            id = QUrl::fromPercentEncoding(id.toUtf8());
            if (!info.contains(id)) return jsonResponse(404, QJsonObject{});
            return jsonResponse(200, QJsonObject{{u"data"_s, info.value(id)}});
        }
        const QString episodePrefix = QStringLiteral("/api/tv/episodes/");
        if (path.startsWith(episodePrefix) && method == "GET") {
            const QString rest = path.mid(episodePrefix.size());
            const int videosMarker = rest.indexOf(QStringLiteral("/videos/"));
            if (videosMarker > 0) {
                const QString ep = QUrl::fromPercentEncoding(rest.left(videosMarker).toUtf8());
                const QString tail = rest.mid(videosMarker + QStringLiteral("/videos/").size());
                QString video;
                QString suffix;
                if (tail.endsWith(QStringLiteral("/intro-segments"))) {
                    video = tail.left(tail.size() - QStringLiteral("/intro-segments").size());
                    suffix = QStringLiteral("intro");
                } else if (tail.endsWith(QStringLiteral("/up-next"))) {
                    video = tail.left(tail.size() - QStringLiteral("/up-next").size());
                    suffix = QStringLiteral("up-next");
                }
                const QString key = ep + QLatin1Char('|') + QUrl::fromPercentEncoding(video.toUtf8());
                if (suffix == QStringLiteral("intro")) {
                    const QJsonObject segments = intros.contains(key)
                        ? intros.value(key) : QJsonObject{{u"segments"_s, QJsonArray{}}};
                    return jsonResponse(200, QJsonObject{{u"data"_s, segments}});
                }
                if (suffix == QStringLiteral("up-next") && upNext.contains(key)) {
                    return jsonResponse(200, QJsonObject{{u"data"_s, upNext.value(key)}});
                }
            }
            return jsonResponse(404, QJsonObject{});
        }
        return jsonResponse(404, QJsonObject{});
    }
};

VideoPlaybackRequest episodeRequest(const QString &episodeId = u"ep-1"_s,
                                    const QString &videoId = u"video-1"_s,
                                    const QString &title = u"Episode 1"_s)
{
    VideoPlaybackRequest request;
    request.videoId = videoId;
    request.title = title;
    request.titleKind = u"episode"_s;
    request.titleId = episodeId;
    return request;
}

QJsonObject successorData(const QString &episodeId, const QString &videoId,
                          const QJsonValue &credits, const QJsonObject &successor)
{
    return QJsonObject{
        {u"sourceEpisodeId"_s, episodeId},
        {u"sourceVideoId"_s, videoId},
        {u"fileHash"_s, u"hash-1"_s},
        {u"fileEndSourceEpisodeId"_s, episodeId},
        {u"sourceDurationSeconds"_s, 120.0},
        {u"creditsStartSeconds"_s, credits},
        {u"successorStartSeconds"_s, QJsonValue::Null},
        {u"successor"_s, successor},
        {u"fileEndSuccessor"_s, QJsonValue::Null},
    };
}

} // namespace

class PlayerSessionTest : public QObject
{
    Q_OBJECT

private slots:
    void savedEnglishSdhChoicePlaysSubstituteWithoutRewritingTheChoice()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 4, u"eng"_s), subtitleTrack(u"s1-da"_s, 5, u"dan"_s)}));
        fixture.audioPrefs.insert(u"video-1|ep-1"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-1|ep-1"_s, subtitleSelection(
            4, u"s1-en"_s, u"series_substitute"_s, subtitleChoice(u"eng"_s, true, u"English SDH"_s)));

        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.session.state(), u"ready"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        QCOMPARE(fixture.session.selectedSubtitleKey(), u"s1-en"_s);
        QCOMPARE(fixture.session.selectedAudioKey(), u"a1-en"_s);
        QVERIFY(fixture.session.subtitleSelection().choice.has_value());
        QCOMPARE(fixture.session.subtitleSelection().choice->language, u"eng"_s);
        QVERIFY(fixture.session.subtitleSelection().choice->sdh.value());
        QCOMPARE(fixture.session.subtitleSelection().source, u"series_substitute"_s);
        QVERIFY(fixture.audioPutBodies.isEmpty());
        QVERIFY(fixture.subtitlePutBodies.isEmpty());

        QVERIFY(!fixture.deliveryRequests.isEmpty());
        const QJsonObject delivery = fixture.deliveryRequests.last();
        QCOMPARE(delivery.value(u"selectedSubtitleKey"_s).toString(), u"s1-en"_s);
        QCOMPARE(delivery.value(u"audioStreamIndex"_s).toInt(), 1);
        QVERIFY(fixture.backend->selections.contains(qMakePair(u"audio"_s, 1)));
        QVERIFY(fixture.backend->selections.contains(qMakePair(u"sub"_s, 4)));

        // The remembered choice is still English SDH; only the substitute track was played.
        const QJsonObject remembered = fixture.subtitlePrefs.value(u"video-1|ep-1"_s);
        const QJsonObject choice = remembered.value(u"choice"_s).toObject();
        QCOMPARE(choice.value(u"language"_s).toString(), u"eng"_s);
        QVERIFY(choice.value(u"sdh"_s).toBool());
    }

    void pickingDanishDuringEpisodeStartsNextEpisodeWithDanishTracks()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true), audioTrack(u"a1-da"_s, 2, u"dan"_s, 2)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 3, u"eng"_s), subtitleTrack(u"s1-da"_s, 4, u"dan"_s)}));
        fixture.info.insert(u"video-2"_s, information(
            QJsonArray{audioTrack(u"a2-en"_s, 1, u"eng"_s, 6, true), audioTrack(u"a2-da"_s, 2, u"dan"_s, 2)},
            QJsonArray{subtitleTrack(u"s2-en"_s, 3, u"eng"_s), subtitleTrack(u"s2-da"_s, 4, u"dan"_s)}));
        fixture.audioPrefs.insert(u"video-1|ep-1"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-1|ep-1"_s, subtitleSelection(1, u"s1-en"_s, u"source"_s));
        fixture.intros.insert(u"ep-1|video-1"_s, QJsonObject{{u"segments"_s, QJsonArray{}}});
        fixture.upNext.insert(u"ep-1|video-1"_s, successorData(
            u"ep-1"_s, u"video-1"_s, 25.0, viewingRow(u"ep-2"_s, u"video-2"_s, u"Episode 2"_s)));

        fixture.onPutAudio = [&fixture](const LocalHttpServer::Request &, const QJsonObject &body) {
            fixture.audioPrefs.insert(u"video-2|ep-2"_s, audioSelection(
                2, u"a2-da"_s, u"series"_s, trackChoice(u"dan"_s)));
            return jsonResponse(200, QJsonObject{{u"data"_s, audioSelection(
                body.value(u"expectedVersion"_s).toInt() + 1,
                body.value(u"trackKey"_s).toString(), u"series"_s, trackChoice(u"dan"_s))}});
        };
        fixture.onPutSubtitle = [&fixture](const LocalHttpServer::Request &, const QJsonObject &body) {
            fixture.subtitlePrefs.insert(u"video-2|ep-2"_s, subtitleSelection(
                2, u"s2-da"_s, u"series"_s, subtitleChoice(u"dan"_s)));
            return jsonResponse(200, QJsonObject{{u"data"_s, subtitleSelection(
                body.value(u"expectedVersion"_s).toInt() + 1,
                body.value(u"trackKey"_s).toString(), u"series"_s, subtitleChoice(u"dan"_s))}});
        };

        fixture.session.setCountdownDurationMs(150);
        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.session.state(), u"ready"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        QVERIFY(fixture.session.selectAudioTrack(u"a1-da"_s));
        QVERIFY(fixture.session.selectSubtitleTrack(u"s1-da"_s));
        QTRY_COMPARE(fixture.audioPutBodies.size(), 1);
        QTRY_COMPARE(fixture.subtitlePutBodies.size(), 1);
        QCOMPARE(fixture.audioPutBodies.first().value(u"expectedVersion"_s).toInt(), 1);
        QCOMPARE(fixture.audioPutBodies.first().value(u"trackKey"_s).toString(), u"a1-da"_s);
        QCOMPARE(fixture.subtitlePutBodies.first().value(u"expectedVersion"_s).toInt(), 1);
        QCOMPARE(fixture.subtitlePutBodies.first().value(u"trackKey"_s).toString(), u"s1-da"_s);
        QTRY_VERIFY(!fixture.session.preferences()->hasPendingSaves());

        fixture.backend->emitPosition(30);
        QTRY_VERIFY(fixture.session.countdownVisible());
        QCOMPARE(fixture.session.nextEpisodeTitle(), u"Episode 2"_s);
        QVERIFY(fixture.session.countdownSeconds() >= 1);

        QTRY_COMPARE_WITH_TIMEOUT(fixture.session.videoId(), u"video-2"_s, 4000);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.session.state(), u"ready"_s, 4000);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.engine.state(), u"playing"_s, 4000);
        QTRY_COMPARE(fixture.session.selectedAudioKey(), u"a2-da"_s);
        QTRY_COMPARE(fixture.session.selectedSubtitleKey(), u"s2-da"_s);

        QJsonObject nextDelivery;
        for (const QJsonObject &body : fixture.deliveryRequests) {
            if (body.value(u"id"_s).toString() == u"video-2"_s) nextDelivery = body;
        }
        QVERIFY(!nextDelivery.isEmpty());
        QCOMPARE(nextDelivery.value(u"audioStreamIndex"_s).toInt(), 2);
        QCOMPARE(nextDelivery.value(u"selectedSubtitleKey"_s).toString(), u"s2-da"_s);
        QVERIFY(fixture.backend->selections.contains(qMakePair(u"audio"_s, 2)));
        QVERIFY(fixture.backend->selections.contains(qMakePair(u"sub"_s, 4)));

        bool sawNextPreferences = false;
        for (const LocalHttpServer::Request &request : fixture.server.requests()) {
            if (request.path != "/api/user/audio-track-preferences") continue;
            if (queryValue(request.target, u"videoId"_s) == u"video-2"_s
                && queryValue(request.target, u"episodeId"_s) == u"ep-2"_s) {
                sawNextPreferences = true;
            }
        }
        QVERIFY(sawNextPreferences);
    }

    void countdownNeverStartsWithoutKnownCredits()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 3, u"eng"_s)}));
        fixture.audioPrefs.insert(u"video-1|ep-1"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-1|ep-1"_s, subtitleSelection(1, u"s1-en"_s, u"source"_s));
        fixture.upNext.insert(u"ep-1|video-1"_s, successorData(
            u"ep-1"_s, u"video-1"_s, QJsonValue(QJsonValue::Null),
            viewingRow(u"ep-2"_s, u"video-2"_s, u"Episode 2"_s)));

        fixture.session.setCountdownDurationMs(100);
        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.session.state(), u"ready"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        fixture.backend->emitPosition(110);
        QTest::qWait(150);
        QVERIFY(!fixture.session.countdownVisible());
        fixture.backend->emitEndAt(120, 120);
        QTRY_COMPARE(fixture.engine.state(), u"ended"_s);
        QTest::qWait(250);
        QVERIFY(!fixture.session.countdownVisible());
        QCOMPARE(fixture.session.videoId(), u"video-1"_s);
        QCOMPARE(fixture.deliveryRequests.size(), 1);
    }

    void leavingTheEndAgainStopsTheCountdown()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 3, u"eng"_s)}));
        fixture.audioPrefs.insert(u"video-1|ep-1"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-1|ep-1"_s, subtitleSelection(1, u"s1-en"_s, u"source"_s));
        const QJsonObject next = viewingRow(u"ep-2"_s, u"video-2"_s, u"Episode 2"_s);
        QJsonObject successor = successorData(u"ep-1"_s, u"video-1"_s, 110.0, next);
        successor.insert(u"fileEndSuccessor"_s, next);
        fixture.upNext.insert(u"ep-1|video-1"_s, successor);

        fixture.session.setCountdownDurationMs(60'000);
        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.session.state(), u"ready"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.backend->emitEndAt(120, 120);
        QTRY_COMPARE(fixture.engine.state(), u"ended"_s);
        QTRY_VERIFY(fixture.session.countdownVisible());

        fixture.engine.seek(20);
        QTRY_VERIFY(!fixture.session.countdownVisible());
        fixture.engine.resume();
        fixture.backend->emitPosition(25);
        QTest::qWait(50);
        QVERIFY(!fixture.session.countdownVisible());
        QCOMPARE(fixture.session.videoId(), u"video-1"_s);
    }

    void skipIntroAppearsAndSkipsToItsEnd()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 3, u"eng"_s)}));
        fixture.audioPrefs.insert(u"video-1|ep-1"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-1|ep-1"_s, subtitleSelection(1, u"s1-en"_s, u"source"_s));
        fixture.intros.insert(u"ep-1|video-1"_s, QJsonObject{{u"segments"_s, QJsonArray{
            QJsonObject{{u"episodePublicId"_s, u"ep-1"_s}, {u"type"_s, u"intro"_s},
                        {u"start"_s, 10.0}, {u"end"_s, 40.0}},
        }}});

        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.session.state(), u"ready"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        fixture.backend->emitPosition(5);
        QTest::qWait(50);
        QVERIFY(!fixture.session.skipIntroVisible());
        fixture.backend->emitPosition(12);
        QTRY_VERIFY(fixture.session.skipIntroVisible());
        QVERIFY(fixture.backend->seeks.isEmpty());

        fixture.session.skipIntro();
        QTRY_COMPARE(fixture.engine.position(), 40.0);
        QVERIFY(!fixture.session.skipIntroVisible());
        QCOMPARE(fixture.backend->seeks, QList<double>({40.0}));
    }

    void autoSkipIntroHonoursMemberSetting()
    {
        Fixture fixture;
        fixture.autoSkipIntroSetting = true;
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 3, u"eng"_s)}));
        fixture.audioPrefs.insert(u"video-1|ep-1"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-1|ep-1"_s, subtitleSelection(1, u"s1-en"_s, u"source"_s));
        fixture.intros.insert(u"ep-1|video-1"_s, QJsonObject{{u"segments"_s, QJsonArray{
            QJsonObject{{u"episodePublicId"_s, u"ep-1"_s}, {u"type"_s, u"intro"_s},
                        {u"start"_s, 10.0}, {u"end"_s, 40.0}},
        }}});

        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.session.state(), u"ready"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QTRY_VERIFY(fixture.session.autoSkipIntro());

        fixture.backend->emitPosition(12);
        QTRY_COMPARE(fixture.engine.position(), 40.0);
        QVERIFY(!fixture.session.skipIntroVisible());
        QCOMPARE(fixture.backend->seeks, QList<double>({40.0}));
    }

    void informationLineShowsDynamicRangeDecoderRefreshRateAndDroppedFrames()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 3, u"eng"_s)}));
        fixture.audioPrefs.insert(u"video-1|"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-1|"_s, subtitleSelection(1, u"s1-en"_s, u"source"_s));
        fixture.backend->strings.insert(u"hwdec-current"_s, u"vaapi"_s);
        fixture.backend->doubles.insert(u"frame-drop-count"_s, 3);
        fixture.engine.setRefreshRateRunner([](const QStringList &arguments) {
            CommandResult result;
            result.started = true;
            result.exitCode = 0;
            if (arguments == QStringList{u"-o"_s}) {
                result.standardOutput = u"Output: 1 DP-2\n\tModes: 1:3840x2160@60.00*!  2:3840x2160@23.976\n"_s;
            }
            return result;
        });

        VideoPlaybackRequest request;
        request.videoId = u"video-1"_s;
        request.title = u"Severance"_s;
        request.titleKind = u"movie"_s;
        request.titleId = u"movie-1"_s;
        request.frameRate = 24000.0 / 1001.0;
        fixture.session.open(request);
        QTRY_COMPARE(fixture.session.state(), u"ready"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QTRY_VERIFY(fixture.engine.informationLine().contains(u"23.976 Hz"_s));

        QCOMPARE(fixture.engine.outputRange(), u"HDR"_s);
        const QString line = fixture.engine.informationLine();
        QVERIFY2(line.contains(u"HDR"_s), qPrintable(line));
        QVERIFY2(line.contains(u"decoder vaapi"_s), qPrintable(line));
        QVERIFY2(line.contains(u"23.976 Hz"_s), qPrintable(line));
        QVERIFY2(line.contains(u"3 dropped frames"_s), qPrintable(line));
    }

    void twoMembersFinishEpisodeBothCreditedUpNextAdvancesAndAutoplayKeepsStarter()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 3, u"eng"_s)}));
        fixture.info.insert(u"video-2"_s, information(
            QJsonArray{audioTrack(u"a2-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{subtitleTrack(u"s2-en"_s, 3, u"eng"_s)}));
        fixture.audioPrefs.insert(u"video-1|ep-1"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-1|ep-1"_s, subtitleSelection(1, u"s1-en"_s, u"source"_s));
        fixture.audioPrefs.insert(u"video-2|ep-2"_s, audioSelection(1, u"a2-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-2|ep-2"_s, subtitleSelection(1, u"s2-en"_s, u"source"_s));
        fixture.upNext.insert(u"ep-1|video-1"_s, successorData(
            u"ep-1"_s, u"video-1"_s, 25.0, viewingRow(u"ep-2"_s, u"video-2"_s, u"Episode 2"_s)));

        WatchTogether group(fixture.members);
        QVERIFY(group.start({u"member-a"_s, u"member-b"_s}));
        QCOMPARE(group.starterId(), u"member-a"_s);
        WatchTogetherReporter reporter(&group);
        reporter.setApiResolver([&fixture](const QString &memberId) -> ApiClient * {
            return memberId == u"member-b"_s ? &fixture.apiB : &fixture.api;
        });
        fixture.session.setWatchTogetherReporter(&reporter);
        fixture.session.setCountdownDurationMs(400);
        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.session.state(), u"ready"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        fixture.engine.progressReporter()->pause(30);
        QTRY_VERIFY_WITH_TIMEOUT(
            fixture.activity.size() >= 2, 5000);
        bool sawProgressA = false;
        bool sawProgressB = false;
        for (const ActivityRecord &record : fixture.activity) {
            if (!record.path.endsWith(u"/progress"_s)) continue;
            if (record.memberId == u"member-a"_s) sawProgressA = true;
            if (record.memberId == u"member-b"_s) {
                sawProgressB = true;
                QVERIFY(!record.body.contains(u"sourceGeneration"_s));
                QCOMPARE(record.body.value(u"positionSeconds"_s).toDouble(), 30.0);
            }
        }
        QVERIFY(sawProgressA);
        QVERIFY(sawProgressB);

        fixture.backend->emitPosition(30);
        QTRY_VERIFY(fixture.session.countdownVisible());
        QTRY_VERIFY_WITH_TIMEOUT([&] {
            for (const ActivityRecord &record : fixture.activity) {
                if (record.memberId == u"member-b"_s && record.path.endsWith(u"/credits"_s)) return true;
            }
            return false;
        }(), 5000);
        bool sawCreditsA = false;
        bool sawCreditsB = false;
        for (const ActivityRecord &record : fixture.activity) {
            if (!record.path.endsWith(u"/credits"_s)) continue;
            if (record.memberId == u"member-a"_s) sawCreditsA = true;
            if (record.memberId == u"member-b"_s) {
                sawCreditsB = true;
                QCOMPARE(record.path, u"/api/activity/videos/video-1/credits"_s);
                QCOMPARE(record.body.value(u"episodeId"_s).toString(), u"ep-1"_s);
                QCOMPARE(record.body.value(u"positionSeconds"_s).toDouble(), 30.0);
                QVERIFY(QDateTime::fromString(record.body.value(u"reportedAt"_s).toString(),
                                              Qt::ISODateWithMs).isValid());
            }
        }
        QVERIFY(sawCreditsB);
        QVERIFY(!sawCreditsA);
        QCOMPARE(fixture.upNextByMember.value(u"member-b"_s), u"episode-2"_s);

        fixture.engine.progressReporter()->pause(110);
        QTRY_VERIFY_WITH_TIMEOUT(
            fixture.upNextByMember.contains(u"member-a"_s), 5000);
        QCOMPARE(fixture.upNextByMember.value(u"member-a"_s), u"episode-2"_s);

        QTRY_COMPARE_WITH_TIMEOUT(fixture.session.videoId(), u"video-2"_s, 4000);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.session.state(), u"ready"_s, 4000);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.session.episodeId(), u"ep-2"_s, 4000);
        QCOMPARE(group.starterId(), u"member-a"_s);
        QCOMPARE(group.memberIds(), QStringList({u"member-a"_s, u"member-b"_s}));
        QVERIFY(group.isWatchingTogether());
        int creditsCount = 0;
        for (const ActivityRecord &record : fixture.activity) {
            if (record.path.endsWith(u"/credits"_s) && record.memberId == u"member-b"_s) ++creditsCount;
        }
        QCOMPARE(creditsCount, 1);
    }

    void sidecarChoiceUsesAssetDeliveryAndCarriesToNextEpisode()
    {
        Fixture fixture;
        const QString key1 = testSidecarKey(QChar('1'));
        const QString key2 = testSidecarKey(QChar('2'));
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{sidecarTrack(key1, u"en"_s, u"English"_s), subtitleTrack(u"s3"_s, 3, u"eng"_s)}));
        fixture.info.insert(u"video-2"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{sidecarTrack(key2, u"da"_s, u"Dansk"_s)}));
        fixture.audioPrefs.insert(u"video-1|ep-1"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-1|ep-1"_s, subtitleSelection(1, key1, u"series"_s));
        fixture.audioPrefs.insert(u"video-2|ep-2"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-2|ep-2"_s, subtitleSelection(2, key2, u"series"_s));
        fixture.intros.insert(u"ep-1|video-1"_s, QJsonObject{{u"segments"_s, QJsonArray{}}});
        fixture.upNext.insert(u"ep-1|video-1"_s, successorData(
            u"ep-1"_s, u"video-1"_s, 25.0, viewingRow(u"ep-2"_s, u"video-2"_s, u"Episode 2"_s)));

        fixture.session.setCountdownDurationMs(100);
        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.session.state(), u"ready"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.session.selectedSubtitleKey(), key1);
        QTRY_COMPARE(fixture.backend->addedSubtitlePaths.size(), 1);
        QVERIFY(fixture.backend->addedSubtitleBytes.first().contains((u"video-1|"_s + key1).toUtf8()));
        QCOMPARE(fixture.backend->addedSubtitleTitles.first(), u"English"_s);
        QCOMPARE(fixture.backend->addedSubtitleLanguages.first(), u"en"_s);
        const QString firstPath = fixture.backend->addedSubtitlePaths.first();
        QVERIFY(QFile::exists(firstPath));
        QVERIFY(fixture.subSignRequests.contains(u"video-1|"_s + key1));
        QVERIFY(fixture.subAssetReads.contains(u"video-1|"_s + key1));

        QJsonObject firstDelivery;
        for (const QJsonObject &body : fixture.deliveryRequests) {
            if (body.value(u"id"_s).toString() == u"video-1"_s) firstDelivery = body;
        }
        QCOMPARE(firstDelivery.value(u"selectedSubtitleKey"_s).toString(), key1);
        QVERIFY(!firstDelivery.contains(u"selectedSubtitleRevision"_s));

        fixture.backend->emitPosition(30);
        QTRY_VERIFY(fixture.session.countdownVisible());
        QTRY_COMPARE_WITH_TIMEOUT(fixture.session.videoId(), u"video-2"_s, 4000);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.session.state(), u"ready"_s, 4000);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.engine.state(), u"playing"_s, 4000);
        QCOMPARE(fixture.session.selectedSubtitleKey(), key2);
        QTRY_COMPARE(fixture.backend->addedSubtitlePaths.size(), 2);
        QVERIFY(fixture.backend->addedSubtitleBytes.at(1).contains((u"video-2|"_s + key2).toUtf8()));
        QVERIFY(!QFile::exists(firstPath));
        QVERIFY(fixture.subSignRequests.contains(u"video-2|"_s + key2));

        QJsonObject nextDelivery;
        for (const QJsonObject &body : fixture.deliveryRequests) {
            if (body.value(u"id"_s).toString() == u"video-2"_s) nextDelivery = body;
        }
        QCOMPARE(nextDelivery.value(u"selectedSubtitleKey"_s).toString(), key2);
        QVERIFY(!nextDelivery.contains(u"selectedSubtitleRevision"_s));
    }

    void choosingQualityRenegotiatesAndFallsBackToAutoWhenUnavailable()
    {
        Fixture fixture;
        fixture.sourceQualityAvailable = true;
        const QJsonArray qualities{
            QJsonObject{{u"id"_s, u"source"_s}, {u"label"_s, u"Source (1080p)"_s}, {u"width"_s, 1920}, {u"height"_s, 1080}},
            QJsonObject{{u"id"_s, u"720p"_s}, {u"label"_s, u"720p"_s}, {u"width"_s, 1280}, {u"height"_s, 720}},
            QJsonObject{{u"id"_s, u"1080p"_s}, {u"label"_s, u"1080p"_s}, {u"width"_s, 1920}, {u"height"_s, 1080}},
        };
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 4, u"eng"_s)}, qualities));
        fixture.audioPrefs.insert(u"video-1|ep-1"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-1|ep-1"_s, subtitleSelection(1, QString(), u"source"_s));

        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.session.state(), u"ready"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.session.qualityChoices().size(), 3);
        QCOMPARE(fixture.session.qualityChoices().at(0).toMap().value(u"id"_s).toString(), u"source"_s);
        QCOMPARE(fixture.session.qualityChoices().at(1).toMap().value(u"id"_s).toString(), u"1080p"_s);
        QCOMPARE(fixture.session.qualityChoices().at(2).toMap().value(u"id"_s).toString(), u"720p"_s);
        QCOMPARE(fixture.session.selectedQualityKey(), u"auto"_s);
        QCOMPARE(fixture.session.deliveryKind(), u"original"_s);
        QVERIFY(fixture.session.sourceQualityAvailable());

        QVERIFY(!fixture.session.selectQuality(u"480p"_s));
        QVERIFY(!fixture.session.selectQuality(u"bogus"_s));
        QVERIFY(fixture.session.selectQuality(u"720p"_s));
        QTRY_COMPARE(fixture.session.selectedQualityKey(), u"720p"_s);
        QTRY_COMPARE(fixture.deliveryRequests.last().value(u"qualityTier"_s).toString(), u"720p"_s);
        QTRY_COMPARE(fixture.backend->loads.size(), 2);
        QCOMPARE(fixture.engine.qualityTier(), u"720p"_s);

        fixture.backend->emitPosition(18.0);
        fixture.unavailableQuality = u"1080p"_s;
        QVERIFY(fixture.session.selectQuality(u"1080p"_s));
        QTRY_COMPARE(fixture.session.selectedQualityKey(), u"auto"_s);
        QVERIFY(fixture.session.qualityMessage().contains(u"Auto"_s));
        QTRY_VERIFY(!fixture.deliveryRequests.last().contains(u"qualityTier"_s));
        QTRY_COMPARE(fixture.backend->loads.size(), 3);
        QCOMPARE(fixture.backend->loads.last().start, 18.0);
        QVERIFY(fixture.engine.state() != u"error"_s);

        QVERIFY(fixture.session.selectQuality(u"source"_s));
        QTRY_COMPARE(fixture.session.selectedQualityKey(), u"source"_s);
        QTRY_COMPARE(fixture.deliveryRequests.last().value(u"qualityTier"_s).toString(), u"source"_s);
        QTRY_COMPARE(fixture.backend->loads.size(), 4);
        QVERIFY(fixture.session.selectQuality(u"auto"_s));
        QTRY_COMPARE(fixture.session.selectedQualityKey(), u"auto"_s);
        QTRY_VERIFY(!fixture.deliveryRequests.last().contains(u"qualityTier"_s));
        QTRY_COMPARE(fixture.backend->loads.size(), 5);
    }

    void retryResumesWhereTheTitleFailedWithTheChosenTracks()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true), audioTrack(u"a1-da"_s, 2, u"dan"_s, 2)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 3, u"eng"_s)}));
        VideoPlaybackRequest request;
        request.videoId = u"video-1"_s;
        request.titleId = u"movie-1"_s;
        request.startPosition = 40;
        fixture.backend->setDuration(7200);
        fixture.session.open(request);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QVERIFY(fixture.session.selectAudioTrack(u"a1-da"_s));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.backend->emitPosition(900);
        fixture.deliveryFails = true;
        emit fixture.backend->endFile(u"error"_s);
        QTRY_COMPARE(fixture.engine.state(), u"error"_s);

        fixture.deliveryFails = false;
        QVERIFY(fixture.session.retry());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.backend->loads.last().start, 900.0);
        QCOMPARE(fixture.session.selectedAudioKey(), u"a1-da"_s);
        QCOMPARE(fixture.deliveryRequests.last().value(u"audioStreamIndex"_s).toInt(), 2);
    }

    void retryAfterAutoplayOpensTheEpisodeOnScreen()
    {
        Fixture fixture;
        for (const QString &video : {u"video-1"_s, u"video-2"_s}) {
            fixture.info.insert(video, information(
                QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)}, QJsonArray{}));
        }
        fixture.upNext.insert(u"ep-1|video-1"_s, successorData(
            u"ep-1"_s, u"video-1"_s, 25.0, viewingRow(u"ep-2"_s, u"video-2"_s, u"Episode 2"_s)));
        fixture.session.setCountdownDurationMs(100);
        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.backend->emitPosition(30);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.session.videoId(), u"video-2"_s, 4000);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.engine.state(), u"playing"_s, 4000);
        fixture.backend->emitPosition(12);
        fixture.deliveryFails = true;
        emit fixture.backend->endFile(u"error"_s);
        QTRY_COMPARE(fixture.engine.state(), u"error"_s);

        fixture.deliveryFails = false;
        QVERIFY(fixture.session.retry());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.session.videoId(), u"video-2"_s);
        QCOMPARE(fixture.deliveryRequests.last().value(u"id"_s).toString(), u"video-2"_s);
        QCOMPARE(fixture.backend->loads.last().start, 12.0);
    }

    void aTitleWithoutItsSubtitleOrASavedChoicePlaysOnWithANotice()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 3, u"eng"_s)}));
        fixture.onPutSubtitle = [](const LocalHttpServer::Request &, const QJsonObject &) {
            return jsonResponse(500, QJsonObject{{u"error"_s, QJsonObject{{u"message"_s, u"Not saved."_s}}}});
        };
        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QVERIFY(fixture.session.notice().isEmpty());

        QVERIFY(fixture.session.selectSubtitleTrack(u"s1-en"_s));
        QTRY_VERIFY(!fixture.session.notice().isEmpty());
        QCOMPARE(fixture.session.state(), u"ready"_s);
        QVERIFY(fixture.session.errorMessage().isEmpty());
        QCOMPARE(fixture.session.selectedSubtitleKey(), u"s1-en"_s);
        fixture.session.dismissNotice();
        QVERIFY(fixture.session.notice().isEmpty());

        emit fixture.engine.subtitleFailed(u"The selected subtitle could not be loaded."_s);
        QCOMPARE(fixture.session.notice(), u"The selected subtitle could not be loaded."_s);
        QCOMPARE(fixture.session.selectedSubtitleKey(), u"off"_s);
        QCOMPARE(fixture.engine.state(), u"playing"_s);
    }

    void aDiscTitlePlaysTheTracksItsMenuChoseAndFollowsAJump()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a-en"_s, 4, u"eng"_s, 6, true), audioTrack(u"a-da"_s, 7, u"dan"_s, 2)},
            QJsonArray{subtitleTrack(u"s-en"_s, 9, u"eng"_s), subtitleTrack(u"s-da"_s, 11, u"dan"_s)}));
        VideoPlaybackRequest request;
        request.videoId = u"video-1"_s;
        request.titleId = u"movie-1"_s;
        request.discTitle = true;
        request.discTracks = DiscTrackSelection{1, u"da"_s, 1, u"da"_s};
        fixture.session.open(request);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.session.selectedAudioKey(), u"a-da"_s);
        QCOMPARE(fixture.session.selectedSubtitleKey(), u"s-da"_s);
        QCOMPARE(fixture.deliveryRequests.last().value(u"audioStreamIndex"_s).toInt(), 7);

        VideoPlaybackRequest other = request;
        other.videoId = u"video-other"_s;
        QVERIFY(!fixture.session.jumpWithinDiscTitle(other));

        VideoPlaybackRequest jump = request;
        jump.startPosition = 61.5;
        jump.discTracks = DiscTrackSelection{1, u"da"_s, std::nullopt, {}};
        const qsizetype deliveries = fixture.deliveryRequests.size();
        QVERIFY(fixture.session.jumpWithinDiscTitle(jump));
        QCOMPARE(fixture.backend->seeks.last(), 61.5);
        QCOMPARE(fixture.session.selectedAudioKey(), u"a-da"_s);
        QCOMPARE(fixture.session.selectedSubtitleKey(), u"off"_s);
        QCOMPARE(fixture.deliveryRequests.size(), deliveries);
    }

    void aDiscStreamMatchesByPlaceThenByLanguage()
    {
        VideoPlaybackInformation info;
        const auto track = [](const QString &key, const QString &language) {
            AudioTrackOption option;
            option.key = key;
            option.language = language;
            return option;
        };
        info.audioTracks = {track(u"en"_s, u"eng"_s), track(u"fr"_s, u"fre"_s), track(u"fr-2"_s, u"fra"_s)};
        QCOMPARE(discAudioTrack(info, 1, u"fr"_s)->key, u"fr"_s);
        QCOMPARE(discAudioTrack(info, 2, QString())->key, u"fr-2"_s);
        // The list skips the disc's undeclared second stream, so its third is the second track.
        QCOMPARE(discAudioTrack(info, 3, u"fr"_s)->key, u"fr-2"_s);
        QCOMPARE(discAudioTrack(info, 0, u"fr"_s)->key, u"fr"_s);
        QVERIFY(!discAudioTrack(info, 5, QString()).has_value());
    }

    void selectingSidecarTrackSavesSeriesChoiceAndReplacesAsset()
    {
        Fixture fixture;
        const QString key1 = testSidecarKey(QChar('3'));
        const QString key2 = testSidecarKey(QChar('4'));
        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{sidecarTrack(key1, u"en"_s, u"English"_s), sidecarTrack(key2, u"da"_s, u"Dansk"_s)}));
        fixture.audioPrefs.insert(u"video-1|ep-1"_s, audioSelection(1, u"a1-en"_s, u"source"_s));
        fixture.subtitlePrefs.insert(u"video-1|ep-1"_s, subtitleSelection(1, key1, u"series"_s));

        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.session.state(), u"ready"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QTRY_COMPARE(fixture.backend->addedSubtitlePaths.size(), 1);
        const QString firstPath = fixture.backend->addedSubtitlePaths.first();

        QVERIFY(fixture.session.selectSubtitleTrack(key2));
        QTRY_COMPARE(fixture.subtitlePutBodies.size(), 1);
        QCOMPARE(fixture.subtitlePutBodies.first().value(u"trackKey"_s).toString(), key2);
        QCOMPARE(fixture.subtitlePutBodies.first().value(u"expectedVersion"_s).toInt(), 1);
        QTRY_COMPARE(fixture.backend->addedSubtitlePaths.size(), 2);
        QVERIFY(!QFile::exists(firstPath));
        QVERIFY(fixture.backend->addedSubtitleBytes.last().contains((u"video-1|"_s + key2).toUtf8()));
        QCOMPARE(fixture.backend->addedSubtitleTitles.last(), u"Dansk"_s);
        QCOMPARE(fixture.backend->addedSubtitleLanguages.last(), u"da"_s);
        QCOMPARE(fixture.engine.delivery().selectedSubtitleKey, key2);
        QCOMPARE(fixture.session.selectedSubtitleKey(), key2);
    }

    void chaptersAndTheTimelinePreviewFollowThePlaybackInformation()
    {
        Fixture fixture;
        QJsonObject title = information(QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)}, QJsonArray{});
        title.insert(u"chapters"_s, QJsonArray{
            QJsonObject{{u"start"_s, 0}, {u"end"_s, 60}, {u"title"_s, u"Opening"_s}},
            QJsonObject{{u"start"_s, 60}, {u"end"_s, 120}, {u"title"_s, u"Contact"_s}},
        });
        title.insert(u"preview"_s, QJsonObject{
            {u"state"_s, u"ready"_s}, {u"url"_s, u"/api/videos/video-1/timeline-preview"_s},
            {u"interval"_s, 10}, {u"width"_s, 160}, {u"height"_s, 90}, {u"columns"_s, 10}, {u"count"_s, 12},
        });
        fixture.info.insert(u"video-1"_s, title);
        VideoPlaybackRequest request = episodeRequest();
        request.party = u"party-1"_s;

        fixture.session.open(request);
        QCOMPARE(fixture.session.informationState(), u"loading"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.session.informationState(), u"ready"_s);
        QCOMPARE(fixture.session.chapters().size(), 2);
        const QVariantMap chapter = fixture.session.chapters().at(1).toMap();
        QCOMPARE(chapter.value(u"start"_s).toDouble(), 60.0);
        QCOMPARE(chapter.value(u"end"_s).toDouble(), 120.0);
        QCOMPARE(chapter.value(u"title"_s).toString(), u"Contact"_s);
        const QVariantMap preview = fixture.session.timelinePreview();
        QCOMPARE(preview.value(u"path"_s).toString(), u"/api/videos/video-1/timeline-preview?party=party-1"_s);
        QCOMPARE(preview.value(u"interval"_s).toDouble(), 10.0);
        QCOMPARE(preview.value(u"count"_s).toInt(), 12);

        fixture.info.insert(u"video-2"_s, information(QJsonArray{}, QJsonArray{}));
        fixture.session.open(episodeRequest(u"ep-2"_s, u"video-2"_s, u"Episode 2"_s));
        QVERIFY(fixture.session.chapters().isEmpty());
        QVERIFY(fixture.session.timelinePreview().isEmpty());
    }

    void informationThatFailedToLoadCanBeAskedForAgain()
    {
        Fixture fixture;
        fixture.subtitlePrefs.insert(u"video-1|ep-1"_s, subtitleSelection(1, u"s1-en"_s, u"series"_s));
        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.session.informationState(), u"failed"_s);
        QVERIFY(fixture.session.audioTracks().isEmpty());

        fixture.info.insert(u"video-1"_s, information(
            QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)},
            QJsonArray{subtitleTrack(u"s1-en"_s, 4, u"eng"_s)}));
        fixture.session.reloadInformation();
        QCOMPARE(fixture.session.informationState(), u"loading"_s);
        QTRY_COMPARE(fixture.session.informationState(), u"ready"_s);
        QCOMPARE(fixture.session.audioTracks().size(), 1);
        // The tracks the title would have opened with now play.
        QCOMPARE(fixture.session.selectedAudioKey(), u"a1-en"_s);
        QCOMPARE(fixture.session.selectedSubtitleKey(), u"s1-en"_s);
        QCOMPARE(fixture.backend->selections.last(), qMakePair(u"sub"_s, 4));
        QCOMPARE(fixture.backend->loads.size(), 1);
        QVERIFY(fixture.subtitlePutBodies.isEmpty());
    }

    void aResumedTitleSaysWhereAndCanStartOver()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(QJsonArray{}, QJsonArray{}));
        VideoPlaybackRequest request = episodeRequest();
        fixture.session.open(request);
        QCOMPARE(fixture.session.resumedAt(), 0.0);
        request.startPosition = 42;
        fixture.session.open(request);
        QCOMPARE(fixture.session.resumedAt(), 42.0);
        QCOMPARE(fixture.engine.waiting().value(u"cause"_s).toString(), u"start"_s);
        QCOMPARE(fixture.engine.waiting().value(u"target"_s).toDouble(), 42.0);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        fixture.session.dismissResumeNotice();
        QCOMPARE(fixture.session.resumedAt(), 0.0);
        QVERIFY(fixture.session.retry());
        QCOMPARE(fixture.session.resumedAt(), 0.0);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.backend->loads.last().start, 42.0);

        fixture.session.open(request);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.session.startOver();
        QCOMPARE(fixture.backend->seeks.last(), 0.0);
        QCOMPARE(fixture.session.resumedAt(), 0.0);
    }

    void aDownloadedFileListsItsOwnTracksAndAsksTheServerNothing()
    {
        Fixture fixture;
        fixture.session.setApiClient(nullptr);
        fixture.engine.setApiClient(nullptr);
        fixture.backend->values.insert(u"chapter-list"_s, QVariantList{
            QVariantMap{{u"time"_s, 0.0}, {u"title"_s, u"Opening"_s}},
            QVariantMap{{u"time"_s, 90.0}, {u"title"_s, QString()}},
        });
        VideoPlaybackRequest request = episodeRequest();
        request.localFile = u"/home/member/Videos/Baander/Episode 1.mkv"_s;
        request.downloadId = u"dl_episode"_s;
        fixture.session.open(request);
        QCOMPARE(fixture.session.state(), u"ready"_s);
        QCOMPARE(fixture.session.errorMessage(), QString());
        QVERIFY(fixture.session.playsLocalFile());
        QCOMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.backend->loads.last().url, request.localFile);
        QCOMPARE(fixture.session.informationState(), u"loading"_s);
        QVERIFY(fixture.session.qualityChoices().isEmpty());

        const auto track = [](int index, const QString &type, const QVariantMap &raw) {
            QVariantMap mpv = raw;
            mpv.insert(u"id"_s, index);
            mpv.insert(u"type"_s, type);
            mpv.insert(u"ff-index"_s, index);
            return mpv;
        };
        emit fixture.backend->tracksChanged(normalizeTrackList({
            track(0, u"video"_s, {{u"codec"_s, u"h264"_s}, {u"selected"_s, true}}),
            track(1, u"audio"_s, {{u"codec"_s, u"eac3"_s}, {u"lang"_s, u"eng"_s}, {u"demux-channel-count"_s, 6}}),
            track(2, u"audio"_s, {{u"codec"_s, u"aac"_s}, {u"lang"_s, u"dan"_s}, {u"demux-channel-count"_s, 2},
                                  {u"default"_s, true}, {u"selected"_s, true}}),
            track(3, u"sub"_s, {{u"codec"_s, u"subrip"_s}, {u"lang"_s, u"dan"_s}, {u"hearing-impaired"_s, true}}),
            track(4, u"sub"_s, {{u"codec"_s, u"hdmv_pgs_subtitle"_s}, {u"title"_s, u"Signs"_s}, {u"forced"_s, true}}),
            track(0, u"sub"_s, {{u"codec"_s, u"subrip"_s}, {u"external"_s, true}}),
        }));
        QCOMPARE(fixture.session.informationState(), u"ready"_s);
        const auto labels = [](const QVariantList &tracks) {
            QStringList names;
            for (const QVariant &entry : tracks) names.append(entry.toMap().value(u"label"_s).toString());
            return names;
        };
        QCOMPARE(labels(fixture.session.audioTracks()), (QStringList{u"ENG · EAC3 · 6 ch"_s, u"DAN · AAC · 2 ch"_s}));
        QCOMPARE(fixture.session.selectedAudioKey(), u"2"_s);
        QCOMPARE(labels(fixture.session.subtitleTracks()), (QStringList{u"DAN · SDH"_s, u"Signs · Forced"_s}));
        QVERIFY(fixture.session.subtitleTracks().at(0).toMap().value(u"isText"_s).toBool());
        QVERIFY(!fixture.session.subtitleTracks().at(1).toMap().value(u"isText"_s).toBool());
        QCOMPARE(fixture.session.selectedSubtitleKey(), u"off"_s);
        QCOMPARE(fixture.session.chapters(), (QVariantList{
            QVariantMap{{u"start"_s, 0.0}, {u"end"_s, 90.0}, {u"title"_s, u"Opening"_s}},
            QVariantMap{{u"start"_s, 90.0}, {u"end"_s, 120.0}, {u"title"_s, QString()}},
        }));

        QVERIFY(fixture.session.selectAudioTrack(u"1"_s));
        QVERIFY(fixture.session.selectSubtitleTrack(u"3"_s));
        QCOMPARE(fixture.backend->selections.last(), qMakePair(u"sub"_s, 3));
        fixture.backend->emitPosition(40);
        emit fixture.backend->endFile(u"error"_s);
        QCOMPARE(fixture.engine.state(), u"error"_s);
        fixture.backend->selections.clear();
        QVERIFY(fixture.session.retry());
        QCOMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.backend->loads.last().start, 40.0);
        QCOMPARE(fixture.session.selectedAudioKey(), u"1"_s);
        QCOMPARE(fixture.session.selectedSubtitleKey(), u"3"_s);
        QCOMPARE(fixture.backend->selections,
                 (QList<QPair<QString, int>>{{u"audio"_s, 1}, {u"sub"_s, 3}}));

        QTest::qWait(50);
        QVERIFY(fixture.server.requests().isEmpty());

        // A title from the server afterwards is an ordinary one again.
        fixture.session.setApiClient(&fixture.api);
        fixture.engine.setApiClient(&fixture.api);
        fixture.info.insert(u"video-1"_s, information(QJsonArray{audioTrack(u"a1-en"_s, 1, u"eng"_s, 6, true)}, QJsonArray{}));
        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QVERIFY(!fixture.session.playsLocalFile());
        QCOMPARE(fixture.session.selectedAudioKey(), u"a1-en"_s);
        emit fixture.backend->tracksChanged({});
        QCOMPARE(fixture.session.audioTracks().size(), 1);
    }

    void trackTimingLastsForTheTitleOnly()
    {
        Fixture fixture;
        fixture.info.insert(u"video-1"_s, information(QJsonArray{}, QJsonArray{}));
        fixture.info.insert(u"video-2"_s, information(QJsonArray{}, QJsonArray{}));
        QJsonObject next = viewingRow(u"ep-2"_s, u"video-2"_s, u"Episode 2"_s);
        next.insert(u"positionSeconds"_s, 15);
        fixture.upNext.insert(u"ep-1|video-1"_s, successorData(u"ep-1"_s, u"video-1"_s, 100.0, next));
        fixture.session.setCountdownDurationMs(0);
        fixture.session.open(episodeRequest());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.session.setSubtitleOffset(300);
        fixture.session.setAudioOffset(-200);
        QCOMPARE(fixture.engine.subtitleOffsetMs(), 300);
        QCOMPARE(fixture.engine.audioOffsetMs(), -200);

        QVERIFY(fixture.session.retry());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.subtitleOffsetMs(), 300);
        QCOMPARE(fixture.backend->properties.value(u"audio-delay"_s), u"-0.200"_s);

        fixture.backend->emitPosition(105);
        QTRY_COMPARE(fixture.session.videoId(), u"video-2"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.subtitleOffsetMs(), 0);
        QCOMPARE(fixture.engine.audioOffsetMs(), 0);
        QCOMPARE(fixture.backend->loads.last().start, 15.0);
        // The viewer watched straight on, so there is nothing to announce or start over.
        QCOMPARE(fixture.session.resumedAt(), 0.0);
    }
};

QTEST_GUILESS_MAIN(PlayerSessionTest)
#include "tst_player_session.moc"
