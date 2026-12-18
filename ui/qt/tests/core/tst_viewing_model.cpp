#include "core/viewing_model.h"

#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

QJsonObject parseObject(const QByteArray &json)
{
    return QJsonDocument::fromJson(json).object();
}

} // namespace

class ViewingModelTest : public QObject
{
    Q_OBJECT

private slots:
    void parsesViewingPageAndFormatsPositions()
    {
        const QJsonObject page = parseObject(R"({
            "data": {
                "items": [
                    {
                        "titleKind": "movie",
                        "titleId": "movie-arrival",
                        "videoId": "video-arrival",
                        "title": "Arrival",
                        "posterUrl": "/api/movies/arrival/poster",
                        "seriesTitle": null,
                        "seasonNumber": null,
                        "episodeNumber": null,
                        "positionSeconds": 2525,
                        "lastPlayedAt": "2026-12-17T20:00:00Z",
                        "expiresAt": null
                    },
                    {
                        "titleKind": "episode",
                        "titleId": "episode-pilot",
                        "videoId": "video-pilot",
                        "title": "Pilot",
                        "posterUrl": "/api/tv/episodes/pilot/still",
                        "seriesTitle": "Severance",
                        "seasonNumber": 2,
                        "episodeNumber": 3,
                        "positionSeconds": 42.4,
                        "lastPlayedAt": null,
                        "expiresAt": "2026-12-18T20:00:00Z"
                    },
                    {
                        "titleKind": "unknown",
                        "titleId": "ignored",
                        "videoId": "ignored"
                    }
                ],
                "nextOffset": 20,
                "expiresAt": "2026-12-18T20:00:00Z"
            }
        })");

        const ViewingPage parsed = parseViewingPage(page);
        QCOMPARE(parsed.items.size(), 2);
        QCOMPARE(parsed.nextOffset.value_or(-1), 20);
        QVERIFY(parsed.expiresAt.has_value());
        QVERIFY(parsed.items.at(0).isMovie());
        QVERIFY(parsed.items.at(0).isResumable());
        QCOMPARE(parsed.items.at(0).title, u"Arrival"_s);
        QCOMPARE(parsed.items.at(0).positionSeconds, 2525.0);
        QVERIFY(parsed.items.at(0).lastPlayedAt.has_value());
        QVERIFY(!parsed.items.at(0).expiresAt.has_value());
        QCOMPARE(parsed.items.at(0).episodeLabel(), QString());

        const ViewingItem &episode = parsed.items.at(1);
        QVERIFY(episode.isEpisode());
        QCOMPARE(episode.episodeLabel(), u"S02 E03"_s);
        QCOMPARE(episode.seriesTitle, u"Severance"_s);
        QCOMPARE(episode.positionSeconds, 42.4);
        QVERIFY(episode.expiresAt.has_value());

        QCOMPARE(formatMediaDuration(0), u"00:00"_s);
        QCOMPARE(formatMediaDuration(90), u"01:30"_s);
        QCOMPARE(formatMediaDuration(2525), u"42:05"_s);
        QCOMPARE(formatMediaDuration(3661), u"01:01:01"_s);
        QCOMPARE(formatMediaDuration(-1), u"—"_s);
    }

    void parsesMovieDetailAndUsesDefaultVersionPosition()
    {
        const QJsonObject movieEnvelope = parseObject(R"({
            "data": {
                "publicId": "movie-arrival",
                "title": "Arrival",
                "year": 2016,
                "overview": "A linguist learns an alien language.",
                "summary": "Short summary",
                "posterUrl": "/api/movies/arrival/poster",
                "backdropUrl": "/api/movies/arrival/backdrop",
                "runtime": 116,
                "rating": 7.6,
                "genres": [{"slug": "sci-fi", "name": "Science Fiction"}],
                "videos": [
                    {"publicId": "video-main", "duration": 6960, "positionSeconds": 4321,
                     "source": {"kind": "file", "format": null, "menu": false, "playable": true, "unavailableReason": null}},
                    {"publicId": "video-other", "duration": 6900, "positionSeconds": null,
                     "source": {"kind": "file", "format": null, "menu": false, "playable": true, "unavailableReason": null}}
                ],
                "defaultVideoPublicId": "video-main",
                "watched": false,
                "progress": 0.62,
                "libraryPublicId": "library-movies",
                "metadataSource": "tmdb"
            }
        })");

        const auto movie = parseMovieDetail(movieEnvelope);
        QVERIFY(movie.has_value());
        QCOMPARE(movie->title, u"Arrival"_s);
        QCOMPARE(movie->year.value_or(0), 2016);
        QCOMPARE(movie->runtime.value_or(0), 116);
        QCOMPARE(movie->genres.size(), 1);
        QCOMPARE(movie->genres.at(0).name, u"Science Fiction"_s);
        QCOMPARE(movie->videos.size(), 2);
        QCOMPARE(defaultVideoId(movie->defaultVideoPublicId, movie->videos), u"video-main"_s);
        QCOMPARE(movieResumeSeconds(*movie), 4321.0);
        QVERIFY(movie->videos.at(0).playable);
        QVERIFY(movie->videos.at(0).positionSeconds.has_value());

        Movie finished = *movie;
        finished.videos[0].positionSeconds = 0;
        QCOMPARE(movieResumeSeconds(finished), 0.0);

        const QJsonObject page = parseObject(R"({
            "data": [
                {"publicId": "movie-arrival", "title": "Arrival"},
                {"publicId": "movie-rounds", "title": "Rounding"}
            ]
        })");
        const QList<Movie> movies = parseMoviesPage(page);
        QCOMPARE(movies.size(), 2);
        QCOMPARE(movies.at(1).title, u"Rounding"_s);

        const QList<Credit> credits = parseCreditsPage(parseObject(R"({
            "data": [
                {"publicId": "credit-1", "personPublicId": "person-1", "name": "Amy Adams",
                 "profileUrl": "/api/people/1/profile",
                 "role": {"role": "cast", "job": "Actor", "characterName": "Louise Banks",
                          "department": "Acting", "creditedName": "Amy Adams", "billingOrder": 1}}
            ]
        })"));
        QCOMPARE(credits.size(), 1);
        QCOMPARE(credits.at(0).name, u"Amy Adams"_s);
        QCOMPARE(credits.at(0).characterName, u"Louise Banks"_s);
        QCOMPARE(credits.at(0).job, u"Actor"_s);
    }

    void seriesDetailOpensOnSeasonOfNextEpisode()
    {
        const auto series = parseSeriesDetail(parseObject(R"({
            "data": {
                "publicId": "series-severance",
                "name": "Severance",
                "overview": "Work-life balance, severed.",
                "posterUrl": "/api/tv/series/severance/poster",
                "backdropUrl": "/api/tv/series/severance/backdrop",
                "libraryPublicId": "library-tv",
                "metadataSource": "tvdb",
                "unseasonedCount": 2,
                "seasons": [
                    {"publicId": "season-3", "number": 3, "name": "Season 3", "ownedCount": 10, "totalCount": 10, "watchedCount": 0},
                    {"publicId": "season-1", "number": 1, "name": "Season 1", "ownedCount": 9, "totalCount": 9, "watchedCount": 9},
                    {"publicId": "season-2", "number": 2, "name": null, "ownedCount": 10, "totalCount": 10, "watchedCount": 4}
                ]
            }
        })"));
        QVERIFY(series.has_value());
        QCOMPARE(series->seasons.size(), 3);
        QCOMPARE(series->unseasonedCount, 2);

        ViewingItem next;
        next.titleKind = u"episode"_s;
        next.titleId = u"episode-s2e5"_s;
        next.seasonNumber = 2;
        next.episodeNumber = 5;
        QCOMPARE(initialSeriesSeasonPublicId(*series, next), u"season-2"_s);
        QCOMPARE(seasonPublicIdForNextEpisode(*series, next), u"season-2"_s);

        QCOMPARE(initialSeriesSeasonPublicId(*series, std::nullopt), u"season-1"_s);

        Series unseasoned;
        unseasoned.publicId = u"series-specials"_s;
        unseasoned.unseasonedCount = 3;
        QCOMPARE(initialSeriesSeasonPublicId(unseasoned, std::nullopt), u"unseasoned"_s);

        const QList<Episode> episodes = parseEpisodesPage(parseObject(R"({
            "data": [
                {"publicId": "ep-1", "name": "Good News", "seasonNumber": 1, "episodeNumber": 1,
                 "seasonPublicId": "season-1", "seriesPublicId": "series-severance",
                 "seriesName": "Severance", "watched": true, "progress": 1,
                 "defaultVideoPublicId": "video-ep-1", "videos": [
                    {"publicId": "video-ep-1", "duration": 3000, "positionSeconds": 0}
                 ]},
                {"publicId": "ep-5", "name": "Troy", "seasonNumber": 2, "episodeNumber": 5,
                 "seasonPublicId": "season-2", "seriesPublicId": "series-severance",
                 "seriesName": "Severance", "watched": false, "progress": 0.4,
                 "defaultVideoPublicId": "video-ep-5", "videos": [
                    {"publicId": "video-ep-5", "duration": 2800, "positionSeconds": 1200}
                 ]},
                {"publicId": "ep-special", "name": "Special", "seasonNumber": null, "episodeNumber": null,
                 "seasonPublicId": null, "seriesPublicId": "series-severance",
                 "seriesName": "Severance", "watched": false, "progress": null,
                 "defaultVideoPublicId": null, "videos": []}
            ]
        })"));
        QCOMPARE(episodes.size(), 3);
        const QList<Episode> seasonTwo = episodesForSeason(episodes, u"season-2"_s);
        QCOMPARE(seasonTwo.size(), 1);
        QCOMPARE(seasonTwo.at(0).name, u"Troy"_s);
        QCOMPARE(seasonTwo.at(0).episodeLabel(), u"S02 E05"_s);
        QCOMPARE(seasonTwo.at(0).resumeSeconds(), 1200.0);
        const QList<Episode> unseasonedEpisodes = episodesForSeason(episodes, u"unseasoned"_s);
        QCOMPARE(unseasonedEpisodes.size(), 1);
        QCOMPARE(unseasonedEpisodes.at(0).publicId, u"ep-special"_s);

        const QList<Series> page = parseSeriesPage(parseObject(R"({
            "data": [
                {"publicId": "series-severance", "name": "Severance"},
                {"publicId": "series-silo", "name": "Silo"}
            ]
        })"));
        QCOMPARE(page.size(), 2);
        QCOMPARE(page.at(1).name, u"Silo"_s);
    }
};

QTEST_GUILESS_MAIN(ViewingModelTest)
#include "tst_viewing_model.moc"
