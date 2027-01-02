#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/library/page_geometry.h"
#include "baander/client/library/reader_pages.h"
#include "baander/client/library/wheel_turns.h"

#include <cstdint>
#include <functional>
#include <optional>
#include <vector>

namespace baander::client {

/** What the hands do with the words and the highlights under them. Points are those of the stage. */
class HandsOnWords
{
public:
    enum class Hold {
        /** The finger selects from now on. */
        Selects,
        /** It was told why it cannot, and does nothing more. */
        Refused,
        /** There is nothing to select here. */
        Nothing,
    };

    virtual ~HandsOnWords() = default;
    /** Begins a selection where a mouse was pressed and has begun to move, if it was on a word. */
    virtual bool dragFrom(const StagePoint &at) = 0;
    /** A finger has rested here. */
    virtual Hold holdAt(const StagePoint &at) = 0;
    virtual void selectTo(const StagePoint &at) = 0;
    virtual void endSelecting() = 0;
    /** Whether the tap was for the words, so that it does nothing else. */
    virtual bool tapAt(const StagePoint &at) = 0;
    struct ColumnOnPage
    {
        int page = 0;
        TextColumn column;
    };
    /** The column of text here, as far as the words of the page are known. */
    virtual std::optional<ColumnOnPage> columnAt(const StagePoint &at) const = 0;
};

/**
 * What a hand does on the pages of the reader: a finger turns or moves the page, and its tap at an edge does what the arrow
 * key of that side does. Two fingers zoom, a mouse moves the page, and a double tap fits the column of text under it to the
 * stage, zooms into a picture, and leads back. The wheel moves a page that is larger than the stage, turns one that is not, and
 * zooms with Ctrl. A mouse that is pressed on a word selects, and so does a finger that rests on one. Pages that scroll are
 * moved by the app under a finger, and by this under a mouse or the wheel.
 *
 * On text that is read in the place of the pages a finger only turns, by a tap at an edge or a swipe, and every other tap
 * counts at once. The app scrolls the text, and takes the finger away for it.
 *
 * Points are those of the stage, and `time` is the time of the event on any clock.
 */
class ReaderHands
{
public:
    /** `pages` answers with the pages that are open, `words` with what is on them, or with null, and `isText` whether text has their place. */
    ReaderHands(Loop &loop, std::function<ReaderPages &()> pages, std::function<HandsOnWords *()> words = {}, std::function<bool()> isText = {});

    /** A finger or the left button of a mouse goes down. Each finger has its own id. */
    void down(std::int64_t id, const StagePoint &at, bool isMouse);
    void moved(std::int64_t id, const StagePoint &at, milliseconds time);
    void up(std::int64_t id, const StagePoint &at, milliseconds time);
    /** The system has taken the finger away, as for a gesture of its own. */
    void cancelled(std::int64_t id);
    /**
     * How far the wheel went down and to the right, in points. With `zooms`, as with Ctrl held, it zooms at the pointer. An app
     * that knows no time of the event leaves it out, and it happens now.
     */
    void wheel(const StagePoint &at, double right, double down, bool zooms, std::optional<milliseconds> time = std::nullopt);
    void reset();

    /** A finger has tapped once, and no second tap has followed: the controls of the reader come or go. */
    Signal<> tapped;
    /** A finger has rested on the page for so long that it means its words. */
    Signal<> held;

private:
    enum class Kind { None, Press, Move, Swipe, Pinch, Select };

    struct Finger
    {
        std::int64_t id = 0;
        StagePoint at;
    };
    struct Moment
    {
        StagePoint at;
        milliseconds time{0};
    };
    struct Gesture
    {
        Kind kind = Kind::None;
        /** Where it began; for a move, the last point. */
        StagePoint start{};
        bool isMouse = false;
        /** The finger has stayed longer than a tap does. */
        bool hasRested = false;
        /** The latest part of a swipe, which says how fast it is. */
        std::vector<Moment> trail{};
        /** Between the two fingers of a pinch as it began, and where the pages stood then. */
        double spread = 1;
        ReaderPages::Standing begun{};
    };

    Finger *find(std::int64_t id);
    void remove(std::int64_t id);
    /** What a press becomes once the hand has moved. A page with nothing left on that side turns under a finger. */
    Gesture dragged(const Gesture &press, const StagePoint &at);
    void follow(const StagePoint &at, milliseconds time);
    void tap(const StagePoint &at, milliseconds time, const Gesture &press);
    void hold();
    HandsOnWords *words() const { return words_ ? words_() : nullptr; }
    bool isText() const { return isText_ && isText_(); }

    Loop &loop_;
    std::function<ReaderPages &()> pages_;
    std::function<HandsOnWords *()> words_;
    std::function<bool()> isText_;
    std::vector<Finger> fingers_;
    Gesture gesture_;
    WheelTurns wheelTurns_;
    std::optional<Moment> lastTap_;
    /** A tap counts as a single one when the time for a second has passed. */
    Timer tapWait_;
    /** Until a finger that does not move has rested. */
    Timer holdWait_;
};

} // namespace baander::client
