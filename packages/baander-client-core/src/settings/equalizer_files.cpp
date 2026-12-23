#include "baander/client/settings/equalizer_files.h"

#include "baander/client/base/text.h"
#include "baander/client/media/music_preferences.h"
#include "baander/client/settings/equalizer.h"

#include <algorithm>
#include <array>
#include <limits>
#include <optional>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr const char *kFormat = "baander-eq-profile";
constexpr std::size_t kLargestFile = 64 * 1024;
constexpr std::size_t kLargestSettings = 16 * 1024;
constexpr std::string_view kByteOrderMark = "\xEF\xBB\xBF";
constexpr std::array<std::string_view, 8> kIcons{"headphones", "speakers", "hifi-speaker", "wireless-speaker", "car", "tv", "monitor", "custom"};
constexpr std::array<std::string_view, 5> kDocumentMembers{"format", "schemaVersion", "name", "icon", "settings"};

std::unexpected<Failure> refused(std::string sentence)
{
    return std::unexpected(failure("profile_invalid", std::move(sentence)));
}

/** Settings as a file may carry them: none, those of an older client, or complete ones. */
std::expected<Json, Failure> exchangeable(const Json &settings)
{
    if (settings.isArray() && settings.empty()) return settings;
    if (!settings.isObject()) return refused("Profile settings must be an object.");
    if (settings.dump().size() > kLargestSettings) return refused("Profile settings exceed 16 KiB.");
    if (settings.contains("schemaVersion")) {
        if (auto problem = settingsProblem(settings)) return std::unexpected(std::move(*problem));
    }
    return settings;
}

/** A decimal number without an exponent. One that no double can hold is infinite. */
std::optional<double> decimal(std::string_view text)
{
    const bool negative = text.starts_with('-');
    if (negative || text.starts_with('+')) text.remove_prefix(1);
    const auto isDigit = [](char c) { return c >= '0' && c <= '9'; };
    if (!std::ranges::all_of(text, [&](char c) { return isDigit(c) || c == '.'; })) return std::nullopt;
    if (std::ranges::count(text, '.') > 1 || std::ranges::none_of(text, isDigit)) return std::nullopt;
    const std::string_view whole = text.substr(0, text.find('.'));
    const std::string_view digits = whole.substr(std::min(whole.find_first_not_of('0'), whole.size()));
    std::string number(digits.empty() ? "0" : digits);
    if (const auto point = text.find('.'); point != std::string_view::npos && point + 1 < text.size()) number += text.substr(point);
    const auto value = Json::parse(number);
    const double size = value ? value->number() : std::numeric_limits<double>::infinity();
    return negative ? -size : size;
}

std::vector<std::string_view> wordsOf(std::string_view text)
{
    std::vector<std::string_view> words;
    constexpr std::string_view kSpace = " \t\r\v\f";
    while (true) {
        text.remove_prefix(std::min(text.find_first_not_of(kSpace), text.size()));
        if (text.empty()) return words;
        const auto end = std::min(text.find_first_of(kSpace), text.size());
        words.push_back(text.substr(0, end));
        text.remove_prefix(end);
    }
}

/** The numbers in the places of `#`, when all other words are those of the pattern. */
std::optional<std::vector<double>> numbersIn(const std::vector<std::string_view> &words, const std::vector<std::string_view> &pattern)
{
    if (words.size() != pattern.size()) return std::nullopt;
    std::vector<double> numbers;
    for (std::size_t i = 0; i < words.size(); ++i) {
        if (pattern[i] == "#") {
            const auto number = decimal(words[i]);
            if (!number) return std::nullopt;
            numbers.push_back(*number);
        } else if (pattern[i] != "*" && !equalsIgnoringCase(words[i], pattern[i])) {
            return std::nullopt;
        }
    }
    return numbers;
}

std::optional<FilterShape> shapeOf(std::string_view alias)
{
    const auto isOne = [alias](std::string_view name) { return equalsIgnoringCase(alias, name); };
    if (isOne("PK") || isOne("PEQ")) return FilterShape::Peaking;
    if (isOne("LS") || isOne("LSC")) return FilterShape::LowShelf;
    if (isOne("HS") || isOne("HSC")) return FilterShape::HighShelf;
    return std::nullopt;
}

const char *aliasOf(FilterShape shape)
{
    switch (shape) {
    case FilterShape::Peaking: return "PK";
    case FilterShape::LowShelf: return "LSC";
    case FilterShape::HighShelf: return "HSC";
    }
    return "";
}

/** Reads the lines of a correction one after the other. */
class CorrectionReader
{
public:
    CorrectionReader() { settings_.equalizerMode = EqualizerMode::Parametric; }

    /** Why the line cannot be read, or nothing. */
    const char *read(std::string_view line)
    {
        line = trimmed(line.substr(0, line.find('#')));
        if (line.empty()) return nullptr;
        const auto colon = line.find(':');
        const std::string_view name = line.substr(0, colon);
        if (colon == std::string_view::npos || name.empty() || trimmed(name) != name) return kUnknown;
        const std::vector<std::string_view> command = wordsOf(name);
        const std::vector<std::string_view> words = wordsOf(line.substr(colon + 1));
        if (command.size() == 1 && equalsIgnoringCase(command[0], "Preamp")) {
            if (const auto numbers = numbersIn(words, {"#", "dB"})) return readPreamp(numbers->front());
        }
        const bool numbered = command.size() == 2 && std::ranges::all_of(command[1], [](char c) { return c >= '0' && c <= '9'; });
        if ((command.size() == 1 || numbered) && equalsIgnoringCase(command[0], "Filter")) {
            if (const auto numbers = numbersIn(words, {"*", "*", "Fc", "#", "Hz", "Gain", "#", "dB", "Q", "#"})) return readFilter(words, *numbers);
        }
        return kUnknown;
    }

    bool isEmpty() const { return !hasPreamp_ && settings_.filters.empty(); }
    const AudioPreferences &settings() const { return settings_; }

private:
    static constexpr const char *kUnknown = "Unsupported correction command. Use PK/PEQ, LS/LSC or HS/HSC with Fc, Gain and Q.";

    const char *readPreamp(double value)
    {
        if (hasPreamp_) return "Multiple preamps are not supported.";
        if (value < -24 || value > 24) return "Preamp must be between -24 and 24 dB.";
        hasPreamp_ = true;
        settings_.preampDb = value;
        return nullptr;
    }

    const char *readFilter(const std::vector<std::string_view> &words, const std::vector<double> &numbers)
    {
        const auto shape = shapeOf(words[1]);
        const bool enabled = equalsIgnoringCase(words[0], "ON");
        if (!shape || (!enabled && !equalsIgnoringCase(words[0], "OFF"))) return kUnknown;
        const EqualizerFilter filter{.enabled = enabled, .shape = *shape, .frequency = numbers[0], .gain = numbers[1], .q = numbers[2]};
        if (filter.frequency < 20 || filter.frequency > 20'000) return "Frequency must be between 20 and 20000 Hz.";
        if (filter.gain < -24 || filter.gain > 24) return "Gain must be between -24 and 24 dB.";
        if (filter.q < 0.1 || filter.q > 20) return "Q must be between 0.1 and 20.";
        if (settings_.filters.size() == AudioPreferences::kMostFilters) return "At most 15 filters are supported.";
        settings_.filters.push_back(filter);
        return nullptr;
    }

    AudioPreferences settings_;
    bool hasPreamp_ = false;
};

std::expected<EqualizerProfileFile, Failure> readBaanderFile(std::string_view text)
{
    const auto document = Json::parse(text);
    if (!document) return refused("The profile document is not valid JSON.");
    if ((*document)["format"].string() != kFormat || (*document)["schemaVersion"] != Json(1)) return refused("Unsupported Bånder profile document version.");
    const bool known = std::ranges::all_of(document->members(), [](const auto &member) { return std::ranges::contains(kDocumentMembers, member.first); });
    if (!known) return refused("Unsupported Bånder profile document fields.");
    const std::string icon = (*document)["icon"].string();
    if (!std::ranges::contains(kIcons, icon)) return refused("Invalid profile icon.");
    auto name = equalizerProfileName((*document)["name"].string());
    if (!name) return std::unexpected(std::move(name.error()));
    auto settings = exchangeable((*document)["settings"]);
    if (!settings) return std::unexpected(std::move(settings.error()));
    return EqualizerProfileFile{.name = std::move(*name), .icon = icon, .settings = std::move(*settings)};
}

} // namespace

std::expected<std::string, Failure> equalizerProfileName(std::string_view text)
{
    const std::string_view name = trimmed(text);
    if (name.empty() || characterCount(name) > 255) return refused("Profile name must contain 1–255 characters.");
    return std::string(name);
}

std::string equalizerProfileIcon(std::string_view name)
{
    return std::ranges::contains(kIcons, name) ? std::string(name) : "custom";
}

std::expected<std::string, Failure> baanderProfileFile(const Json &profile)
{
    auto name = equalizerProfileName(profile["name"].string());
    if (!name) return std::unexpected(std::move(name.error()));
    auto settings = exchangeable(profile.contains("payload") ? profile["payload"] : Json::object());
    if (!settings) return std::unexpected(std::move(settings.error()));
    return Json::object({
        {"format", kFormat},
        {"schemaVersion", 1},
        {"name", std::move(*name)},
        {"icon", equalizerProfileIcon(profile["icon"].string())},
        {"settings", std::move(*settings)},
    }).dump() + '\n';
}

std::expected<std::string, Failure> apoProfileFile(const Json &profile)
{
    const auto settings = profileSettings(profile["payload"], {});
    if (!settings || settings->equalizerMode != EqualizerMode::Parametric) {
        return refused("Text export requires a saved parametric correction. Use Bånder export for this profile.");
    }
    std::string name = profile["name"].string();
    std::ranges::replace_if(name, [](char c) { return c == '\r' || c == '\n'; }, ' ');
    std::string text = "# " + name + "\n# Input preamp and parametric filters only. Use Bånder format for the complete processing chain.\n";
    const auto number = [](double value) { return Json(value).dump(); };
    text += "Preamp: " + number(settings->preampDb) + " dB\n";
    for (std::size_t i = 0; i < settings->filters.size(); ++i) {
        const EqualizerFilter &filter = settings->filters[i];
        text += "Filter " + std::to_string(i + 1) + ": " + (filter.enabled ? "ON " : "OFF ") + aliasOf(filter.shape) + " Fc " + number(filter.frequency)
            + " Hz Gain " + number(filter.gain) + " dB Q " + number(filter.q) + '\n';
    }
    return text;
}

std::expected<EqualizerProfileFile, Failure> readProfileFile(std::string_view text, std::string_view nameWithoutOne)
{
    if (text.size() > kLargestFile) return refused("Profile file exceeds 64 KiB.");
    if (text.starts_with(kByteOrderMark)) text.remove_prefix(kByteOrderMark.size());
    const std::string_view content = trimmed(text);
    if (content.empty()) return refused("Profile file is empty.");
    if (content.starts_with('{') || content.starts_with('[')) return readBaanderFile(content);

    CorrectionReader reader;
    const std::vector<std::string_view> lines = split(text, '\n');
    for (std::size_t i = 0; i < lines.size(); ++i) {
        if (const char *problem = reader.read(lines[i])) return refused("Line " + std::to_string(i + 1) + ": " + problem);
    }
    if (reader.isEmpty()) return refused("The file contains no correction commands.");
    auto name = equalizerProfileName(trimmed(nameWithoutOne).empty() ? "Imported profile" : nameWithoutOne);
    if (!name) return std::unexpected(std::move(name.error()));
    return EqualizerProfileFile{.name = std::move(*name), .icon = "custom", .settings = reader.settings().toPayload()};
}

} // namespace baander::client
