#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/time.h"

#include <cstddef>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** A book or a podcast episode as the server describes it to a player. All times are seconds. */
struct SpokenItem
{
    struct File
    {
        std::string publicId;
        /** From the beginning of the item. */
        double start = 0;
        double duration = 0;

        friend bool operator==(const File &, const File &) = default;
    };

    struct Chapter
    {
        /** Empty when nothing names it. */
        std::string title;
        /** From the beginning of the item, whichever file it lies in. */
        double start = 0;
        double end = 0;

        friend bool operator==(const Chapter &, const Chapter &) = default;
    };

    /** A place in one of the files. */
    struct Place
    {
        std::size_t file = 0;
        /** From the beginning of the file. */
        double offset = 0;

        friend bool operator==(const Place &, const Place &) = default;
    };

    /** The part of the item that a chapter lasts. */
    struct Span
    {
        int index = 0;
        /** The chapter's title or its number; empty for an item without chapters. */
        std::string name;
        double start = 0;
        double end = 0;

        double length() const { return end - start; }

        friend bool operator==(const Span &, const Span &) = default;
    };

    std::string publicId;
    std::string title;
    /** The authors of a book, or the show of an episode. */
    std::string byline;
    std::string coverUrl;
    double duration = 0;
    /** In playing order, never empty. */
    std::vector<File> files;
    std::vector<Chapter> chapters;

    /** An episode is one file, which has the ID of the episode. The files of a book have IDs of their own. */
    bool isEpisode() const { return files.front().publicId == publicId; }

    /**
     * Where a time in the item lies. The end of a file is the beginning of the next one, and a time past the end is
     * the end of the last file.
     */
    Place placeAt(double seconds) const;
    double timeAt(const Place &place) const;

    /**
     * The chapter that a time lies in, or the whole item when it has no chapters. A chapter lasts until the next one
     * begins, and the first one begins with the item, so that every time lies in one.
     */
    Span chapterAt(double seconds) const;
    Span chapter(int index) const;
    std::string chapterName(int index) const;
    /** The beginning of the chapter, or of the one before while it has hardly begun. */
    double previousChapter(double seconds) const;
    /** Nothing in the last chapter. */
    std::optional<double> nextChapter(double seconds) const;

    friend bool operator==(const SpokenItem &, const SpokenItem &) = default;
};

/** The title of a chapter, or its number, from 1 on, when nothing names it. */
std::string chapterName(const std::string &title, int number);

/** The two skips that a player offers, in seconds. */
constexpr double kSkipBackSeconds = 15;
constexpr double kSkipForwardSeconds = 30;

constexpr double kSlowestSpeech = 0.5;
constexpr double kFastestSpeech = 3;
/** The nearest speed that a book or an episode can have: from 0.5 to 3 in steps of 0.05. */
double speechSpeed(double wanted);
/** The member's speed for the books and shows that have none of their own, from all of their settings. */
double defaultSpeechSpeed(const Json &settings);

/** Where play goes on after a pause: 3 seconds earlier after one minute, 10 after an hour and 20 after a day. */
double timeAfterPause(double seconds, milliseconds paused);

/** Where the server has an episode of a podcast. */
std::string episodePath(std::string_view publicId);
/** Where the server keeps what a member heard of a book or an episode. */
std::string listenedItemPath(const SpokenItem &item);
/** Where to read the item that playback media of the kind `spoken` names. */
std::string spokenItemPath(std::string_view publicId);
/** The item from the answer at that path; nothing without a file to play. */
std::optional<SpokenItem> spokenItemFrom(const Json &answer);

} // namespace baander::client
