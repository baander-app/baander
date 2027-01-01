#include "preview_account.h"
#include "preview_origin.h"

#include <QTest>
#include <QUuid>

#include <algorithm>
#include <map>
#include <tuple>

using namespace Qt::StringLiterals;
using namespace baander;
using client::Json;
using preview_test::Account;
using preview_test::kTimeoutMs;

namespace {

/** moc reads raw strings like code and misses the class when one holds two slashes or a digraph such as `<` before `%`. */
QString text(const char *json) { return QString::fromUtf8(json); }

Json json(const QString &text) { return client::Json::parse(text.toStdString()).value_or(Json()); }

QByteArray reason(const client::NamedOutcome &outcome)
{
    if (outcome) return QByteArray::fromStdString(outcome->value.dump()).left(2000);
    return QByteArray::fromStdString(outcome.error().code + ' ' + std::to_string(outcome.error().status) + ": " + outcome.error().message);
}

/** A name of this run, so that what an interrupted run has left is in nobody's way. */
QString unique() { return u"qt-check-"_s + QUuid::createUuid().toString(QUuid::Id128).left(12); }

} // namespace

#define VERIFY_CALL(outcome) QVERIFY2((outcome).has_value(), reason(outcome).constData())

/**
 * The names of the client core against an isolated preview server: each state reads what the server
 * really answers, and each change is made and taken back.
 */
class PreviewNamesTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase()
    {
        QUrl origin;
        preview_test::openPreview(origin);
        if (origin.isEmpty()) return;
        member_ = std::make_unique<Account>(origin, u"user"_s);
        administrator_ = std::make_unique<Account>(origin, u"admin"_s);
        QVERIFY(member_->signedIn && administrator_->signedIn);

        const auto first = [this](const QString &key, const char *name, const Json &parameters, const char *id = "publicId") {
            const auto rows = member_->call(name, parameters);
            if (rows && !rows->value["rows"].empty()) ids_[key] = QString::fromStdString(rows->value["rows"].at(0)[id].string());
        };
        first(u"song"_s, "library.songs", Json::object());
        first(u"album"_s, "library.albums", Json::object());
        first(u"artist"_s, "library.artists", Json::object());
        first(u"movie"_s, "movies.list", Json::object());
        first(u"person"_s, "people.list", Json::object());
        first(u"franchise"_s, "movies.franchises", Json::object(), "collectionId");
        first(u"series"_s, "series.list", Json::object());
        first(u"library"_s, "library.libraries", Json::object());
        first(u"tvLibrary"_s, "series.libraries", Json::object());
        if (ids_.contains(u"series"_s)) {
            const auto series = member_->call("series.series", json(with(text(R"({"seriesId": "<series>"})"))));
            VERIFY_CALL(series);
            const Json &value = series->value["value"];
            ids_[u"season"_s] = QString::fromStdString(value["opensAt"].string(value["tabs"].at(0)["key"].string()));
            first(u"episode"_s, "series.episodes", json(with(text(R"({"seriesId": "<series>", "season": "<season>"})"))));
        }
    }

    void cleanupTestCase()
    {
        member_.reset();
        administrator_.reset();
    }

    /** `members` are those that a screen shows of each row, or of the value of a state that is `one` thing. */
    void reads_data()
    {
        QTest::addColumn<QString>("parameters");
        QTest::addColumn<QString>("members");
        QTest::addColumn<bool>("isOne");
        QTest::addColumn<bool>("administers");
        const auto reads = [](bool isOne, bool administers) {
            return [=](const char *name, const QString &members = {}, const QString &parameters = u"{}"_s) {
                QTest::newRow(name) << parameters << members << isOne << administers;
            };
        };
        const auto row = reads(false, false);
        const auto one = reads(true, false);
        const auto adminRow = reads(false, true);
        const auto adminOne = reads(true, true);

        row("library.albums", u"publicId title"_s);
        row("library.artists", u"publicId name"_s);
        row("library.genres", u"publicId name"_s);
        row("library.songs", u"publicId title lengthText"_s);
        one("library.song", u"publicId title facts lengthText"_s, text(R"({"publicId": "<song>"})"));
        one("library.album", u"publicId title facts songs"_s, text(R"({"publicId": "<album>"})"));
        one("library.artist", u"publicId name facts"_s, text(R"({"publicId": "<artist>"})"));
        row("library.albumDuplicates", u"publicId title"_s, text(R"({"publicId": "<album>"})"));
        row("library.timeline", u"label years"_s);
        row("library.playlists", u"publicId name songsText"_s);
        row("library.libraries", u"name"_s);
        row("radio.starred");
        row("radio.countries", u"code name stationsText"_s);
        row("radio.starredStations", u"id name"_s);
        one("playlists.rules", u"fields operators"_s);
        one("lyrics.song", u"hasText lines"_s, text(R"({"publicId": "<song>"})"));
        row("notifications.list", u"publicId isRead"_s);
        one("notifications.unreadCount", u"count"_s);
        row("notifications.kinds", u"kind title about channels"_s);
        row("recommendations.forYou", u"song"_s, text(R"({"limit": 12})"));
        row("recommendations.bySource", u"key title items"_s);
        row("activity.history", u"title playedAt"_s);
        row("activity.periods", u"label items"_s, text(R"({"utcOffset": 60})"));
        row("activity.recent", u"title openKind openId"_s, text(R"({"mediaType": "music", "limit": 6})"));
        one("favorites.state", u"favorite"_s, text(R"({"kind": "song", "publicId": "<song>"})"));
        row("favorites.songs", u"publicId title"_s);
        row("favorites.albums", u"publicId title"_s);
        row("favorites.artists", u"publicId name"_s);
        row("favorites.movies", u"publicId title cardLine"_s);
        one("search.music", u"artists albums songs"_s, text(R"({"q": "a"})"));
        one("search.movies", u"movies people franchises collections"_s, text(R"({"q": "a"})"));
        row("search.kinds", u"id title kind shape"_s);
        row("search.found", u"kind publicId title subtitle artworkUrl"_s, text(R"({"kind": "albums", "q": "a"})"));

        one("movies.discovery", u"recentlyAdded genres franchises"_s);
        row("movies.list", u"publicId title cardLine playsVideoId"_s, text(R"({"watched": "all", "sort": "title_asc"})"));
        one("movies.movie", u"publicId title detailLine playsVideoId videos"_s, text(R"({"movieId": "<movie>"})"));
        row("movies.credits", u"name roleLine"_s, text(R"({"movieId": "<movie>"})"));
        row("movies.recent", u"publicId title cardLine"_s);
        row("movies.genres", u"slug name countText"_s);
        row("movies.allGenres", u"slug name"_s);
        row("movies.franchises", u"collectionId name countText"_s);
        one("movies.franchise", u"name countText"_s, text(R"({"collectionId": <franchise>})"));
        row("movies.collections", u"publicId name countText"_s);
        row("movies.directors", u"publicId name countText"_s);
        row("movies.people", u"publicId name countText"_s, text(R"({"q": "a"})"));
        row("series.list", u"publicId name"_s);
        row("series.libraries", u"name"_s);
        one("series.series", u"publicId name tabs opensAt"_s, text(R"({"seriesId": "<series>"})"));
        row("series.episodes", u"publicId displayName numberText"_s, text(R"({"seriesId": "<series>", "season": "<season>"})"));
        row("series.credits", u"name roleLine"_s, text(R"({"seriesId": "<series>"})"));
        one("series.episode", u"publicId displayName placeLine"_s, text(R"({"episodeId": "<episode>"})"));
        row("series.episodeCredits", u"name roleLine"_s, text(R"({"episodeId": "<episode>"})"));
        row("people.list", u"publicId name"_s);
        one("people.person", u"publicId name facts creditKinds creditKind"_s, text(R"({"personId": "<person>"})"));
        row("people.credits", u"title roleLine"_s, text(R"({"personId": "<person>", "kind": "movie"})"));
        row("viewing.continueWatching", u"titleId title positionText"_s);
        row("viewing.upNext", u"titleId title"_s);

        row("settings.list", u"key"_s);
        one("settings.themeMood", u"mood"_s);
        one("settings.accentColor", u"color"_s);
        one("settings.player", u"payload"_s);
        one("settings.audio", u"payload"_s);
        one("settings.layout", u"payload"_s);
        row("account.passkeys");
        row("account.appKeys");
        row("account.connections");
        row("devices.registered", u"publicId name"_s);
        row("devices.signedIn");
        row("devices.companions");
        one("sidebar.sections", u"sections"_s, text(R"({"mediaType": "music"})"));
        row("equalizer.profiles", u"publicId name"_s);
        row("equalizer.outputs");
        row("downloads.list", u"id title stateText actions"_s);
        one("downloads.storage", u"folder storedText freeText"_s);
        one("downloads.presets", u"devices defaultPreset"_s);
        row("party.invitations", u"kindLabel hostLine"_s);
        row("party.rooms", u"publicId name statusLabel"_s);
        one("party.hosting", u"mayHost guest refusal"_s);
        row("party.people", u"userId displayName inParty"_s, text(R"({"q": "ad"})"));

        adminRow("admin.users", u"publicId label roleLabels"_s);
        adminRow("admin.settings", u"key"_s);
        adminOne("admin.userPermissions", u"createUsers"_s);
        adminRow("admin.oauthClients", u"typeLabel authMethodLabel"_s);
        adminRow("admin.loginBlocks");
        adminRow("admin.libraries", u"publicId name typeLabel scanLabel scanning matched hasIntros"_s);
        adminOne("admin.library", u"name typeLabel"_s, text(R"({"id": "<library>"})"));
        adminOne("admin.libraryStats", u"facts"_s, text(R"({"id": "<library>"})"));
        adminRow("admin.genres", u"name detailText"_s);
        adminOne("admin.lyricsCoverage", u"percentageText level facts sources"_s);
        adminOne("admin.lyricsSync", u"facts"_s);
        adminOne("admin.metadataSync", u"coverageText"_s);
        adminRow("admin.metadataProviders", u"id name statusText waitText"_s);
        adminRow("admin.albumReviews", u"detailText"_s);
        adminOne("videoMatches.providerOrder", u"providers details"_s, text(R"({"library": "<tvLibrary>"})"));
        adminOne("videoMatches.rematchPreview", u"titlesText filesText"_s, text(R"({"library": "<tvLibrary>"})"));
        adminOne("intros.settings", u"enabled seasons"_s, text(R"({"libraryId": "<tvLibrary>"})"));
        adminRow("duplicates.library", u"key confidenceText albums"_s, text(R"({"libraryId": "<library>"})"));
        adminRow("duplicates.album", u"key confidenceText albums"_s, text(R"({"publicId": "<album>"})"));
        adminRow("videoMatches.reviews", u"key kindLabel reasonLabel"_s);
        adminRow("videoMatches.files", {}, text(R"({"kind": "series", "publicId": "<series>"})"));
        adminRow("videoMatches.episodes", {}, text(R"({"kind": "series", "publicId": "<series>"})"));
        adminRow("intros.season", u"key title statusText"_s, text(R"({"libraryId": "<tvLibrary>", "seasonId": "<season>"})"));

        const QString week = text(R"({"from": "2026-12-16", "to": "2026-12-23"})");
        const QString weekOfJobs = text(R"({"from": "2026-12-16T00:00:00Z", "to": "2026-12-23T00:00:00Z"})");
        adminOne("adminLogs.entries", u"snapshot"_s, text(R"({"range": "24h"})"));
        adminOne("adminLogs.sources", u"available unavailable channels"_s);
        adminRow("adminSpans.list", u"trace"_s, text(R"({"limit": 50})"));
        adminRow("adminSettings.definitions", u"title"_s);
        adminRow("adminDiagnostics.stats");
        adminRow("adminDiagnostics.coroutines");
        adminRow("adminDiagnostics.workers");
        adminRow("adminDiagnostics.health");
        adminRow("adminDiagnostics.configuration");
        adminRow("adminDiagnostics.rateLimiters");
        adminRow("adminDiagnostics.alerts");
        adminRow("adminJobs.status");
        adminRow("adminJobs.list", u"status canRetry canCancel"_s);
        adminRow("adminJobs.summary", {}, weekOfJobs);
        adminRow("adminJobs.timing", {}, weekOfJobs);
        adminRow("adminJobs.failures", {}, weekOfJobs);
        adminRow("adminQueue.status");
        adminRow("adminQueue.failed");
        adminRow("adminScheduler.jobs");
        adminRow("adminScheduler.commands");
        adminRow("adminMedia.storage");
        adminRow("adminMedia.missingImages");
        adminRow("adminMedia.transcodes");
        adminRow("adminMedia.downloads");
        adminRow("adminActivity.summary", {}, week);
        adminRow("adminActivity.engagement", {}, week);
        adminRow("adminActivity.topTracks", {}, week);
        adminRow("adminActivity.topArtists", {}, week);
        adminRow("adminRecommendations.coverage");
        adminRow("adminRecommendations.sourceQuality");
        adminRow("adminRecommendations.freshness");
        adminRow("adminRecommendations.jobs");
        adminRow("adminParties.list");
        adminRow("adminParties.rooms");
        adminRow("adminRadio.stations");
        adminRow("adminRadio.countries");
    }

    void reads()
    {
        QFETCH(QString, parameters);
        QFETCH(QString, members);
        QFETCH(bool, isOne);
        QFETCH(bool, administers);
        const QString filled = with(parameters);
        if (filled.contains(u'<')) QSKIP("The preview has nothing to ask this about.");
        const auto answer = (administers ? administrator_ : member_)->call(QTest::currentDataTag(), json(filled));
        VERIFY_CALL(answer);
        const Json &rows = answer->value["rows"];
        const bool showsRow = !isOne && !rows.empty();
        const Json &shown = showsRow ? rows.at(0) : answer->value["value"].isObject() ? answer->value["value"] : answer->value;
        if (qEnvironmentVariableIsSet("BAANDER_QT_SHOW_ANSWERS")) qInfo("%s", shown.dump().substr(0, 900).c_str());
        if (!isOne && !showsRow && !members.isEmpty()) QSKIP("The preview has no rows of this.");
        for (const QString &member : members.split(u' ', Qt::SkipEmptyParts)) {
            QVERIFY2(shown.contains(member.toStdString()), qPrintable(member + u" is missing in "_s + QString::fromStdString(shown.dump()).left(2000)));
        }
    }

    void anAdministratorManagesAUser()
    {
        const QString name = unique();
        const auto created = administrator_->call("users.create", json(text(R"({"name": "%1", "email": "%1@baander.test", "password": "a long enough password", "roles": ["ROLE_USER"]})").arg(name)));
        VERIFY_CALL(created);
        ids_[u"user"_s] = QString::fromStdString(created->value["publicId"].string());
        QVERIFY2(!ids_[u"user"_s].isEmpty(), reason(created).constData());
        const auto remove = qScopeGuard([&] { std::ignore = administrator_->call("users.delete", json(with(text(R"({"publicId": "<user>"})")))); });
        const auto row = [&] {
            const auto users = administrator_->call("admin.users");
            if (!users) return Json();
            const auto &rows = users->value["rows"].items();
            const auto found = std::ranges::find(rows, Json(ids_[u"user"_s].toStdString()), [](const Json &user) { return user["publicId"]; });
            return found == rows.end() ? Json() : *found;
        };
        QCOMPARE(row()["name"].string(), name.toStdString());

        const auto change = [&](const char *operation, const QString &parameters = text(R"({"publicId": "<user>"})")) {
            return administrator_->call(operation, json(with(parameters)));
        };
        const Json settings = [&] {
            const auto answer = change("admin.userSettings");
            return answer ? answer->value["rows"] : Json();
        }();
        QVERIFY(!settings.empty());
        const auto language = std::ranges::find_if(settings.items(), [](const Json &setting) { return setting["key"].string().contains("language") || setting["key"].string().contains("locale"); });
        Json form = Json::object({{"user", row()}, {"name", name.toStdString() + " renamed"}, {"email", name.toStdString() + "@baander.test"}});
        if (language != settings.items().end()) form.set("languageSetting", *language).set("language", (*language)["choice"]);
        const auto renamed = administrator_->call("users.update", form);
        VERIFY_CALL(renamed);
        QCOMPARE(row()["name"].string(), name.toStdString() + " renamed");

        const auto disabled = change("users.disable");
        VERIFY_CALL(disabled);
        const auto enabled = change("users.enable");
        VERIFY_CALL(enabled);
        const auto password = change("users.resetPassword", text(R"({"publicId": "<user>", "password": "another long password", "confirmation": "another long password"})"));
        VERIFY_CALL(password);
        const auto hosting = change("users.toggleHosting");
        VERIFY_CALL(hosting);
        const auto hostingAgain = change("users.toggleHosting");
        VERIFY_CALL(hostingAgain);
        QVERIFY(hosting->value["mayHost"] != hostingAgain->value["mayHost"]);

        const auto access = change("admin.libraryAccess", text(R"({"userId": "<user>"})"));
        VERIFY_CALL(access);
        if (!access->value["rows"].empty()) {
            Json library = access->value["rows"].at(0);
            const bool granted = !library["granted"].boolean();
            library.set("granted", granted);
            const auto saved = administrator_->call("users.setLibraries", Json::object({{"userId", ids_[u"user"_s].toStdString()}, {"libraries", Json::array({library})}}));
            VERIFY_CALL(saved);
            const auto after = change("admin.libraryAccess", text(R"({"userId": "<user>"})"));
            VERIFY_CALL(after);
            QCOMPARE(after->value["rows"].at(0)["granted"].boolean(), granted);
        }
        const auto deleted = change("users.delete");
        VERIFY_CALL(deleted);
        QVERIFY(row().isNull());
    }

    void anAdministratorInvitesAGuestAndRegistersAnApp()
    {
        const auto guest = administrator_->call("users.createGuest", json(text(R"({"name": "%1", "expiry": "day", "libraries": []})").arg(unique())));
        VERIFY_CALL(guest);
        ids_[u"guest"_s] = QString::fromStdString(guest->value["user"]["publicId"].string());
        QVERIFY2(!ids_[u"guest"_s].isEmpty(), reason(guest).constData());
        const auto change = [this](const char *operation, const QString &parameters) { return administrator_->call(operation, json(with(parameters))); };
        const auto extended = change("users.extendGuest", text(R"({"publicId": "<guest>", "expiry": "week"})"));
        VERIFY_CALL(extended);
        const auto renewed = change("users.renewSetupLink", text(R"({"publicId": "<guest>"})"));
        VERIFY_CALL(renewed);
        const auto deleted = change("users.delete", text(R"({"publicId": "<guest>"})"));
        VERIFY_CALL(deleted);
        QVERIFY(guest->value["user"].isObject() && renewed->value != guest->value);

        const auto app = administrator_->call("oauthClients.create", Json::object({
            {"name", unique().toStdString()}, {"type", "confidential"}, {"redirectUris", "https://app.baander.app/callback"}, {"authMethod", "client_secret_post"},
        }));
        VERIFY_CALL(app);
        const Json id = Json::object({{"clientId", app->value["clientId"]}});
        const auto rotated = administrator_->call("oauthClients.rotateSecret", id);
        VERIFY_CALL(rotated);
        QVERIFY(!rotated->value["clientSecret"].string().empty());
        const auto revoked = administrator_->call("oauthClients.revoke", id);
        VERIFY_CALL(revoked);
    }

    void aMemberChangesTheirSettings()
    {
        const auto mood = member_->call("settings.themeMood");
        VERIFY_CALL(mood);
        const auto savedMood = member_->call("settings.saveThemeMood", Json::object({{"mood", mood->value["value"]["mood"]}}));
        VERIFY_CALL(savedMood);

        const auto sidebar = member_->call("sidebar.sections", json(text(R"({"mediaType": "music"})")));
        VERIFY_CALL(sidebar);
        const Json sections = sidebar->value["value"]["sections"];
        QVERIFY(!sections.empty());
        const auto added = member_->call("sidebar.addItem", Json::object({{"sections", sections}, {"sectionId", sections.at(0)["id"]},
            {"item", json(text(R"({"type": "page_link", "label": "Qt check", "icon": "music", "route": "/music/songs"})"))}}));
        VERIFY_CALL(added);
        const auto savedSidebar = member_->call("sidebar.save", Json::object({{"mediaType", "music"}, {"sections", added->value["sections"]}}));
        VERIFY_CALL(savedSidebar);
        const auto reset = member_->call("sidebar.reset", json(text(R"({"mediaType": "music"})")));
        VERIFY_CALL(reset);
        QVERIFY(!reset->value["sections"].empty());

        const auto appKey = member_->call("account.createAppKey", json(text(R"({"name": "%1", "currentPassword": "user"})").arg(unique())));
        VERIFY_CALL(appKey);
        QVERIFY(!appKey->value["key"].string().empty());
        const auto revokedKey = member_->call("account.revokeAppKey", Json::object({{"publicId", appKey->value["publicId"]}}));
        VERIFY_CALL(revokedKey);

        const auto connection = member_->call("account.createConnection", json(text(R"({"name": "%1"})").arg(unique())));
        VERIFY_CALL(connection);
        const auto connections = member_->call("account.connections");
        VERIFY_CALL(connections);
        for (const Json &one : connections->value["rows"].items()) {
            if (!one["name"].string().starts_with("qt-check-")) continue;
            const auto revoked = member_->call("account.revokeConnection", Json::object({{"publicId", one["publicId"]}}));
            VERIFY_CALL(revoked);
        }
    }

    void aSoundProfileIsKeptOnTheServer()
    {
        const auto audio = member_->call("settings.audio");
        VERIFY_CALL(audio);
        const Json changed = [&] {
            const auto answer = member_->call("equalizer.change", Json::object({{"settings", audio->value["payload"]}, {"change", Json::object({{"preset", "Rock"}})}}));
            return answer ? answer->value["settings"] : Json();
        }();
        QVERIFY(changed.isObject());
        const auto created = member_->call("equalizer.createProfile", Json::object({{"name", unique().toStdString()}, {"icon", "headphones"}, {"settings", changed}}));
        VERIFY_CALL(created);
        const Json id = created->value["publicId"];
        const auto saved = member_->call("equalizer.saveProfile", Json::object({{"publicId", id}, {"baselineRevision", created->value["version"]}, {"settings", audio->value["payload"]}}));
        VERIFY_CALL(saved);
        const std::string name = unique().toStdString();
        Json original = created->value;
        const auto file = member_->call("equalizer.exportProfile", Json::object({{"profile", original.set("name", name)}, {"format", "baander"}}));
        VERIFY_CALL(file);
        const Json correction = "Preamp: -3 dB\nFilter 1: ON PK Fc 1000 Hz Gain -2 dB Q 1.41\n";
        for (const Json &source : {file->value["text"], correction}) {
            const auto imported = member_->call("equalizer.importProfile", Json::object({{"text", source}, {"name", name}}));
            VERIFY_CALL(imported);
            QCOMPARE(imported->value["name"].string(), name);
            if (source == correction) {
                const auto exported = member_->call("equalizer.exportProfile", Json::object({{"profile", imported->value}, {"format", "apo"}}));
                VERIFY_CALL(exported);
                QVERIFY2(exported->value["text"].string().contains("Fc 1000 Hz Gain -2 dB Q 1.41"), exported->value["text"].string().c_str());
            }
            const auto deleted = member_->call("equalizer.deleteProfile", Json::object({{"publicId", imported->value["publicId"]}}));
            VERIFY_CALL(deleted);
        }

        const auto device = member_->call("devices.register", json(text(R"({"deviceId": "%1", "name": "%1"})").arg(QUuid::createUuid().toString(QUuid::WithoutBraces))));
        VERIFY_CALL(device);
        const Json deviceId = device->value["device"]["publicId"];
        const auto assigned = member_->call("equalizer.assignOutput", Json::object({{"devicePublicId", deviceId}, {"outputKey", "check"}, {"label", "Check"}, {"profilePublicId", id}}));
        VERIFY_CALL(assigned);
        const auto removed = member_->call("equalizer.removeOutput", Json::object({{"publicId", assigned->value["publicId"]}}));
        VERIFY_CALL(removed);
        const auto renamed = member_->call("devices.rename", Json::object({{"publicId", deviceId}, {"name", "Qt check renamed"}}));
        VERIFY_CALL(renamed);
        const auto forgotten = member_->call("devices.forget", Json::object({{"publicId", deviceId}}));
        VERIFY_CALL(forgotten);
        const auto deleted = member_->call("equalizer.deleteProfile", Json::object({{"publicId", id}}));
        VERIFY_CALL(deleted);
    }

    void aMemberKeepsFavorites()
    {
        QStringList missing;
        for (const std::string kind : {"song", "album", "artist", "movie"}) {
            if (!ids_.contains(QString::fromStdString(kind))) {
                missing << QString::fromStdString(kind) + u's';
                continue;
            }
            const Json id = ids_[QString::fromStdString(kind)].toStdString();
            const Json item = Json::object({{"kind", kind}, {"publicId", id}});
            for (const bool favorite : {true, false}) {
                Json change = item;
                const auto set = member_->call("favorites.set", change.set("favorite", favorite));
                VERIFY_CALL(set);
                const auto state = member_->call("favorites.state", item);
                VERIFY_CALL(state);
                QCOMPARE(state->value["value"]["favorite"].boolean(!favorite), favorite);
                const auto list = member_->call(("favorites." + kind + 's').c_str());
                VERIFY_CALL(list);
                QCOMPARE(std::ranges::contains(list->value["rows"].items(), id, [](const Json &row) { return row["publicId"]; }), favorite);
            }
        }
        if (!missing.isEmpty()) QSKIP(qPrintable(u"The preview has no %1."_s.arg(missing.join(u" and no "_s))));
    }

    void aMemberKeepsAPlaylist()
    {
        const auto songs = member_->call("library.songs", json(text(R"({"limit": 3})")));
        VERIFY_CALL(songs);
        if (songs->value["rows"].items().size() < 2) QSKIP("The preview has fewer than two songs.");
        const Json first = songs->value["rows"].at(0)["publicId"];
        const Json second = songs->value["rows"].at(1)["publicId"];
        const auto created = member_->call("playlists.create", Json::object({{"name", unique().toStdString()}, {"songIds", Json::array({first})}}));
        VERIFY_CALL(created);
        const Json id = created->value["playlist"]["publicId"];
        const auto added = member_->call("playlists.addSongs", Json::object({{"publicId", id}, {"songIds", Json::array({second})}}));
        VERIFY_CALL(added);
        const auto shown = [&] {
            const auto playlist = member_->call("library.playlist", Json::object({{"publicId", id}}));
            return playlist ? playlist->value["value"] : Json();
        };
        const Json before = shown();
        QVERIFY2(before["detailText"].string().starts_with("2 songs"), before.dump().substr(0, 2000).c_str());

        Json order = Json::object({{"publicId", id}, {"songIds", Json::array({second, first})}, {"expectedRevision", before["revision"]}});
        const auto moved = member_->call("playlists.reorder", order);
        VERIFY_CALL(moved);
        QCOMPARE(shown()["songs"].at(0)["publicId"].string(), second.string());
        const auto late = member_->call("playlists.reorder", order);
        QVERIFY(!late);
        QCOMPARE(late.error().status, 409);

        const std::string name = unique().toStdString();
        const auto renamed = member_->call("playlists.update", Json::object({{"publicId", id}, {"name", name}}));
        VERIFY_CALL(renamed);
        const Json both = Json::array({second, first});
        const auto twice = member_->call("playlists.addSongs", Json::object({{"publicId", id}, {"songIds", both}}));
        VERIFY_CALL(twice);
        QCOMPARE(twice->value["added"].size(), std::size_t(0));
        const auto gone = member_->call("playlists.removeSongs", Json::object({{"publicId", id}, {"songIds", Json::array({second})}}));
        VERIFY_CALL(gone);
        const auto back = member_->call("playlists.restoreSongs",
                                        Json::object({{"publicId", id}, {"songIds", Json::array({second})}, {"order", both}}));
        VERIFY_CALL(back);
        QCOMPARE(shown()["songs"].at(0)["publicId"].string(), second.string());
        const auto together = member_->call("playlists.moveSongs",
                                            Json::object({{"publicId", id}, {"songIds", Json::array({second})}, {"order", both},
                                                          {"gap", 2}, {"expectedRevision", shown()["revision"]}}));
        VERIFY_CALL(together);
        QCOMPARE(shown()["songs"].at(0)["publicId"].string(), first.string());
        const auto removed = member_->call("playlists.removeSongs", Json::object({{"publicId", id}, {"songIds", Json::array({first})}}));
        VERIFY_CALL(removed);
        const Json after = shown();
        QCOMPARE(after["name"].string(), name);
        QCOMPARE(after["songs"].size(), std::size_t(1));
        const auto deleted = member_->call("playlists.delete", Json::object({{"publicId", id}}));
        VERIFY_CALL(deleted);
    }

    void aMemberMarksWhatTheyWatched()
    {
        const Json movie = Json::object({{"movieId", ids_[u"movie"_s].toStdString()}});
        for (const bool watched : {true, false}) {
            const auto set = member_->call("viewing.setWatched", Json::object({{"kind", "movie"}, {"publicId", movie["movieId"]}, {"watched", watched}}));
            VERIFY_CALL(set);
            const auto shown = member_->call("movies.movie", movie);
            VERIFY_CALL(shown);
            QCOMPARE(shown->value["value"]["watched"].boolean(!watched), watched);
        }
        if (!ids_.contains(u"episode"_s)) QSKIP("The preview has no episodes.");
        const Json series = Json::object({{"seriesId", ids_[u"series"_s].toStdString()}});
        const auto watchedEpisodes = [&]() -> std::int64_t {
            const auto shown = member_->call("series.series", series);
            return shown ? shown->value["value"]["seasons"].at(0)["watchedCount"].integer(-1) : -1;
        };
        const std::int64_t before = watchedEpisodes();
        QVERIFY(before >= 0);
        Json mark = Json::object({{"kind", "episode"}, {"publicId", ids_[u"episode"_s].toStdString()}});
        const auto set = member_->call("viewing.setWatched", mark.set("watched", true));
        VERIFY_CALL(set);
        QCOMPARE(watchedEpisodes(), before + 1);
        const auto unset = member_->call("viewing.setWatched", mark.set("watched", false));
        VERIFY_CALL(unset);
        QCOMPARE(watchedEpisodes(), before);
    }

    void aMemberDownloadsAMovie()
    {
        const auto shown = member_->call("movies.movie", Json::object({{"movieId", ids_[u"movie"_s].toStdString()}}));
        VERIFY_CALL(shown);
        const Json movie = shown->value["value"];
        const Json video = movie["playsVideoId"];
        const auto choices = member_->call("downloads.choices", Json::object({{"video", video}}));
        VERIFY_CALL(choices);
        const auto form = member_->call("downloads.form", Json::object({{"choices", choices->value}, {"change", json(text(R"({"original": false, "videoCodec": "h264"})"))}}));
        VERIFY_CALL(form);
        QVERIFY2(form->value["selection"].isObject(), form->value.dump().c_str());
        const auto estimate = member_->call("downloads.estimate", Json::object({{"video", video}, {"selection", form->value["selection"]}}));
        VERIFY_CALL(estimate);
        QVERIFY2(!estimate->value["value"]["text"].string().empty(), estimate->value.dump().c_str());

        const auto created = member_->call("downloads.create", Json::object({
            {"video", video}, {"selection", form->value["selection"]}, {"title", movie["title"]}, {"titleKind", "movie"}, {"titleId", movie["publicId"]},
        }));
        VERIFY_CALL(created);
        const Json id = created->value["id"];
        const auto rowOf = [&]() -> Json {
            const auto list = member_->call("downloads.list");
            const auto rows = list ? list->value["rows"].items() : Json::Array();
            const auto found = std::ranges::find(rows, id, [](const Json &row) { return row["id"]; });
            return found == rows.end() ? Json() : *found;
        };
        const Json listed = rowOf();
        QCOMPARE(listed["title"].string(), movie["title"].string());

        const auto preset = member_->call("downloads.savePreset", Json::object({{"name", unique().toStdString()}, {"isDefault", false}, {"choices", form->value["presetChoices"]}}));
        VERIFY_CALL(preset);
        const Json presetId = preset->value["id"];
        const std::string renamed = unique().toStdString();
        const auto changed = member_->call("downloads.changePreset", Json::object({{"presetId", presetId}, {"name", renamed}}));
        VERIFY_CALL(changed);
        const auto presets = member_->call("downloads.presets");
        VERIFY_CALL(presets);
        QVERIFY2(std::ranges::contains(presets->value["rows"].items(), Json(renamed), [](const Json &row) { return row["name"]; }), presets->value.dump().c_str());
        const auto deletedPreset = member_->call("downloads.deletePreset", Json::object({{"presetId", presetId}}));
        VERIFY_CALL(deletedPreset);

        const auto deleted = member_->call("downloads.delete", Json::object({{"downloadId", id}}));
        VERIFY_CALL(deleted);
        const Json rest = rowOf();
        QVERIFY2(rest.isNull() || rest["state"].string() == "cancelled" || rest["state"].string() == "released", rest.dump().c_str());
    }

    /** The draft saves by itself; its news tell when the server has the edit. */
    void anEditOfASong()
    {
        if (!ids_.contains(u"song"_s)) QSKIP("The preview has no songs.");
        std::vector<Json> news;
        const client::Connection heard = administrator_->names.registry().watch("metadata.news", {}, [&news](const client::NamedOutcome &outcome) {
            if (outcome) news.push_back(outcome->value);
        });
        const Json song = Json::object({{"publicId", ids_[u"song"_s].toStdString()}});
        const auto shown = administrator_->call("library.song", song);
        VERIFY_CALL(shown);
        const Json title = shown->value["value"]["title"];
        const auto edited = [&](const Json &to) {
            const auto now = administrator_->call("library.song", song);
            const std::size_t before = news.size();
            std::ignore = administrator_->call("metadata.receive", Json::object({{"kind", "song"}, {"publicId", song["publicId"]}, {"item", now->value["value"]}}));
            std::ignore = administrator_->call("metadata.edit", Json::object({{"field", "title"}, {"value", to}}));
            std::ignore = administrator_->call("metadata.save");
            desktop_test::waitUntil([&] { return news.size() > before; }, kTimeoutMs);
            std::ignore = administrator_->call("metadata.leave");
            return news.empty() ? Json() : news.back();
        };
        const Json changed = edited(Json(title.string() + " (edited)"));
        const auto read = member_->call("library.song", song);
        const Json restored = edited(title);
        QCOMPARE(changed["tone"].string(), std::string("success"));
        QCOMPARE(read->value["value"]["title"].string(), title.string() + " (edited)");
        QCOMPARE(restored["item"]["title"].string(), title.string());
    }

    void anEditOfAMovie()
    {
        const Json movieId = ids_[u"movie"_s].toStdString();
        const auto shown = administrator_->call("movies.movie", Json::object({{"movieId", movieId}}));
        VERIFY_CALL(shown);
        const Json movie = shown->value["value"];
        const std::string tagline = unique().toStdString();
        const auto changed = administrator_->call("movies.update", Json::object({{"movieId", movieId}, {"movie", movie}, {"edited", Json::object({{"title", movie["title"]}, {"tagline", tagline}})}}));
        VERIFY_CALL(changed);
        QCOMPARE(changed->value["tagline"].string(), tagline);
        const auto restored = administrator_->call("movies.update", Json::object({{"movieId", movieId}, {"movie", changed->value},
                                                                                  {"edited", Json::object({{"title", movie["title"]}, {"tagline", movie["tagline"].string()}})}}));
        VERIFY_CALL(restored);
        QCOMPARE(restored->value["title"].string(), movie["title"].string());
    }

    void aRoomAndItsParty()
    {
        if (!ids_.contains(u"song"_s)) QSKIP("The preview has no songs.");
        const auto room = administrator_->call("party.createRoom", Json::object({{"name", unique().toStdString()}}));
        VERIFY_CALL(room);
        const Json roomId = room->value["publicId"];
        const std::string renamed = unique().toStdString();
        const auto changed = administrator_->call("party.renameRoom", Json::object({{"publicId", roomId}, {"name", renamed}}));
        VERIFY_CALL(changed);

        const auto choices = administrator_->call("party.choices", json(text(R"({"type": "song"})")));
        VERIFY_CALL(choices);
        QVERIFY2(choices->value["mayHost"].boolean(), choices->value.dump().c_str());
        QVERIFY2(std::ranges::contains(choices->value["rooms"].items(), Json(renamed), [](const Json &entry) { return entry["name"]; }), choices->value.dump().c_str());

        const std::string song = ids_[u"song"_s].toStdString();
        const auto started = administrator_->call("party.start", Json::object({{"type", "song"}, {"id", song}, {"roomId", roomId}, {"leaveOther", true}}));
        VERIFY_CALL(started);
        const Json party = Json::object({{"publicId", started->value["publicId"]}});
        const auto added = administrator_->call("party.addItem", Json::object({{"publicId", party["publicId"]}, {"type", "song"}, {"id", song}}));
        VERIFY_CALL(added);
        const auto session = administrator_->call("party.session", party);
        VERIFY_CALL(session);
        const Json &shown = session->value["value"];
        QVERIFY2(shown["isHost"].boolean() && shown["hasControl"].boolean() && shown["kindLabel"].string() == "Jam", shown.dump().c_str());
        const auto countdown = administrator_->call("party.countdown", party);
        VERIFY_CALL(countdown);
        QVERIFY2(countdown->value["value"].isNull(), countdown->value.dump().c_str());

        const auto preview = member_->call("party.preview", party);
        VERIFY_CALL(preview);
        const auto asked = member_->call("party.askToJoin", party);
        VERIFY_CALL(asked);
        const auto waiting = member_->call("party.preview", party);
        VERIFY_CALL(waiting);
        QVERIFY2(!waiting->value["value"]["hint"].string().empty(), waiting->value.dump().c_str());
        const auto requests = administrator_->call("party.joinRequests", party);
        VERIFY_CALL(requests);
        QCOMPARE(requests->value["rows"].size(), std::size_t(1));
        const auto admitted = administrator_->call("party.admit", Json::object({{"publicId", party["publicId"]}, {"userId", requests->value["rows"].at(0)["userId"]}}));
        VERIFY_CALL(admitted);
        const auto refused = member_->call("party.end", party);
        QVERIFY(!refused);

        const auto ended = administrator_->call("party.end", party);
        VERIFY_CALL(ended);
        const auto deleted = administrator_->call("party.deleteRoom", Json::object({{"publicId", roomId}}));
        VERIFY_CALL(deleted);
    }

    void anInvitationIsDeclinedAndWithdrawn()
    {
        if (!ids_.contains(u"song"_s)) QSKIP("The preview has no songs.");
        const auto started = administrator_->call("party.start", Json::object({{"type", "song"}, {"id", ids_[u"song"_s].toStdString()}, {"leaveOther", true}}));
        VERIFY_CALL(started);
        const Json id = started->value["publicId"];
        const Json party = Json::object({{"publicId", id}});

        // The request to join tells the host who the member is.
        const auto asked = member_->call("party.askToJoin", party);
        VERIFY_CALL(asked);
        const auto requests = administrator_->call("party.joinRequests", party);
        VERIFY_CALL(requests);
        QCOMPARE(requests->value["rows"].size(), std::size_t(1));
        const Json guest = Json::object({{"publicId", id}, {"userId", requests->value["rows"].at(0)["userId"]}});

        const auto invited = administrator_->call("party.invite", guest);
        VERIFY_CALL(invited);
        const auto sent = administrator_->call("party.sentInvitations", party);
        VERIFY_CALL(sent);
        QCOMPARE(sent->value["rows"].size(), std::size_t(1));
        QVERIFY2(!sent->value["rows"].at(0)["declined"].boolean(), sent->value.dump().c_str());
        const auto open = member_->call("party.preview", party);
        VERIFY_CALL(open);
        QVERIFY2(open->value["value"]["mayDecline"].boolean(), open->value.dump().c_str());

        const auto declined = member_->call("party.declineInvitation", party);
        VERIFY_CALL(declined);
        const auto answered = member_->call("party.preview", party);
        VERIFY_CALL(answered);
        QVERIFY2(!answered->value["value"]["mayDecline"].boolean(), answered->value.dump().c_str());
        const auto waiting = member_->call("party.invitations");
        VERIFY_CALL(waiting);
        QVERIFY2(!std::ranges::contains(waiting->value["rows"].items(), id, [](const Json &entry) { return entry["partyId"]; }), waiting->value.dump().c_str());
        const auto marked = administrator_->call("party.sentInvitations", party);
        VERIFY_CALL(marked);
        QCOMPARE(marked->value["rows"].size(), std::size_t(1));
        QCOMPARE(marked->value["rows"].at(0)["mark"].string(), std::string("Declined"));

        const auto withdrawn = administrator_->call("party.withdrawInvitation", guest);
        VERIFY_CALL(withdrawn);
        const auto left = administrator_->call("party.sentInvitations", party);
        VERIFY_CALL(left);
        QCOMPARE(left->value["rows"].size(), std::size_t(0));

        const auto ended = administrator_->call("party.end", party);
        VERIFY_CALL(ended);
    }

    void aCollectionOfMovies()
    {
        const auto movies = administrator_->call("movies.list", json(text(R"({"watched": "all"})")));
        VERIFY_CALL(movies);
        const Json rows = movies->value["rows"];
        if (rows.size() < 2) QSKIP("The preview has fewer than two movies.");
        const auto created = administrator_->call("movies.createCollection", json(text(R"({"name": "%1"})").arg(unique())));
        VERIFY_CALL(created);
        const Json id = created->value["publicId"];
        for (const std::size_t i : {0, 1}) {
            const auto added = administrator_->call("movies.addToCollection", Json::object({{"collectionId", id}, {"movieId", rows.at(i)["publicId"]}}));
            VERIFY_CALL(added);
        }
        const auto collection = administrator_->call("movies.collection", Json::object({{"collectionId", id}}));
        VERIFY_CALL(collection);
        QCOMPARE(collection->value["rows"].size(), std::size_t(2));
        const Json order = Json::array({rows.at(1)["publicId"], rows.at(0)["publicId"]});
        const auto ordered = administrator_->call("movies.orderCollection", Json::object({{"collectionId", id}, {"revision", collection->value["value"]["revision"]}, {"movieIds", order}}));
        VERIFY_CALL(ordered);
        const auto refused = administrator_->call("movies.orderCollection", Json::object({{"collectionId", id}, {"revision", collection->value["value"]["revision"]}, {"movieIds", order}}));
        QVERIFY(!refused.has_value());
        QCOMPARE(refused.error().message, std::string("This collection changed. Reload it before changing its order."));
        const auto deleted = administrator_->call("movies.deleteCollection", Json::object({{"collectionId", id}}));
        VERIFY_CALL(deleted);
    }

private:
    /** Puts the ids of what the preview has in the place of `<song>` and the like. */
    QString with(QString text) const
    {
        for (const auto &[key, id] : ids_) text.replace(u'<' + key + u'>', id);
        return text;
    }

    std::unique_ptr<Account> member_;
    std::unique_ptr<Account> administrator_;
    std::map<QString, QString> ids_;
};

QTEST_GUILESS_MAIN(PreviewNamesTest)
#include "tst_preview_names.moc"
