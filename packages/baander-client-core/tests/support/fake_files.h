#pragma once

#include "baander/client/base/encoding.h"
#include "baander/client/base/sha256.h"
#include "baander/client/platform/files.h"

#include <algorithm>
#include <map>
#include <memory>
#include <set>
#include <string>
#include <utility>
#include <vector>

namespace baander::client::test {

/** Keeps files in memory. What a sink would write, the test writes into the file that is open. */
class FakeFiles final : public Files
{
public:
    struct Work
    {
        std::string path;
        /** Empty once it is answered or ended. */
        std::function<void(std::optional<std::string>)> done;
    };

    std::optional<std::int64_t> size(std::string_view path) const override
    {
        const auto found = contents.find(path);
        return found == contents.end() ? std::nullopt : std::optional(static_cast<std::int64_t>(found->second.size()));
    }
    bool exists(std::string_view path) const override { return contents.contains(path); }
    std::optional<std::int64_t> freeSpace(std::string_view) const override { return free; }

    bool createFolder(std::string_view folder) override
    {
        folders.insert(std::string(folder));
        return !readOnly;
    }
    bool canStoreIn(std::string_view) override { return !readOnly; }
    bool rename(std::string_view from, std::string_view to) override
    {
        if (readOnly || exists(to) || !exists(from)) return false;
        auto file = contents.extract(contents.find(from));
        file.key() = to;
        contents.insert(std::move(file));
        return true;
    }
    bool remove(std::string_view path) override
    {
        if (readOnly) return !exists(path);
        if (const auto found = contents.find(path); found != contents.end()) contents.erase(found);
        return true;
    }

    std::unique_ptr<FileWriter> writer() override { return std::make_unique<Writer>(*this); }
    std::unique_ptr<FileDigest> sha256(std::string_view path, std::function<void(std::optional<std::string>)> done) override
    {
        auto work = std::make_shared<Work>(std::string(path), std::move(done));
        digests.push_back(work);
        return std::make_unique<Digest>(std::move(work));
    }

    /** Composes the letters of the tests only. */
    std::string composed(std::string_view text) const override
    {
        std::string out(text);
        for (const auto &[apart, together] : {std::pair("e\u0301", "\u00E9"), std::pair("O\u0308", "\u00D6")}) {
            for (std::size_t at = 0; (at = out.find(apart, at)) != std::string::npos;) out.replace(at, std::string_view(apart).size(), together);
        }
        return out;
    }
    std::string caseFolded(std::string_view text) const override { return lowered(text); }

    /** Answers the digests that were asked for and not ended since. */
    void finishDigests()
    {
        for (const auto &work : std::exchange(digests, {})) {
            if (!work->done) continue;
            const auto found = contents.find(work->path);
            const auto done = std::exchange(work->done, nullptr);
            done(found == contents.end() ? std::nullopt : std::optional(hexEncode(client::sha256(found->second))));
        }
    }
    bool isHashing() const
    {
        return std::ranges::any_of(digests, [](const auto &work) { return work->done != nullptr; });
    }

    std::map<std::string, std::string, std::less<>> contents;
    std::set<std::string, std::less<>> folders;
    std::optional<std::int64_t> free;
    bool readOnly = false;
    /** The files that writers have open. */
    std::vector<std::string> open;
    std::vector<std::shared_ptr<Work>> digests;

private:
    struct Digest final : FileDigest
    {
        explicit Digest(std::shared_ptr<Work> started) : work(std::move(started)) {}
        ~Digest() override { work->done = nullptr; }
        std::shared_ptr<Work> work;
    };

    struct Writer final : FileWriter
    {
        explicit Writer(FakeFiles &owner) : files(owner) {}
        ~Writer() override { std::erase(files.open, path); }
        std::shared_ptr<HttpSink> sink() override { return body; }
        bool open(std::string_view opened, std::int64_t keptBytes) override
        {
            if (files.readOnly) return false;
            path = opened;
            files.contents[path].resize(static_cast<std::size_t>(keptBytes));
            files.open.push_back(path);
            return true;
        }

        FakeFiles &files;
        std::shared_ptr<HttpSink> body = std::make_shared<HttpSink>();
        std::string path;
    };
};

} // namespace baander::client::test
