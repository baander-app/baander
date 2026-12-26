#include "baander/client/library/images.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("only the server's own pictures need the member's credentials")
{
    CHECK(isMemberImage("/api/images/abc123/file?preset=thumb"));
    CHECK(isMemberImage("https://music.baander.app/api/images/abc123/file"));
    CHECK(isMemberImage("/api/videos/video-1/timeline-preview?party=party-1"));
    CHECK(isMemberImage("/api/albums/album-1/cover?preset=small"));
    CHECK_FALSE(isMemberImage("/api/albums/album-1"));
    CHECK_FALSE(isMemberImage("/api/videos/video-1/playback-information"));
    CHECK_FALSE(isMemberImage("https://cdn.baander.app/cover.jpg?from=/api/images/abc123"));
    CHECK_FALSE(isMemberImage("api/images/abc123"));
    CHECK_FALSE(isMemberImage("Notes on /api/images/abc123"));
    CHECK_FALSE(isMemberImage(""));
}

TEST_CASE("a cover is asked for in the smallest size that is wide enough")
{
    const std::string cover = "https://music.baander.app/api/images/abc123/file";
    CHECK(sizedImage(cover, 48) == cover + "?preset=thumb");
    CHECK(sizedImage(cover, 150) == cover + "?preset=thumb");
    CHECK(sizedImage(cover, 197) == cover + "?preset=small");
    CHECK(sizedImage("/api/albums/album-1/cover", 640) == "/api/albums/album-1/cover?preset=large");
    CHECK(sizedImage("/api/images/abc123/file?v=2", 400) == "/api/images/abc123/file?v=2&preset=medium");
    CHECK(sizedImage(cover, 1201) == cover);
    CHECK(sizedImage(cover, 0) == cover);
    CHECK(sizedImage(cover + "?preset=large", 48) == cover + "?preset=large");
    CHECK(sizedImage("/api/videos/video-1/timeline-preview", 48) == "/api/videos/video-1/timeline-preview");
    CHECK(sizedImage("https://cdn.baander.app/cover.jpg", 48) == "https://cdn.baander.app/cover.jpg");
}
