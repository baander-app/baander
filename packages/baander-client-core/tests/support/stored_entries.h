#pragma once

#include "support/fake_storage.h"

#include <filesystem>
#include <fstream>
#include <iterator>

namespace baander::client::test {

/** The entries that a Qt client from before the core wrote for two invented accounts. */
inline FakeStorage storedByEarlierClient()
{
    FakeStorage storage;
    const std::filesystem::path root = BAANDER_STORED_ENTRIES;
    for (const auto &file : std::filesystem::recursive_directory_iterator(root)) {
        if (!file.is_regular_file()) continue;
        std::ifstream stream(file.path(), std::ios::binary);
        storage.entries.emplace(file.path().lexically_relative(root).generic_string(),
                                std::string(std::istreambuf_iterator<char>(stream), {}));
    }
    return storage;
}

} // namespace baander::client::test
