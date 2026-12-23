#pragma once

#include "baander/client/platform/http.h"

#include <cstdint>
#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** Writes the body of an answer into a file. Destroying it closes the file, after the block that is being written. */
class FileWriter
{
public:
    virtual ~FileWriter() = default;

    /** What a request names so that its body goes into the file, which is open by the time the body arrives. */
    virtual std::shared_ptr<HttpSink> sink() = 0;
    /** Opens the file, or creates it, and keeps this many of its bytes. The body follows them. */
    virtual bool open(std::string_view path, std::int64_t keptBytes) = 0;
};

/** The reading of a whole file. Destroying it ends the work, and no answer follows. */
class FileDigest
{
public:
    virtual ~FileDigest() = default;
};

/**
 * The files of the app's downloads. Folders are the app's own text and paths separate their parts with
 * `/`. An app has this only where files last: a system that may delete them at any time has none, and
 * its client offers no downloads.
 */
class Files
{
public:
    virtual ~Files() = default;

    /** The bytes a file has. Nothing when there is no file of this name. */
    virtual std::optional<std::int64_t> size(std::string_view path) const = 0;
    /** Whether the name is taken, by a file or by anything else. */
    virtual bool exists(std::string_view path) const = 0;
    /** Bytes this person may still store in a folder, which need not exist yet. Nothing when unknown. */
    virtual std::optional<std::int64_t> freeSpace(std::string_view folder) const = 0;

    /** Creates a folder with the ones above it. One that exists counts as created. */
    virtual bool createFolder(std::string_view folder) = 0;
    /** Stores a file in the folder and removes it: permissions alone do not show a read-only disk or a sandbox. */
    virtual bool canStoreIn(std::string_view folder) = 0;
    /** Fails when the new name is taken. */
    virtual bool rename(std::string_view from, std::string_view to) = 0;
    /** A file that does not exist counts as removed. */
    virtual bool remove(std::string_view path) = 0;

    virtual std::unique_ptr<FileWriter> writer() = 0;
    /**
     * Reads the file without holding up the loop. `done` runs on the loop's thread, never inside this
     * call, with the SHA-256 in lower-case hex, or nothing when the file cannot be read. It may destroy
     * its own digest.
     */
    virtual std::unique_ptr<FileDigest> sha256(std::string_view path, std::function<void(std::optional<std::string>)> done) = 0;

    /** Unicode's normalization form C of a text. */
    virtual std::string composed(std::string_view text) const = 0;
    /** The text as file systems that ignore case compare it. */
    virtual std::string caseFolded(std::string_view text) const = 0;
};

} // namespace baander::client
