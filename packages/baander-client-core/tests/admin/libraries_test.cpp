#include "baander/client/admin/libraries.h"


#include "support/print.h"

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

} // namespace

TEST_CASE("a path that the server would refuse is refused")
{
    const auto problem = [](const char *path) {
        const auto checked = libraryPath(Json::object({{"path", path}}));
        return checked ? std::string() : checked.error().message;
    };
    CHECK(problem("") == "Library path cannot be empty.");
    CHECK(problem(" / ") == "Library path cannot be empty.");
    CHECK(problem("./") == "Library path cannot be empty.");
    CHECK(problem("srv/music") == "Library path must be absolute.");
    CHECK(problem("/srv/music/../secrets") == "Library path cannot contain directory traversal sequences.");
    CHECK(problem("/srv/music/") == "");
    CHECK(libraryPath(json(R"({"path": " /srv/music "})")) == json(R"({"path": "/srv/music"})"));

    CHECK((*checkedPath(json(R"({"valid": true, "resolvedPath": "/srv/music"})")))["resolvedPath"] == Json("/srv/music"));
    CHECK(checkedPath(json(R"({"valid": false, "error": "Path does not exist"})")).error().message == "Path does not exist");
    CHECK(checkedPath(json(R"({"valid": false, "error": null})")).error().message == "Invalid path");
}

TEST_CASE("a new library needs a name and a path")
{
    const char *refusal = "Name and path are required.";
    CHECK(newLibrary(json(R"({"name": " Films ", "path": " /srv/films ", "type": "movie", "slug": " "})"))
          == json(R"({"name": "Films", "path": "/srv/films", "type": "movie"})"));
    CHECK((*newLibrary(json(R"({"name": "Films", "path": "/srv/films", "type": "movie", "slug": " f "})")))["slug"] == Json("f"));
    CHECK(newLibrary(json(R"({"name": " ", "path": "/srv/films"})")).error().message == refusal);
    CHECK(newLibrary(json(R"({"name": "Films", "path": " "})")).error().message == refusal);
    CHECK(newLibrary(json(R"({"name": "Films", "path": "films"})")).error().message == "Library path must be absolute.");
}

TEST_CASE("a podcast library that the server keeps itself has no path, and every other one needs it")
{
    CHECK(newLibrary(json(R"({"name": " Podcasts ", "type": "podcast", "kept": true, "path": "/srv/left/from/before"})"))
          == json(R"({"name": "Podcasts", "type": "podcast", "kept": true})"));
    CHECK((*newLibrary(json(R"({"name": "Podcasts", "type": "podcast", "kept": true, "slug": "p"})")))["slug"] == Json("p"));
    CHECK(newLibrary(json(R"({"name": " ", "type": "podcast", "kept": true})")).error().message == "Name is required.");
    const char *refusal = "Name and path are required.";
    CHECK(newLibrary(json(R"({"name": "Podcasts", "type": "podcast", "kept": false})")).error().message == refusal);
    CHECK(newLibrary(json(R"({"name": "Films", "type": "movie", "kept": true})")).error().message == refusal);
    CHECK(newLibrary(json(R"({"name": "Podcasts", "type": "podcast", "kept": false, "path": "/srv/podcasts"})"))
          == json(R"({"name": "Podcasts", "type": "podcast", "path": "/srv/podcasts"})"));
}

TEST_CASE("a library is sorted by a whole number")
{
    const auto order = [](Json entered) { return changedLibrary(Json::object({{"name", " Films "}, {"sortOrder", std::move(entered)}})); };
    CHECK(order("7") == json(R"({"name": "Films", "sortOrder": 7})"));
    CHECK((*order(" 07 "))["sortOrder"] == Json(7));
    CHECK((*order("-1"))["sortOrder"] == Json(-1));
    CHECK((*order(" "))["sortOrder"] == Json(0));
    CHECK((*order(3))["sortOrder"] == Json(3));
    for (const char *entry : {"1.5", "one", "1 2", "-"}) CHECK(order(entry).error().message == "Sort order must be a whole number.");
    CHECK(changedLibrary(json(R"({"name": " ", "sortOrder": "1"})")).error().message == "Name is required.");
}

TEST_CASE("a refresh of a library changes only the fields that nobody has edited")
{
    const auto draft = [](const char *name, const char *place) {
        Json form = Json::object({{"library", json(R"({"name": "Films", "sortOrder": 1})")}, {"fresh", json(R"({"name": "Movies", "sortOrder": 4})")}});
        form.set("name", name);
        form.set("sortOrder", place);
        return libraryDraft(form);
    };
    CHECK(libraryDraft(json(R"({"library": {"name": "Films", "sortOrder": 1}})")) == json(R"({"name": "Films", "sortOrder": "1"})"));
    CHECK(draft("Films", "1") == json(R"({"name": "Movies", "sortOrder": "4"})"));
    CHECK(draft("Our films", "1") == json(R"({"name": "Our films", "sortOrder": "4"})"));
    CHECK(draft("", "9") == json(R"({"name": "", "sortOrder": "9"})"));
}

TEST_CASE("a library says what it holds and how its last scan went")
{
    const auto described = [](const char *type, const char *scan) {
        Json library = Json::object({{"type", type}, {"scanStatus", scan}});
        describeLibrary(library);
        return library;
    };
    CHECK(described("tv_show", "scanning") == json(R"({"type": "tv_show", "scanStatus": "scanning", "typeLabel": "tv show",
        "scanLabel": "Scanning", "scanning": true, "matched": true, "hasIntros": true, "placeText": "", "scanText": "Start a scan for .", "deletionText": "This will also remove all associated albums and songs. This action cannot be undone."})"));
    CHECK(described("movie", "failed")["scanLabel"] == Json("Failed"));
    CHECK(described("movie", "failed")["matched"] == Json(true));
    CHECK(described("movie", "failed")["hasIntros"] == Json(false));
    CHECK(described("music", "completed")["scanLabel"] == Json("Completed"));
    CHECK(described("music", "completed")["matched"] == Json(false));
    const auto place = [](const char *library) {
        Json one = json(library);
        describeLibrary(one);
        return one["placeText"].string();
    };
    CHECK(place(R"({"type": "podcast", "kept": false, "path": "/srv/podcasts"})") == "/srv/podcasts");
    CHECK(place(R"({"type": "podcast", "kept": true, "path": "/var/lib/baander/podcasts/x"})") == "Bånder gets the podcasts from their feeds");
    Json kept = json(R"({"name": "Podcasts", "type": "podcast", "kept": true})");
    describeLibrary(kept);
    CHECK(kept["scanText"] == Json("Start a scan for Podcasts. Bånder looks for new episodes of all its podcasts."));
    CHECK(kept["deletionText"] == Json("Its podcasts go with their episodes, their files and everybody's places in them. This action cannot be undone."));
    Json missing;
    describeLibrary(missing);
    CHECK(missing.isNull());

    Json scans = json(R"({"dispatched": 2, "skipped": 1})");
    describeScans(scans);
    CHECK(scans["message"] == Json("Scan dispatched for 2 libraries, 1 skipped (already scanning)"));
    scans = json(R"({"dispatched": 3, "skipped": 0})");
    describeScans(scans);
    CHECK(scans["message"] == Json("Scan dispatched for 3 libraries"));
}

TEST_CASE("the figures of a library are easy to read")
{
    Json stats = json(R"({"songs": 12345, "albums": 2, "artists": 1, "genres": 1, "totalSize": 1073741824, "totalDuration": 5400})");
    describeLibraryStats(stats);
    CHECK(stats["facts"].size() == 6);
    CHECK(stats["facts"].at(0) == json(R"({"code": "songs", "label": "Songs", "value": "12,345"})"));
    CHECK(stats["facts"].at(4)["value"] == Json("1.0 GB"));
    CHECK(stats["facts"].at(5)["value"] == Json("1h 30m"));
}
