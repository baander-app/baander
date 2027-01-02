#pragma once

#include "baander/client/base/json.h"

#include <compare>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

namespace baander::client {

/** Stands before a character of a section. The server and the engine count sections from 1 and characters from 0. */
struct BookPlace
{
    int section = 1;
    int character = 0;

    friend auto operator<=>(const BookPlace &, const BookPlace &) = default;
};

/** Nothing for a value that names no section. */
std::optional<BookPlace> readBookPlace(const Json &json);
Json toJson(const BookPlace &place);

/** A share of a book in whole percent, `38 %`. Only the end of the book is 100 %. */
std::string percentText(double share);
/** `The Road North, 38 %`, and the share alone before the first chapter. */
std::string placeName(const std::string &chapter, double progress);

/** The order of a book: its sections with their lengths, its chapters, and how far a place is. */
class BookOutline
{
public:
    struct Section
    {
        int length = 0;
        /** False for one that only a link leads to. It has no part in the shares. */
        bool isLinear = true;
        /** Whether the publisher laid it out as a page of its own size. */
        bool isFixed = false;
    };
    struct Chapter
    {
        std::string title;
        int depth = 0;
        /** Nothing for a heading that leads nowhere. */
        std::optional<BookPlace> place;
    };

    BookOutline() = default;
    /** Of a book as the server sends it by itself. */
    explicit BookOutline(const Json &book);

    const std::vector<Chapter> &chapters() const { return chapters_; }
    bool empty() const { return sections_.empty(); }
    /** Whether every page has a layout of its own, so that there is nothing to choose about the text. */
    bool isFixed() const;

    /** The share of the book before the place, from 0 to 1. */
    double shareOf(const BookPlace &place) const;
    /** The place that a share of the book lies at, as the engine finds it. */
    BookPlace placeAt(double share) const;
    /** The index of the innermost chapter that the place lies in. The contents of a book need not follow the order of its text. */
    std::optional<std::size_t> chapterAt(const BookPlace &place) const;
    /** The title of that chapter, empty before the first one. */
    std::string chapterTitle(const BookPlace &place) const;
    std::string nameOf(const BookPlace &place) const;

    /** Whether there is anything to search and to measure the time by. A book of pictures alone has a few characters in each section. */
    bool hasWords() const;
    /** Whether the place lies in a section that one comes to by reading on, and not only by a link. */
    bool isInOrder(const BookPlace &place) const;
    /** Whether the server calls the book read that somebody has seen up to `end`: all of its text in front of the back matter, or else its last page. */
    bool isReadAt(const BookPlace &end) const;
    /** Whether a look at these pages can become the place of the member. The end of the book and what only a link leads to cannot. */
    bool isPlaceToRead(const BookPlace &start, const BookPlace &end) const;

    /** How long the rest of the chapter behind `read` takes, or an empty text outside of a chapter, at its end, and without words. */
    std::string timeLeftText(std::optional<std::size_t> chapter, const BookPlace &read) const;

private:
    std::int64_t before(const BookPlace &place) const;

    std::vector<Section> sections_;
    std::vector<Chapter> chapters_;
    /** Where the notes, the index and the like begin, when the book says so. */
    std::optional<BookPlace> backMatter_;
    std::int64_t characters_ = 0;
    /** What somebody reads in a minute. */
    int pace_ = 0;
};

} // namespace baander::client
