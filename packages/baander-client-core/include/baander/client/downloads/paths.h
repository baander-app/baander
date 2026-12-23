#pragma once

#include "baander/client/base/url.h"
#include "baander/client/platform/files.h"

#include <functional>
#include <optional>
#include <set>
#include <string>
#include <string_view>

namespace baander::client {

/** A member of a server. Downloads and the progress made with them are kept apart by it. */
struct DownloadAccount
{
    std::string serverOrigin;
    /** The member's public id. */
    std::string userId;

    friend bool operator==(const DownloadAccount &, const DownloadAccount &) = default;
};

/** Nothing without an HTTP address and a public id. */
std::optional<DownloadAccount> downloadAccount(const Url &server, std::string_view userId);

/** The origin of an HTTP address without credentials, else empty. */
std::string downloadOrigin(const Url &url);

/** Whether an id of the server may name something here: 1 to 128 URL-safe characters. */
bool isServerId(std::string_view id);

/** Whether the text names a file inside a folder, with no way out of the folder on any system. */
bool isFileName(std::string_view name);
std::string pathIn(std::string_view folder, std::string_view fileName);
/** The part of a file name after its last dot. */
std::string_view extensionOf(std::string_view fileName);
/** The part before its last dot. */
std::string_view stemOf(std::string_view fileName);

/** The extension in lower case when it is that of a video container, else empty. */
std::string videoExtension(std::string_view fileName);

/**
 * A title or the stem of a name that the server gives, as a file name without extension, which Linux, macOS
 * and Windows accept. It is no hidden file and shows its characters in their order. It has at most 200
 * bytes, and so at most 200 UTF-16 units, of the 255 that file systems allow: the rest is for the number
 * of a duplicate, the extension and `.part`.
 */
std::string safeFileStem(const Files &files, std::string_view title);

/** Paths in the form of Files::caseFolded, because macOS and Windows ignore case. A path that two entries have is there twice. */
using UsedPaths = std::multiset<std::string, std::less<>>;

/** A name for a title or a stem that nothing in the folder has and no path in `used`, with a number after a duplicate title. */
std::string chooseFileName(const Files &files, std::string_view folder, std::string_view title, std::string_view extension,
                           const UsedPaths &used);

} // namespace baander::client
