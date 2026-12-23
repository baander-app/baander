#include "preview_account.h"
#include "preview_origin.h"

#include "app/app_controller.h"
#include "desktop/desktop_client.h"
#include "desktop/desktop_downloads.h"
#include "desktop/desktop_live.h"

#include <QBuffer>
#include <QCryptographicHash>
#include <QFile>
#include <QImage>
#include <QJsonArray>
#include <QSignalSpy>
#include <QTest>
#include <QUuid>

using namespace Qt::StringLiterals;
using namespace baander;
using namespace baander::desktop;
using namespace desktop_test;
using preview_test::Installation;
using preview_test::kTimeoutMs;
using preview_test::openPreview;

namespace {

const QString kFilm = u"Qt Check Film"_s;

bool announced(const QSignalSpy &changed, const QString &family)
{
    return std::any_of(changed.cbegin(), changed.cend(), [&](const QList<QVariant> &arguments) {
        return arguments.first().toStringList().contains(family);
    });
}

} // namespace

/**
 * The desktop client against an isolated preview server: two installations of one member, live
 * updates, an administrator's edits, playback through mpv, a download and a logout.
 */
class PreviewDesktopTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase()
    {
        openPreview(origin_);
        if (origin_.isEmpty()) return;
        first_ = std::make_unique<Installation>(origin_);
        second_ = std::make_unique<Installation>(origin_);
        QVERIFY2(first_->signIn(), qPrintable(first_->auth->errorMessage()));
        QVERIFY2(second_->signIn(), qPrintable(second_->auth->errorMessage()));

        for (const QJsonValue &value : first_->data(u"/api/movies/"_s).toArray()) {
            if (value.toObject().value(u"title"_s).toString() == kFilm) {
                film_ = first_->data(u"/api/movies/"_s + value.toObject().value(u"publicId"_s).toString()).toObject();
            }
        }
    }

    void cleanupTestCase()
    {
        first_.reset();
        second_.reset();
    }

    void aLogoutEndsTheSessionOnTheServerToo()
    {
        Installation leaving(origin_);
        QVERIFY2(leaving.signIn(), qPrintable(leaving.auth->errorMessage()));
        core::ApiClient copy;
        copy.setBaseUrl(origin_);
        copy.setDpopKey(leaving.auth->apiClient()->dpopKey());
        core::TokenPair tokens = leaving.auth->apiClient()->tokens();
        tokens.refreshToken.clear();
        copy.setTokens(tokens);
        const auto statusOfCopy = [&copy] {
            std::optional<int> status;
            core::ApiRequest request;
            request.method = "GET";
            request.path = u"/api/auth/me"_s;
            copy.send(request, [&status](const core::ApiResponse &response) { status = response.status; });
            waitUntil([&] { return status.has_value(); }, kTimeoutMs);
            return status.value_or(0);
        };
        QCOMPARE(statusOfCopy(), 200);

        leaving.auth->logout();
        QVERIFY(!leaving.auth->isAuthenticated());
        QTRY_COMPARE_WITH_TIMEOUT(leaving.fileKeyCount(), 0, kTimeoutMs);
        QCOMPARE(statusOfCopy(), 401);
    }

    void aPlaylistChangedElsewhereIsAnnounced()
    {
        DesktopLive live(first_->auth.get());
        QSignalSpy changed(&live, &DesktopLive::changed);
        QTRY_COMPARE_WITH_TIMEOUT(live.state(), u"current"_s, kTimeoutMs);
        QVERIFY(live.families().contains(u"playlists"_s));

        changed.clear();
        const core::ApiResponse created = second_->request("POST", u"/api/playlists/"_s, {{u"name"_s, u"Qt check"_s}});
        QVERIFY2(created.ok, created.body.constData());
        const QString path = u"/api/playlists/"_s + created.json.object().value(u"publicId"_s).toString();
        QTRY_VERIFY_WITH_TIMEOUT(announced(changed, u"playlists"_s), kTimeoutMs);

        changed.clear();
        const core::ApiResponse renamed = second_->request("PATCH", path, {{u"name"_s, u"Qt check renamed"_s}});
        QVERIFY2(renamed.ok, qPrintable(path + u": "_s + QString::fromUtf8(renamed.body)));
        QTRY_VERIFY_WITH_TIMEOUT(announced(changed, u"playlists"_s), kTimeoutMs);
        QCOMPARE(first_->data(path).toObject().value(u"name"_s).toString(), u"Qt check renamed"_s);
        QVERIFY(second_->request("DELETE", path).ok);
    }

    void anAdministratorsEditsReachAMember()
    {
        Installation administrator(origin_);
        QVERIFY2(administrator.signIn(u"admin"_s), qPrintable(administrator.auth->errorMessage()));
        DesktopLive live(first_->auth.get());
        QSignalSpy changed(&live, &DesktopLive::changed);
        QTRY_COMPARE_WITH_TIMEOUT(live.state(), u"current"_s, kTimeoutMs);

        const QJsonArray songs = administrator.data(u"/api/songs/?limit=1"_s).toArray();
        if (songs.isEmpty()) QSKIP("The preview has no songs.");
        const QString song = u"/api/songs/"_s + songs.first().toObject().value(u"publicId"_s).toString();
        const QString title = administrator.data(song).toObject().value(u"title"_s).toString();
        const auto restore = qScopeGuard([&] {
            administrator.request("PATCH", song, {{u"title"_s, title}, {u"lockedFields"_s, QJsonArray()}});
        });
        changed.clear();
        const core::ApiResponse edited = administrator.request(
            "PATCH", song, {{u"title"_s, title + u" (Qt check)"_s}, {u"lockedFields"_s, QJsonArray{u"title"_s}}});
        QVERIFY2(edited.ok, edited.body.constData());
        QCOMPARE(edited.json.object().value(u"data"_s).toObject().value(u"lockedFields"_s).toArray(), QJsonArray{u"title"_s});
        QTRY_VERIFY_WITH_TIMEOUT(announced(changed, u"catalog"_s), kTimeoutMs);
        QCOMPARE(first_->data(song).toObject().value(u"title"_s).toString(), title + u" (Qt check)"_s);

        QString album;
        for (const QJsonValue &value : administrator.data(u"/api/albums/?limit=50"_s).toArray()) {
            if (value.toObject().value(u"coverImage"_s).isNull()) album = value.toObject().value(u"publicId"_s).toString();
        }
        if (album.isEmpty()) QSKIP("Every album of the preview has a cover.");
        const QString cover = u"/api/albums/"_s + album + u"/cover"_s;
        const QString image = administrator.directory.filePath(u"cover.png"_s);
        QImage picture(320, 320, QImage::Format_RGB32);
        picture.fill(Qt::darkCyan);
        QVERIFY(picture.save(image));
        const auto uncover = qScopeGuard([&] { administrator.request("DELETE", cover); });
        QFile file(image);
        QVERIFY(file.open(QIODevice::ReadOnly));
        DesktopLive administratorLive(administrator.auth.get());
        DesktopDownloads administratorDownloads(administrator.auth.get());
        const DesktopClient names(administrator.auth.get(), &administratorLive, &administratorDownloads, nullptr);
        std::optional<client::NamedOutcome> uploaded;
        const client::Connection upload = names.registry().call(
            "albums.setCover",
            {.parameters = client::Json::object({{"publicId", album.toStdString()}}), .body = file.readAll().toStdString(), .bodyType = "image/png"},
            [&uploaded](client::NamedOutcome outcome) { uploaded = std::move(outcome); });
        QTRY_VERIFY_WITH_TIMEOUT(uploaded.has_value(), kTimeoutMs);
        QVERIFY2(uploaded->has_value(), uploaded->has_value() ? "" : uploaded->error().message.c_str());
        QVERIFY(first_->data(u"/api/albums/"_s + album).toObject().value(u"coverImage"_s).isObject());
    }

    void theFilmPlaysAndLeavingItReportsThePosition()
    {
        if (film_.isEmpty()) QSKIP("The preview has no film named Qt Check Film; see ui/qt/README.md.");
        const QString movieId = film_.value(u"publicId"_s).toString();
        const QString videoId = film_.value(u"defaultVideoPublicId"_s).toString();
        app::AppController controller(appOptions(*first_));
        controller.videoEngine().setMpvOptionOverrides({{u"vo"_s, u"null"_s}, {u"ao"_s, u"null"_s}});
        controller.setDesktopSession(first_->auth->apiClient(), u"preview"_s);
        controller.setDesktopMode(true);

        const auto forgetPosition = qScopeGuard([&] {
            first_->request("PUT", u"/api/activity/watched/movie/"_s + movieId, {{u"watched"_s, false}});
        });
        controller.playViewingItem({{u"titleKind"_s, u"movie"_s}, {u"titleId"_s, movieId}, {u"videoId"_s, videoId},
                                    {u"title"_s, kFilm}, {u"positionSeconds"_s, 0.0}});
        QTRY_VERIFY2_WITH_TIMEOUT(controller.videoEngine().position() > 0.5, qPrintable(controller.videoError()), 60'000);
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoSession().chapters().size(), 2, kTimeoutMs);
        QCOMPARE(controller.videoSession().audioTracks().size(), 2);

        controller.videoEngine().seek(40);
        QTRY_VERIFY_WITH_TIMEOUT(controller.videoEngine().position() > 41 && controller.videoEngine().waiting().isEmpty(), 60'000);
        const double left = controller.videoEngine().position();
        controller.requestLeavePlayer();
        QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().progressReporter()->pendingCount(), 0, kTimeoutMs);

        double saved = -1;
        for (const QJsonValue &value : first_->data(u"/api/user/continue-watching?kind=movie"_s).toObject().value(u"items"_s).toArray()) {
            if (value.toObject().value(u"titleId"_s).toString() == movieId) {
                saved = value.toObject().value(u"positionSeconds"_s).toDouble();
            }
        }
        QVERIFY2(std::abs(saved - left) < 2, qPrintable(u"left at %1, saved %2"_s.arg(left).arg(saved)));
    }

    void aSongPlaysAndIsRecorded()
    {
        const QJsonArray songs = first_->data(u"/api/songs/?limit=5"_s).toArray();
        if (songs.isEmpty()) QSKIP("The preview has no songs.");
        const QJsonObject song = songs.first().toObject();
        const QString songId = song.value(u"publicId"_s).toString();
        app::AppController controller(appOptions(*first_));
        controller.musicEngine().setMpvOptionOverrides({{u"ao"_s, u"null"_s}});
        controller.setDesktopSession(first_->auth->apiClient(), u"preview"_s);
        controller.setDesktopMode(true);

        QVERIFY(controller.playbackQueue().startPlaylist(
            u"check"_s, u"Check"_s,
            {QVariantMap{{u"kind"_s, u"song"_s}, {u"publicId"_s, songId}, {u"title"_s, song.value(u"title"_s).toString()},
                         {u"length"_s, song.value(u"length"_s).toDouble()}}}, 0));
        QTRY_VERIFY2_WITH_TIMEOUT(controller.musicEngine().position() > 1,
                                  qPrintable(controller.musicEngine().errorMessage()), 60'000);
        QCOMPARE(controller.musicEngine().currentTrack().value(u"publicId"_s).toString(), songId);
        QTRY_VERIFY_WITH_TIMEOUT(QJsonDocument(first_->data(u"/api/activity/history?limit=5"_s).toArray()).toJson().contains(songId.toUtf8()),
                                 kTimeoutMs);
    }

    void aSongMovesToAnotherDeviceAndBack()
    {
        const QJsonArray songs = first_->data(u"/api/songs/?limit=3"_s).toArray();
        if (songs.size() < 2) QSKIP("The preview has fewer than two songs.");
        QVariantList tracks;
        for (const QJsonValue &value : songs) {
            const QJsonObject song = value.toObject();
            tracks.append(QVariantMap{{u"kind"_s, u"song"_s}, {u"publicId"_s, song.value(u"publicId"_s).toString()},
                                      {u"title"_s, song.value(u"title"_s).toString()},
                                      {u"length"_s, song.value(u"length"_s).toDouble()}});
        }
        Player here(*first_);
        Player there(*second_);
        core::PlaybackSessionClient &session = here.controller->playbackSession();
        core::PlaybackSessionClient &other = there.controller->playbackSession();
        QTRY_VERIFY_WITH_TIMEOUT(session.isConnected() && other.isConnected(), kTimeoutMs);
        // A client that was cut off keeps the session until the server misses it, and after that as a hold to end.
        QTRY_VERIFY_WITH_TIMEOUT(!session.isRemote() || session.isUnconfirmed(), 90'000);
        if (session.isUnconfirmed()) session.playHereAnyway();
        QTRY_VERIFY2_WITH_TIMEOUT(!session.isUnconfirmed(), qPrintable(session.message()), kTimeoutMs);
        const auto named = [](const core::PlaybackSessionClient &client, auto matches) {
            for (const QVariant &value : client.destinations()) {
                if (matches(value.toMap())) return value.toMap().value(u"incarnationId"_s).toString();
            }
            return QString();
        };
        // The devices of a run that ended just now are still listed.
        const auto otherId = [&] {
            const QString own = named(other, [](const QVariantMap &device) { return device.value(u"local"_s).toBool(); });
            return named(session, [&own](const QVariantMap &device) { return device.value(u"incarnationId"_s) == own; });
        };
        QTRY_VERIFY_WITH_TIMEOUT(!otherId().isEmpty(), kTimeoutMs);

        QVERIFY(here.controller->playbackQueue().startPlaylist(u"check"_s, u"Check"_s, tracks, 0));
        QTRY_VERIFY2_WITH_TIMEOUT(here.music().position() > 2,
                                  qPrintable(here.music().errorMessage() + session.message()), 60'000);
        QTRY_VERIFY_WITH_TIMEOUT(other.isRemote() && other.isPlaying(), kTimeoutMs);
        QTRY_COMPARE_WITH_TIMEOUT(there.controller->playbackQueue().queue().size(), tracks.size(), kTimeoutMs);

        const double left = here.music().position();
        session.transferTo(otherId());
        QTRY_VERIFY2_WITH_TIMEOUT(session.isRemote() && !session.isBusy(), qPrintable(session.message()), 60'000);
        QTRY_COMPARE_WITH_TIMEOUT(there.music().state(), u"playing"_s, 60'000);
        QTRY_VERIFY_WITH_TIMEOUT(here.music().state() != u"playing"_s, kTimeoutMs);
        QVERIFY2(there.music().position() >= left - 1, qPrintable(u"left at %1, went on at %2"_s.arg(left).arg(there.music().position())));

        // The controls here reach the device that plays.
        here.music().next();
        QTRY_COMPARE_WITH_TIMEOUT(there.music().currentIndex(), 1, kTimeoutMs);
        QTRY_VERIFY_WITH_TIMEOUT(session.isPlaying(), kTimeoutMs);
        here.music().togglePause();
        QTRY_COMPARE_WITH_TIMEOUT(there.music().state(), u"paused"_s, kTimeoutMs);
        QTRY_VERIFY_WITH_TIMEOUT(!session.isPlaying() && !session.isBusy(), kTimeoutMs);
        QCOMPARE(here.controller->playbackQueue().currentIndex(), 1);

        session.playHere();
        QTRY_VERIFY2_WITH_TIMEOUT(!session.isRemote() && !session.isBusy(), qPrintable(session.message()), 60'000);
        QTRY_COMPARE_WITH_TIMEOUT(here.music().state(), u"paused"_s, 60'000);
        QCOMPARE(here.music().currentIndex(), 1);
        here.music().stop();
    }

    void aPartyPlaysWhereItsHostIs()
    {
        const QJsonArray songs = first_->data(u"/api/songs/?limit=1"_s).toArray();
        if (songs.isEmpty()) QSKIP("The preview has no songs.");
        Installation administrator(origin_);
        QVERIFY2(administrator.signIn(u"admin"_s), qPrintable(administrator.auth->errorMessage()));
        // A run that was cut off leaves its party behind.
        for (const QJsonValue &left : administrator.data(u"/api/party/sessions/"_s).toArray()) {
            administrator.request("DELETE", u"/api/party/sessions/"_s + left.toObject().value(u"publicId"_s).toString());
        }
        const core::ApiResponse created = administrator.request("POST", u"/api/party/sessions/"_s, {
            {u"kind"_s, u"jam"_s},
            {u"item"_s, QJsonObject{{u"type"_s, u"song"_s}, {u"id"_s, songs.first().toObject().value(u"publicId"_s)}}},
        });
        QVERIFY2(created.ok, created.body.constData());
        const QString id = created.json.object().value(u"data"_s).toObject().value(u"publicId"_s).toString();
        const QString path = u"/api/party/sessions/"_s + id;
        const auto end = qScopeGuard([&] { administrator.request("DELETE", path); });
        const core::ApiResponse invited = administrator.request("PUT", path + u"/invitations/"_s + first_->auth->publicId());
        QVERIFY2(invited.ok, invited.body.constData());
        const core::ApiResponse joined = first_->request("POST", path + u"/join"_s);
        QVERIFY2(joined.ok, joined.body.constData());

        using Mode = playback::PartyPlayback::Mode;
        Player host(administrator);
        Player member(*first_);
        playback::PartyPlayback &hosting = host.controller->party();
        playback::PartyPlayback &following = member.controller->party();
        QTRY_VERIFY_WITH_TIMEOUT(hosting.isConnected() && following.isConnected(), kTimeoutMs);
        hosting.enter(id);
        following.enter(id);
        QTRY_COMPARE_WITH_TIMEOUT(hosting.mode(), Mode::Following, kTimeoutMs);
        QTRY_COMPARE_WITH_TIMEOUT(following.mode(), Mode::Following, kTimeoutMs);
        QVERIFY(hosting.hasControl());
        QVERIFY(!following.hasControl());

        const core::ApiResponse started = administrator.request("POST", path + u"/commands"_s, {
            {u"requestId"_s, QUuid::createUuid().toString(QUuid::WithoutBraces)}, {u"action"_s, u"start"_s}});
        QVERIFY2(started.ok, started.body.constData());
        const auto apart = [&] { return qAbs(host.music().playhead() - member.music().playhead()); };
        QTRY_VERIFY2_WITH_TIMEOUT(host.music().playhead() > 2 && member.music().playhead() > 2,
                                  qPrintable(host.music().errorMessage() + member.music().errorMessage()), 60'000);
        QTRY_VERIFY_WITH_TIMEOUT(apart() < 0.2, kTimeoutMs);

        host.music().seek(60);
        QTRY_VERIFY_WITH_TIMEOUT(host.music().playhead() > 60 && member.music().playhead() > 60, kTimeoutMs);
        QTRY_VERIFY_WITH_TIMEOUT(apart() < 0.2, kTimeoutMs);
        host.music().pause();
        QTRY_VERIFY_WITH_TIMEOUT(host.music().paused() && member.music().paused(), kTimeoutMs);
        QTRY_VERIFY_WITH_TIMEOUT(apart() < 0.2, kTimeoutMs);

        host.music().play();
        QTRY_VERIFY_WITH_TIMEOUT(!member.music().paused(), kTimeoutMs);
        member.music().seek(5);
        QTRY_COMPARE_WITH_TIMEOUT(following.mode(), Mode::SteppedOut, kTimeoutMs);
        QCOMPARE(hosting.mode(), Mode::Following);
        QTRY_VERIFY_WITH_TIMEOUT(member.music().playhead() < 15, kTimeoutMs);
        following.backToParty();
        QTRY_VERIFY_WITH_TIMEOUT(following.mode() == Mode::Following && apart() < 0.2, kTimeoutMs);

        QVERIFY(administrator.request("DELETE", path).ok);
        QTRY_VERIFY_WITH_TIMEOUT(hosting.mode() == Mode::Idle && following.mode() == Mode::Idle, kTimeoutMs);
        QVERIFY(!member.music().playsForParty());
    }

    void theFilmDownloadsAndPlaysWithoutASession()
    {
        if (film_.isEmpty()) QSKIP("The preview has no film named Qt Check Film; see ui/qt/README.md.");
        const QString movieId = film_.value(u"publicId"_s).toString();
        const QString videoId = film_.value(u"defaultVideoPublicId"_s).toString();
        DesktopDownloads downloads(first_->auth.get(), {.defaultFolder = first_->directory.filePath(u"Videos"_s)});
        const core::ApiResponse device = first_->request("POST", u"/api/devices"_s,
                                                         {{u"deviceId"_s, downloads.deviceId()}, {u"name"_s, u"Qt desktop check"_s}});
        QVERIFY2(device.ok, device.body.constData());
        QString deviceId;
        for (const QJsonValue &value : first_->data(u"/api/devices"_s).toArray()) {
            if (value.toObject().value(u"deviceId"_s).toString() == downloads.deviceId()) {
                deviceId = value.toObject().value(u"publicId"_s).toString();
            }
        }
        QVERIFY(!deviceId.isEmpty());
        const auto forgetDevice = qScopeGuard([&] { first_->request("DELETE", u"/api/devices/"_s + deviceId); });

        const core::ApiResponse created = first_->request("POST", u"/api/downloads"_s, {
            {u"requestId"_s, QUuid::createUuid().toString(QUuid::WithoutBraces)},
            {u"video"_s, videoId},
            {u"deviceId"_s, deviceId},
            {u"device"_s, QJsonObject{{u"containers"_s, QJsonArray{u"mp4"_s, u"matroska"_s}},
                                      {u"videoCodecs"_s, QJsonArray{u"h264"_s, u"hevc"_s, u"av1"_s}},
                                      {u"audioCodecs"_s, QJsonArray{u"aac"_s, u"flac"_s, u"opus"_s}},
                                      {u"maxBitDepth"_s, 10}, {u"screenClass"_s, u"desktop"_s}}},
            {u"selection"_s, QJsonObject{{u"original"_s, true}}},
        });
        QVERIFY2(created.ok, created.body.constData());
        const QString id = created.json.object().value(u"data"_s).toObject().value(u"id"_s).toString();
        QJsonObject row;
        QTRY_VERIFY_WITH_TIMEOUT([&] {
            row = first_->data(u"/api/downloads/"_s + id).toObject();
            return row.value(u"state"_s) == u"ready"_s;
        }(), 120'000);

        int confirmed = 0;
        const client::Connection counting = downloads.core().confirmed.connect([&confirmed](const std::string &) { ++confirmed; });
        QVERIFY(downloads.core().start(core::jsonToCore(row),
                                       client::DownloadTitle{.kind = "movie", .id = core::toCore(movieId), .name = core::toCore(kFilm)}));
        QTRY_COMPARE_WITH_TIMEOUT(downloads.download(id).value(u"status"_s).toString(), u"ready"_s, 60'000);
        QTRY_COMPARE_WITH_TIMEOUT(confirmed, 1, kTimeoutMs);

        QFile file(downloads.download(id).value(u"path"_s).toString());
        QVERIFY(file.open(QIODevice::ReadOnly));
        QCryptographicHash hash(QCryptographicHash::Sha256);
        QVERIFY(hash.addData(&file));
        QCOMPARE(QString::fromLatin1(hash.result().toHex()), row.value(u"sha256"_s).toString());
        QCOMPARE(first_->data(u"/api/downloads/"_s + id).toObject().value(u"state"_s).toString(), u"fetched"_s);

        const auto watched = [&] {
            return first_->data(u"/api/movies/"_s + movieId).toObject().value(u"watched"_s).toBool();
        };
        const auto setUnwatched = [&] {
            return first_->request("PUT", u"/api/activity/watched/movie/"_s + movieId, {{u"watched"_s, false}}).ok;
        };
        QVERIFY(setUnwatched());
        QVERIFY(!watched());
        first_->auth->logout();
        QVERIFY(waitUntil([&] { return !first_->auth->isAuthenticated() && !first_->auth->isLoading(); }, kTimeoutMs));
        {
            app::AppController controller(appOptions(*first_));
            controller.videoEngine().setMpvOptionOverrides({{u"vo"_s, u"null"_s}, {u"ao"_s, u"null"_s}});
            controller.setDesktopMode(true);
            connect(&controller.videoEngine(), &playback::VideoPlaybackEngine::fileProgressed,
                    &downloads, &DesktopDownloads::reportProgress);
            controller.playDownload(downloads.download(id));
            QTRY_VERIFY2_WITH_TIMEOUT(controller.videoEngine().position() > 0.5, qPrintable(controller.videoError()), kTimeoutMs);
            QCOMPARE(controller.videoSession().audioTracks().size(), 2);
            QCOMPARE(controller.videoSession().chapters().size(), 2);
            controller.videoEngine().seek(controller.videoEngine().duration() - 1);
            QTRY_COMPARE_WITH_TIMEOUT(controller.videoEngine().state(), u"ended"_s, kTimeoutMs);
        }
        QVERIFY2(first_->signIn(), qPrintable(first_->auth->errorMessage()));
        QTRY_VERIFY_WITH_TIMEOUT(watched(), kTimeoutMs);
        QVERIFY(setUnwatched());

        QVERIFY(downloads.core().remove(core::toCore(id)));
        QVERIFY(first_->request("DELETE", u"/api/downloads/"_s + id).ok);
    }

    /** No screen shows the downloads: the client reads their list by itself and fetches the finished file. */
    void aConvertedDownloadArrivesByItselfWithItsTracksAndItsCover()
    {
        if (film_.isEmpty()) QSKIP("The preview has no film named Qt Check Film; see ui/qt/README.md.");
        using client::Json;
        const QString movieId = film_.value(u"publicId"_s).toString();
        const std::string videoId = core::toCore(film_.value(u"defaultVideoPublicId"_s).toString());
        Installation administrator(origin_);
        QVERIFY2(administrator.signIn(u"admin"_s), qPrintable(administrator.auth->errorMessage()));
        const QString poster = u"/api/movies/"_s + movieId + u"/artwork/poster"_s;
        const auto removePoster = qScopeGuard([&] { administrator.request("DELETE", poster); });
        const core::ApiResponse uploaded = administrator.send("POST", poster, posterForm(), "multipart/form-data; boundary=qtcheck");
        QVERIFY2(uploaded.ok, uploaded.body.constData());

        preview_test::Account member(origin_, u"user"_s);
        QVERIFY2(member.signedIn, qPrintable(member.installation.auth->errorMessage()));
        // The first download registers the computer.
        const auto forgetDevice = qScopeGuard([&] {
            for (const QJsonValue &device : member.installation.data(u"/api/devices"_s).toArray()) {
                if (device.toObject().value(u"deviceId"_s).toString() != member.downloads.deviceId()) continue;
                member.installation.request("DELETE", u"/api/devices/"_s + device.toObject().value(u"publicId"_s).toString());
            }
        });
        const auto choices = member.call("downloads.choices", Json::object({{"video", videoId}}));
        QVERIFY(choices.has_value());
        Json audio = Json::array();
        for (const Json &track : choices->value["audioTracks"].items()) audio.append(track["streamIndex"]);
        Json subtitles = Json::array();
        for (const Json &track : choices->value["subtitleTracks"].items()) subtitles.append(track["key"]);
        const Json change = Json::object({{"original", false}, {"videoCodec", "h264"}, {"qualityLevel", 1}, {"audioStreams", audio}, {"subtitles", subtitles}});
        const auto form = member.call("downloads.form", Json::object({{"choices", choices->value}, {"change", change}}));
        QVERIFY(form.has_value());
        QVERIFY2(form->value["selection"].isObject(), form->value.dump().c_str());
        const auto created = member.call("downloads.create", Json::object({
            {"video", videoId}, {"selection", form->value["selection"]}, {"title", core::toCore(kFilm)}, {"titleKind", "movie"}, {"titleId", core::toCore(movieId)},
        }));
        QVERIFY2(created.has_value(), created.has_value() ? "" : created.error().message.c_str());
        const std::string id = created->value["id"].string();
        const auto deleteDownload = qScopeGuard([&] { std::ignore = member.call("downloads.delete", Json::object({{"downloadId", id}})); });

        const auto stored = [&] { return member.downloads.download(core::toQt(id)); };
        QTRY_COMPARE_WITH_TIMEOUT(stored().value(u"status"_s).toString(), u"ready"_s, 240'000);
        QCOMPARE(stored().value(u"original"_s).toBool(), false);
        QCOMPARE(stored().value(u"fileName"_s).toString(), u"Qt Check Film (2020).mp4"_s);
        QFile file(stored().value(u"path"_s).toString());
        QVERIFY(file.open(QIODevice::ReadOnly));
        const QByteArray contents = file.readAll();
        const QString path = u"/api/downloads/"_s + core::toQt(id);
        QCOMPARE(QString::fromLatin1(QCryptographicHash::hash(contents, QCryptographicHash::Sha256).toHex()),
                 member.installation.data(path).toObject().value(u"sha256"_s).toString());
        QTRY_COMPARE_WITH_TIMEOUT(member.installation.data(path).toObject().value(u"state"_s).toString(), u"fetched"_s, kTimeoutMs);
        QVERIFY2(contents.contains("covr"), "The file has no cover.");
        QVERIFY2(contents.contains("\xA9nam"), "The file has no title.");

        app::AppController controller(appOptions(member.installation));
        controller.videoEngine().setMpvOptionOverrides({{u"vo"_s, u"null"_s}, {u"ao"_s, u"null"_s}});
        controller.setDesktopMode(true);
        controller.playDownload(stored());
        QTRY_VERIFY2_WITH_TIMEOUT(controller.videoEngine().position() > 0.5, qPrintable(controller.videoError()), kTimeoutMs);
        const auto languages = [](const QVariantList &tracks) {
            QStringList found;
            for (const QVariant &track : tracks) found << track.toMap().value(u"language"_s).toString();
            return found;
        };
        QCOMPARE(languages(controller.videoSession().audioTracks()), (QStringList{u"eng"_s, u"dan"_s}));
        QCOMPARE(languages(controller.videoSession().subtitleTracks()), QStringList{u"eng"_s});
        QCOMPARE(controller.videoSession().chapters().size(), 2);
    }

private:
    /** An installation's player on its own live connection. */
    struct Player
    {
        explicit Player(Installation &installation)
            : live(installation.auth.get())
            , controller(std::make_unique<app::AppController>(appOptions(installation)))
        {
            music().setMpvOptionOverrides({{u"ao"_s, u"null"_s}});
            controller->setDesktopSession(installation.auth->apiClient(), u"preview"_s, live.socket(),
                                          installation.auth->publicId());
            controller->setDesktopMode(true);
        }

        playback::MusicEngine &music() { return controller->musicEngine(); }

        DesktopLive live;
        std::unique_ptr<app::AppController> controller;
    };

    /** A form that uploads a picture named `image`. */
    static QByteArray posterForm()
    {
        QImage picture(200, 300, QImage::Format_RGB32);
        picture.fill(Qt::darkCyan);
        QByteArray png;
        QBuffer buffer(&png);
        buffer.open(QIODevice::WriteOnly);
        picture.save(&buffer, "PNG");
        return "--qtcheck\r\nContent-Disposition: form-data; name=\"image\"; filename=\"poster.png\"\r\nContent-Type: image/png\r\n\r\n"
            + png + "\r\n--qtcheck--\r\n";
    }

    static app::AppOptions appOptions(const Installation &installation)
    {
        app::AppOptions options;
        options.dataDirectory = installation.directory.filePath(u"tv"_s);
        options.desktopDataDirectory = installation.auth->dataDirectory();
        options.boxConfigPath = installation.directory.filePath(u"box.conf"_s);
        options.tpmProbe = [] { return core::TpmProbeResult::missing(); };
        options.gamepadSourceFactory = [] { return std::unique_ptr<input::GamepadSource>(); };
        return options;
    }

    QUrl origin_;
    std::unique_ptr<Installation> first_;
    std::unique_ptr<Installation> second_;
    QJsonObject film_;
};

QTEST_GUILESS_MAIN(PreviewDesktopTest)
#include "tst_preview_desktop.moc"
