#include "baander/client/admin/log_sources.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json source(const char *id, const char *kind, const char *service, const char *name, const char *status = "following")
{
    return Json::object({{"id", id}, {"node", "node1"}, {"kind", kind}, {"service", service}, {"name", name}, {"format", "text"},
                         {"size", 2048}, {"status", status}, {"available", true}, {"issues", Json::array()}});
}

} // namespace

TEST_CASE("sources are grouped by what they belong to and named for a person")
{
    Json container = source("source-00000001", "container", "app", "node1:container:0123456789abcdef");
    container.set("stream", "stderr");
    Json gone = source("source-00000002", "file", "nginx", "/var/log/nginx/access.log", "gap");
    gone.set("available", false);
    gone.set("retainedFrom", "2026-12-01T00:00:00Z");
    Json inventory = Json::object({
        {"items", Json::array({source("source-00000003", "gzip", "", "/var/log/0123456789abcdef0123/app.log.gz", "archived"), container, gone})},
        {"nodes", Json::array({Json::object({{"id", "node2"}, {"status", "unreachable"}})})},
        {"channels", Json::array({"app"})},
        {"coverage", Json::object({{"complete", false}, {"reasons", Json::array({"node2 is away", "node2 is away"})}})},
    });
    describeLogSources(inventory);

    CHECK(inventory["count"] == Json(3));
    CHECK(inventory["unavailableCount"] == Json(1));
    CHECK_FALSE(inventory["complete"].boolean());
    CHECK(inventory["channels"] == Json::array({"app"}));

    const Json &application = inventory["available"].at(0);
    CHECK(application["title"] == Json("Application container"));
    CHECK(application["sources"].at(0)["label"] == Json("Standard error 01234567"));
    CHECK(application["sources"].at(0)["summary"] == Json("Collecting logs"));
    const Json &files = inventory["available"].at(1);
    CHECK(files["title"] == Json("Log files"));
    CHECK(files["sources"].at(0)["label"] == Json("app.log.gz · Folder 01234567"));
    CHECK(files["sources"].at(0)["summary"] == Json("Compressed log · Retained archive"));
    CHECK(files["sources"].at(0)["description"].string().find("Size: 2.0 KB") != std::string::npos);

    const Json &absent = inventory["unavailable"].at(0);
    CHECK(absent["title"] == Json("Frontend web server"));
    CHECK(absent["sources"].at(0)["label"] == Json("access.log · ID 00000002"));
    CHECK(absent["sources"].at(0)["summary"] == Json("Log file · Unavailable · retained logs"));

    CHECK(inventory["issues"].at(0) == Json::object({{"title", "Source inventory"}, {"reasons", Json::array({"node2 is away"})}}));
    CHECK(inventory["issues"].at(1)["title"] == Json("Collection host: node2"));
}
