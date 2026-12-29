#include "baander/client/library/music_comparison.h"
#include "baander/client/library/music_match.h"

#include "support/live_fixture.h"
#include "support/print.h"

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

/** An album with a locked title, a duet whose credits split an artist, and a track on either side that has no counterpart. */
Json album()
{
    return json(R"({
        "type": "album", "publicId": "a1", "candidateId": "rel-1",
        "fields": [
            {"key": "title", "field": "title", "current": "Blue Long", "proposed": "Blue", "ticked": false, "locked": true, "changes": true},
            {"key": "year", "field": "year", "current": 1970, "proposed": 1971, "ticked": false, "locked": false, "changes": true},
            {"key": "genres", "field": "genres", "current": null, "proposed": ["Folk", "Pop"], "ticked": true, "locked": false, "changes": true},
            {"key": "label", "field": "label", "current": "Reprise", "proposed": "Reprise", "ticked": true, "locked": false, "changes": false}
        ],
        "credits": null,
        "tracks": [
            {"song": {"publicId": "s1", "title": "Duet", "disc": 1, "track": 1, "lengthSeconds": 213.4},
             "release": {"disc": 1, "number": "1", "title": "Duet", "lengthMs": 65000},
             "fields": [{"key": "s1:mbid", "field": "mbid", "current": null, "proposed": "rec-1", "ticked": true, "locked": false, "changes": true},
                        {"key": "s1:title", "field": "title", "current": "Duet", "proposed": "Duet", "ticked": false, "locked": false, "changes": false}],
             "credits": {"key": "s1:credits", "ticked": true, "changes": true,
                "current": [{"artistPublicId": "both", "artistName": "Joni, James", "role": "primary", "creditedName": "Joni, James"}],
                "proposed": [{"role": "primary", "creditedName": "J. Mitchell", "artist": {"publicId": "joni", "name": "Joni", "takesId": true}},
                             {"role": "featured", "creditedName": "James", "artist": {"publicId": null, "name": "James", "takesId": false}}]}},
            {"song": {"publicId": "s2", "title": "Solo", "disc": 2, "track": 1, "lengthSeconds": 60},
             "release": {"disc": 2, "number": "A1", "title": "Solo", "lengthMs": null}, "fields": [], "credits": null},
            {"song": null, "release": {"disc": 1, "number": "3", "title": "Missing", "lengthMs": 5000}, "fields": [], "credits": null},
            {"song": {"publicId": "s4", "title": "Demo", "disc": 1, "track": null, "lengthSeconds": 95}, "release": null,
             "fields": [{"key": "s4:title", "field": "title", "current": "Demo", "proposed": null, "ticked": true, "locked": false, "changes": true}], "credits": null}
        ],
        "artistActions": [
            {"kind": "merge", "artistPublicId": "both", "artistName": "Joni, James", "target": {"publicId": "joni", "name": "Joni"}, "requiredRows": ["s1:credits"], "ticked": true},
            {"kind": "remove", "artistPublicId": "old", "artistName": "Old", "target": null, "requiredRows": [], "ticked": false}
        ]
    })");
}

Json data(Json value) { return Json::object({{"data", std::move(value)}}); }

/** What a list of rows shows, one line for each. */
std::vector<std::string> lines(const Json &rows)
{
    const auto side = [](const Json &of) { return of.isNull() ? "none" : of["position"].string() + " " + of["title"].string() + " " + of["length"].string(); };
    std::vector<std::string> shown;
    for (const Json &row : rows.items()) {
        const std::string kind = row["kind"].string();
        if (kind == "track") shown.push_back(side(row["song"]) + " > " + side(row["release"]));
        else if (kind == "change") shown.push_back(row["label"].string() + ": " + row["current"].string() + " > " + row["proposed"].string() + " [" + row["tag"].string() + "]");
        else if (kind == "heads") shown.push_back(row["left"].string() + " | " + row["right"].string());
        else shown.push_back(kind + ": " + row["text"].string());
    }
    return shown;
}

struct Fixture : test::LiveFixture
{
    void open(const char *type = "album")
    {
        match.open(type, "a/1", "Blue", "Joni");
        clock.settle();
    }
    void pick()
    {
        match.pick("rel-1");
        clock.settle();
    }
    void compared(const Json &comparison)
    {
        pick();
        http.last().answer(200, data(comparison));
    }
    std::string asked() { return http.last().request.method + ' ' + http.last().target().substr(std::string_view("https://music.baander.app/api/admin/metadata/match/").size()); }
    void refuse(int status, const char *reason, const char *message = "")
    {
        http.last().answer(status, Json::object({{"error", Json::object({{"message", message}, {"details", Json::object({{"reason", reason}})}})}}));
    }
    void apply()
    {
        CHECK(match.apply([this](std::expected<Json, Failure> result) { applied.push_back(std::move(result)); }));
        clock.settle();
    }

    MusicMatch match{clock.loop, api};
    std::vector<std::expected<Json, Failure>> applied;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "an item is searched by its tags first and then by what the person enters")
{
    open();
    CHECK(asked() == "GET album/a%2F1/candidates");
    CHECK(match.state().searching);
    http.last().answer(200, data(json(R"({"title": "Blue!", "artist": null, "candidates": []})")));
    CHECK(match.state().title == "Blue!");
    CHECK(match.state().artist.empty());
    CHECK(toJson(match.state())["nothingFound"] == Json("No MusicBrainz release matches “Blue!”. Edit the title or artist below and search again."));

    match.search(" Blue ", " Joni ");
    match.search("Other", "");
    clock.settle();
    CHECK(http.count() == 2);
    CHECK(asked() == "GET album/a%2F1/candidates?artist=Joni&title=Blue");
    http.last().answer(200, data(json(R"({"title": "Blue", "artist": "Joni", "candidates": [{"id": "rel-1", "title": "Blue", "score": 99.5}]})")));
    CHECK(toJson(match.state())["nothingFound"] == Json(""));
    CHECK(match.state().candidates == json(R"([{"id": "rel-1", "text": "Blue", "details": "", "score": "100"}])"));
}

TEST_CASE_FIXTURE(Fixture, "an artist has a name only")
{
    open("artist");
    http.last().answer(200, data(json(R"({"title": "Joni", "candidates": []})")));
    CHECK(toJson(match.state())["nothingFound"] == Json("No MusicBrainz artist matches “Joni”. Edit the name below and search again."));
    match.search("Mitchell", "ignored");
    clock.settle();
    CHECK(asked() == "GET artist/a%2F1/candidates?title=Mitchell");
}

TEST_CASE("candidates are told apart by their facts")
{
    const Json release = musicCandidates("album", json(R"([{"id": "r", "title": "Blue", "disambiguation": "mono", "artistCredit": "Joni", "date": "1971-06-22",
        "country": "US", "status": "Official", "trackCount": 1, "mediumCount": 2, "labels": ["Reprise", "WEA"], "catalogNumbers": ["MS 2038"],
        "formats": ["LP"], "barcode": "123", "releaseGroupType": "Album", "hasFrontCover": true, "namedBy": "file_barcode", "score": null}])"));
    CHECK(release.at(0)["text"] == Json("Blue (mono)"));
    CHECK(release.at(0)["score"] == Json("—"));
    CHECK(release.at(0)["details"]
          == Json("Joni · 1971-06-22 · US · Official · 1 track, 2 media · Reprise, WEA · MS 2038 · LP · Barcode 123 · Album · Front cover\nBarcode in the files"));

    const Json recording = musicCandidates("song", json(R"([{"title": "Carey", "artistCredit": "Joni", "lengthMs": 182900, "namedBy": "file_id", "releases": [
        {"title": "Blue", "date": "1971", "trackCount": 10}, {"title": "Hits", "country": "US"}, {"title": "Live", "trackCount": 0}, {"title": "4"}, {"title": "5"}]}])"));
    CHECK(recording.at(0)["details"] == Json("Joni · 3:03\nBlue · 1971 · 10 tracks\nHits · US\nLive\nand 2 more releases\nID in the files"));

    const auto life = [](const char *artist) { return musicCandidates("artist", Json::array({json(artist)})).at(0)["details"].string(); };
    CHECK(life(R"({"lifeSpanBegin": "1943-11-07", "type": "Person", "country": "CA", "sortName": "Mitchell, Joni"})") == "1943–present · Person · CA · Sort: Mitchell, Joni");
    CHECK(life(R"({"lifeSpanBegin": "1960", "lifeSpanEnd": "1970-04-10", "ended": true})") == "1960–1970");
    CHECK(life(R"({"ended": true})") == "?–?");
    CHECK(life(R"({"name": "x"})").empty());
}

TEST_CASE("a comparison is one list with the changes under their track")
{
    CHECK(lines(comparisonRows(album())) == std::vector<std::string>{
        "section: Album",
        "Current | MusicBrainz",
        "Title: Blue Long > Blue [Locked]",
        "Year: 1970 > 1971 []",
        "Genres: None > Folk, Pop []",
        "Label: Reprise > Reprise [Unchanged]",
        "section: Tracks",
        "note: 2 paired tracks · 1 not in your library · 1 file without a track. Only paired tracks are written.",
        "Your files | MusicBrainz",
        "1.1 Duet 3:33 > 1.1 Duet 1:05",
        "Recording ID: None > rec-1 []",
        "Artist credits: Joni, James · primary > Joni · primary · as “J. Mitchell” · takes the MusicBrainz ID\nJames · featured · new artist []",
        "2.1 Solo 1:00 > 2.A1 Solo —",
        "note: No changes",
        "none > 1.3 Missing 0:05",
        "1.— Demo 1:35 > none",
        "section: Artists merged or removed",
        "action: Merge “Joni, James” into Joni",
        "action: Remove “Old”",
    });
    const Json rows = comparisonRows(album());
    CHECK(rows.at(10)["name"] == Json("Recording ID for “Duet”"));
    CHECK(rows.at(10)["mono"] == Json(true));
    CHECK(rows.at(10)["ofTrack"] == Json(true));
    CHECK(rows.at(17)["key"] == Json("artist:both"));
    CHECK(comparisonRows(Json()).empty());

    Json cover = json(R"({"type": "song", "fields": [{"key": "cover", "field": "cover", "current": true, "proposed": true, "changes": true},
                                                     {"key": "mbid", "field": "mbid", "current": "", "proposed": "m"}]})");
    CHECK(lines(comparisonRows(cover)) == std::vector<std::string>{"section: Song", "Current | MusicBrainz", "Cover: Current cover > Front cover from MusicBrainz []",
                                                                   "Recording ID: None > m [Unchanged]"});
}

TEST_CASE_FIXTURE(Fixture, "an apply writes the ticked changes with the values they showed")
{
    open();
    int rowReports = 0;
    const Connection connection = match.rowsChanged.connect([&rowReports] { ++rowReports; });
    compared(album());
    CHECK(http.at(1).target().ends_with("album/a%2F1/comparison?candidate=rel-1"));
    CHECK(match.state().artistActions == std::vector<std::string>{"artist:both", "artist:old"});
    CHECK(match.state().notice.empty());

    match.tick("year", true);
    match.tick("title", true);
    match.tick("s4:title", true);
    SUBCASE("with a merge that its credits allow")
    {
        apply();
        CHECK(asked() == "POST album/a%2F1/apply");
        CHECK(http.last().json() == json(R"({"candidate": "rel-1",
            "fields": [{"key": "year", "current": 1970}, {"key": "genres", "current": null}, {"key": "s1:mbid", "current": null}],
            "credits": [{"key": "s1:credits", "current": [{"artistPublicId": "both", "role": "primary", "creditedName": "Joni, James"}]}],
            "artistActions": ["both"], "keptArtists": ["old"]})"));
    }
    SUBCASE("without the merge once its credits are not written")
    {
        match.tick("s1:credits", false);
        CHECK(match.state().artistActions == std::vector<std::string>{"artist:old"});
        apply();
        CHECK(http.last().json()["credits"].empty());
        CHECK(http.last().json()["artistActions"].empty());
        CHECK(http.last().json()["keptArtists"] == Json::array({"both", "old"}));
    }
    CHECK_FALSE(match.apply([](const auto &) {}));
    CHECK(rowReports == 1);

    http.last().answer(200, data(json(R"({"fields": ["mbid", "genres"], "creditsChanged": true, "songsChanged": 26, "mergedArtists": ["a", "b"], "removedArtists": ["c"]})")));
    REQUIRE(applied.size() == 1);
    CHECK((*applied[0])["message"] == Json("Matched with MusicBrainz: Release group ID, Genres, artist credits, 26 songs, 2 artists merged, 1 artist removed."));
    CHECK(matchOutcome("album", Json::object()) == "Matched with MusicBrainz; nothing needed to change.");
}

TEST_CASE_FIXTURE(Fixture, "a match on an old choice asks to reload, and the new comparison names what changed")
{
    open();
    compared(album());
    match.tick("year", true);
    apply();
    refuse(409, "match_stale");
    CHECK(match.state().stale);
    CHECK(match.state().applyError == "This item changed since you opened the comparison. Nothing was written."
                                       " Reload the comparison to see what changed; every tick goes back to its default.");
    CHECK_FALSE(applied.at(0).has_value());

    Json next = album();
    next.member("fields").mutableItems()[1].set("current", 1969);
    next.member("tracks").mutableItems()[0].member("fields").mutableItems()[0].set("current", "rec-old");
    match.compare();
    clock.settle();
    CHECK_FALSE(match.state().stale);
    CHECK(match.state().applyError.empty());
    http.last().answer(200, data(next));
    CHECK(match.state().ticks.at("year") == false);
    CHECK(match.state().notice == "This item changed since you opened the comparison. Every tick is back to its default."
                                  " Changed since then: Year, Recording ID for “Duet”.");
}

TEST_CASE_FIXTURE(Fixture, "a refused match says why")
{
    open();
    compared(album());
    const auto refusal = [this](int status, const char *reason, const char *message = "") {
        apply();
        refuse(status, reason, message);
        return match.state().applyError;
    };
    CHECK(refusal(409, "match_busy") == "Another change to this item was being saved at the same time. Nothing was written; apply again.");
    CHECK_FALSE(match.state().stale);
    CHECK(refusal(409, "cover_refused") == "The Cover Art Archive refused the cover. Nothing was written; untick the cover to apply the rest.");
    CHECK(refusal(409, "musicbrainz_rejected") == "MusicBrainz rejected the request.");
    CHECK(refusal(409, "") == "The match could not be completed.");
    CHECK(refusal(409, "", "The rows are stale.") == "The rows are stale.");
    CHECK(match.state().stale);
    CHECK(refusal(404, "item_not_found") == "This item no longer exists. Close this dialog and reload the page.");
    CHECK(refusal(404, "candidate_not_found") == "MusicBrainz no longer has this candidate. Go back and search again.");
    CHECK(refusal(422, "", "Invalid.") == "The server did not accept the selection. Reload the page and match again.");
    CHECK(refusal(503, "") == "MusicBrainz is unavailable. Try again later.");
    CHECK(refusal(500, "") == "The match could not be applied.");
    CHECK(refusal(403, "", "Administrators only.") == "Administrators only.");
    apply();
    http.last().answer(429, *Json::parse(R"({"error": {"message": "Too many changes."}})"), {{"Retry-After", "7"}});
    CHECK(match.state().applyError == "Too many changes. Try again in 7 seconds.");
    apply();
    http.last().answer(503, {}, {{"Retry-After", "7"}});
    CHECK(match.state().applyError == "MusicBrainz is unavailable. Try again later.");
}

TEST_CASE_FIXTURE(Fixture, "a failed read can be asked for again")
{
    open();
    http.last().answer(500);
    CHECK(match.state().searchError == "The search failed. Try again.");
    match.search("", "");
    clock.settle();
    CHECK(asked() == "GET album/a%2F1/candidates");
    pick();
    http.last().answer(500);
    CHECK(match.state().comparisonError == "The comparison failed. Try again.");
    CHECK_FALSE(match.state().compared);
    match.compare();
    clock.settle();
    CHECK(http.count() == 4);
    CHECK(match.state().comparisonError.empty());
}

TEST_CASE_FIXTURE(Fixture, "a late answer does not show in another item")
{
    open();
    SUBCASE("a search")
    {
        match.open("song", "s1", "Carey", "Joni");
        CHECK(http.at(0).cancelled);
    }
    SUBCASE("a comparison")
    {
        pick();
        match.back();
        CHECK(http.at(1).cancelled);
        CHECK(match.state().candidate.empty());
        CHECK_FALSE(match.state().comparing);
    }
    SUBCASE("an apply, which still tells its caller")
    {
        compared(album());
        apply();
        match.close();
        match.open("album", "a/1", "Blue", "Joni");
        http.at(2).answer(409, {});
        CHECK(applied.size() == 1);
        CHECK(match.state().applyError.empty());
        CHECK(match.rows().empty());
    }
}
