#include "baander/client/downloads/paths.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <array>

namespace baander::client {

namespace {

constexpr std::size_t kMaxStemBytes = 200;
constexpr std::string_view kPartSuffix = ".part";

bool isForbidden(char c)
{
    const auto byte = static_cast<unsigned char>(c);
    return byte < 0x20 || byte == 0x7f || std::string_view("<>:\"/\\|?*").contains(c);
}

/** The bytes of the white space character that the text begins with, 0 when it begins with another one. */
std::size_t whiteSpaceAt(std::string_view text)
{
    constexpr std::array<std::string_view, 9> kSpaces{" ", "\u0085", "\u00A0", "\u1680", "\u2028", "\u2029", "\u202F", "\u205F", "\u3000"};
    for (const std::string_view space : kSpaces) {
        if (text.starts_with(space)) return space.size();
    }
    // U+2000 to U+200A
    return text.size() >= 3 && text.starts_with("\xE2\x80") && static_cast<unsigned char>(text[2]) <= 0x8A ? 3 : 0;
}

/** The bytes at the start of the text that become one space in a name. */
std::size_t gapAt(std::string_view text)
{
    if (isForbidden(text.front())) return 1;
    if (text.starts_with("..")) return std::min(text.find_first_not_of('.'), text.size());
    return whiteSpaceAt(text);
}

std::string withoutEdges(std::string_view text)
{
    const std::size_t first = text.find_first_not_of(". ");
    if (first == std::string_view::npos) return {};
    return std::string(text.substr(first, text.find_last_not_of(". ") - first + 1));
}

/** Whether Windows takes the name for a device, which it does with any extension. */
bool isDevice(std::string_view name)
{
    const std::string base = lowered(trimmed(name.substr(0, name.find('.'))));
    if (base == "con" || base == "prn" || base == "aux" || base == "nul") return true;
    if (!base.starts_with("com") && !base.starts_with("lpt")) return false;
    const std::string_view number = std::string_view(base).substr(3);
    // The superscript digits of Latin-1 count too.
    return (number.size() == 1 && number[0] >= '1' && number[0] <= '9') || number == "\u00B9" || number == "\u00B2" || number == "\u00B3";
}

} // namespace

std::string downloadOrigin(const Url &url)
{
    return url.isHttp() && url == url.withoutUserInfo() ? url.origin() : std::string();
}

std::optional<DownloadAccount> downloadAccount(const Url &server, std::string_view userId)
{
    std::string origin = downloadOrigin(server);
    if (origin.empty() || !isServerId(userId)) return std::nullopt;
    return DownloadAccount{.serverOrigin = std::move(origin), .userId = std::string(userId)};
}

bool isServerId(std::string_view id)
{
    constexpr std::string_view kCharacters = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789_-";
    return !id.empty() && id.size() <= 128 && id.find_first_not_of(kCharacters) == std::string_view::npos;
}

bool isFileName(std::string_view name)
{
    return !name.empty() && std::ranges::none_of(name, isForbidden) && name.back() != '.' && name.back() != ' ';
}

std::string pathIn(std::string_view folder, std::string_view fileName)
{
    std::string path(folder);
    if (!path.ends_with('/')) path += '/';
    return path.append(fileName);
}

std::string_view extensionOf(std::string_view fileName)
{
    const std::size_t dot = fileName.rfind('.');
    return dot == std::string_view::npos ? std::string_view() : fileName.substr(dot + 1);
}

std::string mediaExtension(std::string_view fileName, bool original)
{
    constexpr std::array<std::string_view, 5> kKnown{"mp4", "m4v", "mov", "mkv", "webm"};
    const std::string extension = lowered(extensionOf(fileName));
    return original && std::ranges::contains(kKnown, extension) ? extension : std::string(kKnown.front());
}

std::string safeFileStem(const Files &files, std::string_view title)
{
    const std::string text = files.composed(title);
    std::string stem;
    bool gap = false;
    for (std::string_view rest = text; !rest.empty();) {
        if (const std::size_t length = gapAt(rest); length > 0) {
            gap = true;
            rest.remove_prefix(length);
            continue;
        }
        if (std::exchange(gap, false)) stem += ' ';
        stem += rest.front();
        rest.remove_prefix(1);
    }
    stem = withoutEdges(stem);
    if (stem.size() > kMaxStemBytes) {
        std::size_t end = kMaxStemBytes;
        const auto isContinuation = [&stem](std::size_t index) { return (static_cast<unsigned char>(stem[index]) & 0xC0) == 0x80; };
        while (isContinuation(end)) --end;
        stem = withoutEdges(std::string_view(stem).substr(0, end));
    }
    return stem.empty() || isDevice(stem) ? "download" : stem;
}

std::string chooseFileName(const Files &files, std::string_view folder, std::string_view title, std::string_view extension,
                           const UsedPaths &used)
{
    const std::string stem = safeFileStem(files, title);
    for (int copy = 1;; ++copy) {
        std::string name = stem;
        if (copy > 1) name += " (" + std::to_string(copy) + ')';
        name.append(".").append(extension);
        const std::string path = pathIn(folder, name);
        if (!used.contains(files.caseFolded(path)) && !files.exists(path) && !files.exists(path + std::string(kPartSuffix))) return name;
    }
}

} // namespace baander::client
