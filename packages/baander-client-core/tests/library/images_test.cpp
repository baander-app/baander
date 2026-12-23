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
