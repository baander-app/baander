#include "baander/client/library/movie_edit.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <chrono>
#include <optional>

namespace baander::client {

namespace {

/** Nothing for a text that is no value of the field. */
using Read = std::optional<Json> (*)(const std::string &text);

struct Field
{
    std::string_view name;
    Read read;
    std::string_view refusal;
};

std::optional<Json> readText(const std::string &text)
{
    return Json(text);
}

std::optional<Json> readWhole(const std::string &text)
{
    const auto number = wholeNumber(text);
    return number ? std::optional(Json(*number)) : std::nullopt;
}

/** A person may leave out the digits on one side of the point, which JSON does not allow. */
std::optional<Json> readRating(const std::string &text)
{
    const auto point = std::min(text.find('.'), text.size());
    std::string whole = text.substr(0, point);
    std::string fraction = text.substr(std::min(point + 1, text.size()));
    const bool digits = std::ranges::all_of(whole + fraction, [](char character) { return character >= '0' && character <= '9'; });
    if (!digits || (whole + fraction).empty()) return std::nullopt;
    whole.erase(0, std::min(whole.find_first_not_of('0'), whole.size()));
    const auto rating = Json::parse((whole.empty() ? "0" : whole) + "." + (fraction.empty() ? "0" : fraction));
    return rating && rating->number(11) <= 10 ? rating : std::nullopt;
}

std::optional<Json> readDate(const std::string &text)
{
    const auto parts = split(text, '-');
    if (text.size() != 10 || parts.size() != 3 || parts[0].size() != 4 || parts[1].size() != 2) return std::nullopt;
    const auto year = wholeNumber(parts[0]);
    const auto month = wholeNumber(parts[1]);
    const auto day = wholeNumber(parts[2]);
    if (!year || !month || !day) return std::nullopt;
    const std::chrono::year_month_day date{std::chrono::year(static_cast<int>(*year)), std::chrono::month(static_cast<unsigned>(*month)),
                                           std::chrono::day(static_cast<unsigned>(*day))};
    return date.ok() ? std::optional(Json(text)) : std::nullopt;
}

constexpr std::array kFields{
    Field{"title", readText, "Title cannot be empty."},
    Field{"year", readWhole, "Year must be a whole number."},
    Field{"runtime", readWhole, "Runtime must be a whole number of minutes."},
    Field{"rating", readRating, "Rating must be a number from 0 to 10."},
    Field{"originalLanguage", readText, {}},
    Field{"releaseDate", readDate, "Release date must be a valid YYYY-MM-DD date."},
    Field{"summary", readText, {}},
    Field{"overview", readText, {}},
    Field{"tagline", readText, {}},
};

std::string textOf(const Json &value)
{
    if (value.isNull()) return {};
    const std::string text = value.isString() ? value.string() : value.dump();
    return std::string(trimmed(text));
}

} // namespace

std::expected<Json, Failure> movieChanges(const Json &movie, const Json &edited)
{
    Json changes = Json::object();
    Json cleared = Json::array();
    for (const Field &field : kFields) {
        if (!edited.contains(field.name)) continue;
        const std::string text = textOf(edited[field.name]);
        const bool isTitle = field.name == "title";
        if (!isTitle && text == textOf(movie[field.name])) continue;
        if (text.empty() && !isTitle) {
            cleared.append(field.name);
            continue;
        }
        const auto value = text.empty() ? std::nullopt : field.read(text);
        if (!value) return std::unexpected(failure("invalid_value", std::string(field.refusal)));
        if (text != textOf(movie[field.name])) changes.set(std::string(field.name), *value);
    }
    if (!cleared.empty()) changes.set("clearFields", std::move(cleared));
    return changes;
}

Json withArtwork(Json movie, std::string_view kind, Json url)
{
    const std::string field = std::string(kind) + "Url";
    movie.set(field, std::move(url));
    Json &locked = movie.member("lockedFields");
    if (!std::ranges::contains(locked.items(), Json(field))) locked.append(field);
    return movie;
}

} // namespace baander::client
