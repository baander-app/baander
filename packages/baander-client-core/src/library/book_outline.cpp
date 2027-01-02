#include "baander/client/library/book_outline.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <string_view>

namespace baander::client {

namespace {

/** In characters. One of Chinese, Japanese or Korean holds as much as several letters. */
constexpr int kLettersInAMinute = 1400;
constexpr int kIdeographsInAMinute = 500;
/** What a section of pictures has for each of them and for the spaces between them. */
constexpr int kCharactersOfPictures = 4;

/** `ja` of `ja-JP` */
std::string primaryLanguage(const std::string &tag)
{
    return lowered(std::string_view(tag).substr(0, tag.find_first_of("-_")));
}

} // namespace

std::optional<BookPlace> readBookPlace(const Json &json)
{
    const int section = intOf(json["section"]);
    const int character = intOf(json["character"]);
    return section > 0 && character >= 0 ? std::optional(BookPlace{.section = section, .character = character}) : std::nullopt;
}

Json toJson(const BookPlace &place)
{
    return Json::object({{"section", place.section}, {"character", place.character}});
}

std::string percentText(double share)
{
    // A share such as 0.29 is a little less than 29 hundredths.
    return std::to_string(static_cast<int>(std::floor(share * 100 + 1e-6))) + "\u00a0%";
}

std::string placeName(const std::string &chapter, double progress)
{
    return joinPresent({chapter, percentText(progress)}, ", ");
}

BookOutline::BookOutline(const Json &book)
{
    for (const Json &section : book["sections"].items()) {
        sections_.push_back({.length = intOf(section["length"]), .isLinear = section["linear"].boolean(true), .isFixed = section["size"].isArray()});
        if (sections_.back().isLinear) characters_ += sections_.back().length;
    }
    for (const Json &chapter : book["chapters"].items()) {
        chapters_.push_back({.title = chapter["title"].string(), .depth = intOf(chapter["depth"]), .place = readBookPlace(chapter["place"])});
    }
    backMatter_ = readBookPlace(book["backMatter"]);
    const bool isIdeographic = std::ranges::contains(std::to_array<std::string_view>({"zh", "ja", "ko"}), primaryLanguage(book["language"].string()));
    pace_ = isIdeographic ? kIdeographsInAMinute : kLettersInAMinute;
}

bool BookOutline::isFixed() const
{
    return !sections_.empty() && std::ranges::all_of(sections_, [](const Section &section) { return !section.isLinear || section.isFixed; });
}

bool BookOutline::hasWords() const
{
    return std::ranges::any_of(sections_, [](const Section &section) { return section.length > kCharactersOfPictures; });
}

std::int64_t BookOutline::before(const BookPlace &place) const
{
    std::int64_t count = 0;
    for (std::size_t index = 0; index < std::min(static_cast<std::size_t>(place.section), sections_.size()); ++index) {
        const Section &section = sections_[index];
        if (section.isLinear) count += static_cast<int>(index) + 1 < place.section ? section.length : std::min(place.character, section.length);
    }
    return count;
}

double BookOutline::shareOf(const BookPlace &place) const
{
    return static_cast<double>(before(place)) / static_cast<double>(std::max<std::int64_t>(1, characters_));
}

BookPlace BookOutline::placeAt(double share) const
{
    const double wanted = std::clamp(share, 0.0, 1.0) * static_cast<double>(characters_);
    BookPlace place;
    bool isFound = false;
    std::int64_t passed = 0;
    for (std::size_t index = 0; index < sections_.size(); ++index) {
        const Section &section = sections_[index];
        if (!section.isLinear) continue;
        if (isFound && (share <= 0 || static_cast<double>(passed) > wanted)) break;
        const int inside = static_cast<int>(std::floor(wanted - static_cast<double>(passed)));
        place = {.section = static_cast<int>(index) + 1, .character = std::clamp(inside, 0, std::max(0, section.length - 1))};
        isFound = true;
        passed += section.length;
    }
    return place;
}

std::optional<std::size_t> BookOutline::chapterAt(const BookPlace &place) const
{
    std::optional<std::size_t> found;
    for (std::size_t index = 0; index < chapters_.size(); ++index) {
        const auto &begin = chapters_[index].place;
        if (!begin || *begin > place) continue;
        if (!found || *begin >= *chapters_[*found].place) found = index;
    }
    return found;
}

std::string BookOutline::chapterTitle(const BookPlace &place) const
{
    const auto chapter = chapterAt(place);
    return chapter ? chapters_[*chapter].title : std::string();
}

std::string BookOutline::nameOf(const BookPlace &place) const
{
    return placeName(chapterTitle(place), shareOf(place));
}

bool BookOutline::isInOrder(const BookPlace &place) const
{
    const auto index = static_cast<std::size_t>(place.section - 1);
    return index < sections_.size() && sections_[index].isLinear;
}

bool BookOutline::isReadAt(const BookPlace &end) const
{
    if (!isInOrder(end)) return false;
    if (backMatter_ && isInOrder(*backMatter_)) return before(end) >= before(*backMatter_);
    // Empty documents behind the last words show nothing that one could reach.
    const auto last = std::ranges::find_if(sections_.rbegin(), sections_.rend(), [](const Section &section) { return section.isLinear && section.length > 0; });
    return last != sections_.rend() && end >= BookPlace{.section = static_cast<int>(sections_.rend() - last), .character = last->length};
}

bool BookOutline::isPlaceToRead(const BookPlace &start, const BookPlace &end) const
{
    return isInOrder(start) && !isReadAt(end);
}

std::string BookOutline::timeLeftText(std::optional<std::size_t> chapter, const BookPlace &read) const
{
    if (!hasWords() || !chapter || *chapter >= chapters_.size() || !chapters_[*chapter].place) return {};
    const std::int64_t start = before(*chapters_[*chapter].place);
    std::int64_t end = characters_;
    for (const Chapter &other : chapters_) {
        // Headings can share a place.
        const std::int64_t begin = other.place ? before(*other.place) : 0;
        if (begin > start) end = std::min(end, begin);
    }
    const std::int64_t left = end - before(read);
    if (left <= 0) return {};
    const double minutes = static_cast<double>(left) / pace_;
    if (minutes < 1) return "Less than a minute left in this chapter";
    const long whole = std::lround(minutes);
    return std::to_string(whole) + (whole == 1 ? " minute" : " minutes") + " left in this chapter";
}

} // namespace baander::client
