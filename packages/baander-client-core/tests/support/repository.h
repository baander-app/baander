#pragma once

#include "baander/client/base/json.h"

#include <doctest/doctest.h>

#include <filesystem>
#include <fstream>
#include <iterator>
#include <optional>
#include <string>

namespace baander::client::test {

/** A file of `tests/Fixtures`, which the server and its clients share. Nothing when the package stands alone. */
inline std::optional<Json> repositoryFixture(const std::string &name)
{
    const std::filesystem::path fixtures = BAANDER_REPOSITORY_FIXTURES;
    if (!std::filesystem::is_directory(fixtures)) {
        MESSAGE("Not checked: ", name, " is missing, because the package is not in its repository.");
        return std::nullopt;
    }
    std::ifstream file(fixtures / name, std::ios::binary);
    REQUIRE_MESSAGE(file.is_open(), "No such fixture: ", name);
    auto json = Json::parse(std::string(std::istreambuf_iterator<char>(file), {}));
    REQUIRE(json);
    return json;
}

} // namespace baander::client::test
