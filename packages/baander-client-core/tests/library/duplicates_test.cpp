#include "baander/client/library/duplicates.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

const Json kAlbums = *Json::parse(R"([
    {"publicId": "a", "title": "Blue", "year": 1971, "label": "Reprise", "barcode": null, "artists": [{"name": "Joni"}, {"name": "James"}],
     "coverImage": {"publicId": "c/1"}},
    {"publicId": "b", "title": "Blue Remaster", "year": null, "artists": [], "coverImage": null},
    {"publicId": "c", "title": "Blue Live"}
])");

} // namespace

TEST_CASE("a group of duplicates says how sure the server is and which albums it means")
{
    Json group = Json::object({{"albumIds", Json::array({"a", "b"})}, {"confidence", 0.95}, {"albums", kAlbums}});
    describeDuplicates(group);
    CHECK(group["key"] == Json("a-b"));
    CHECK(group["confidenceText"] == Json("Very High (95%)"));
    CHECK(group["confidenceLevel"] == Json("veryHigh"));
    CHECK(group["albums"].at(0)["details"] == Json("1971 · Joni, James · Reprise"));
    CHECK(group["albums"].at(0)["coverUrl"] == Json("/api/images/c%2F1/file"));
    CHECK(group["albums"].at(1)["details"] == Json(""));
    CHECK(group["albums"].at(1)["coverUrl"] == Json(""));

    for (const auto &[confidence, text] : {std::pair(0.945, "High (95%)"), std::pair(0.85, "High (85%)"), std::pair(0.75, "Medium (75%)"),
                                           std::pair(0.5, "Low (50%)")}) {
        group.set("confidence", confidence);
        describeDuplicates(group);
        CHECK(group["confidenceText"] == Json(text));
    }
}

TEST_CASE("a merge joins the first other album into the kept one")
{
    CHECK(mergeChoice(kAlbums, "")["mergedId"].isNull());
    CHECK(mergeChoice(kAlbums, "")["outcome"] == Json(""));
    CHECK(mergeChoice(kAlbums, "")["albums"].at(0)["details"] == Json("1971 · Joni, James · Reprise"));

    const Json first = mergeChoice(kAlbums, "a");
    CHECK(first["mergedId"] == Json("b"));
    CHECK(first["outcome"] == Json("“Blue Remaster” is merged into “Blue” and then deleted. The other albums stay as they are."));
    CHECK(mergeChoice(kAlbums, "b")["mergedId"] == Json("a"));

    const Json pair = Json::array({kAlbums.at(0), kAlbums.at(1)});
    CHECK(mergeChoice(pair, "b")["outcome"] == Json("“Blue” is merged into “Blue Remaster” and then deleted."));
    CHECK(mergeChoice(Json::array({kAlbums.at(0)}), "a")["mergedId"].isNull());
}
