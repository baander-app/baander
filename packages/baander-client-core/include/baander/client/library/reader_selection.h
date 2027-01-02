#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/page_marks.h"
#include "baander/client/library/page_words.h"
#include "baander/client/library/reader_hands.h"
#include "baander/client/library/reader_pages.h"
#include "baander/client/library/word_selection.h"

#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

/** What a key does with the words of the pages: `enter`, `escape`, or a key that moves the word cursor. */
enum class WordKey { Enter, Escape, Right, Left, Down, Up, Home, End };
std::optional<WordKey> wordKeyOf(std::string_view name);

/**
 * What the member has selected on the shown pages: words, or a highlight whose bar is open. It has the word cursor of the
 * keyboard too, and what a screen reader is told of all this. A selection lies on one page and ends when that page leaves
 * the sight.
 */
class ReaderSelection final : public HandsOnWords
{
public:
    /** The first three outlive it. `hasText` says whether any page of the issue has words. */
    ReaderSelection(ReaderPages &pages, PageWords &words, PageMarks &marks, bool hasText)
        : pages_(pages), words_(words), marks_(marks), hasText_(hasText) {}

    bool dragFrom(const StagePoint &at) override;
    Hold holdAt(const StagePoint &at) override;
    void selectTo(const StagePoint &at) override;
    void endSelecting() override;
    bool tapAt(const StagePoint &at) override;
    std::optional<ColumnOnPage> columnAt(const StagePoint &at) const override;
    /** A finger takes the handle at one end of the selected words. selectTo() and endSelecting() follow. */
    void takeHandle(bool isStart, const StagePoint &at);

    /** Tells whether the key meant something here. With `selects` it takes the selection along. */
    bool press(WordKey key, bool selects);
    void clear();
    /** Opens the bar over the highlight with this key or id, if a shown page has it. */
    bool open(std::string_view highlight);

    /** Other pages are shown, their words or finds have come, or the marks are others. */
    void follow(const std::string &searched);
    /** The first words of the issue were recognized. */
    void textCame() { hasText_ = true; }
    /** Asks again for the shown pages that had no words. */
    void askAgain();

    /** The first find on a shown page, or nothing while that is not known and where there is none. */
    std::optional<PageBox> firstFindOn(int page) const;

    /** Whether words are selected, and not only a cursor stands on one. */
    bool hasWords() const { return selected_ && selected_->anchor; }
    bool hasCursor() const { return selected_ && selected_->by == SelectedBy::Keys; }
    /** The key of the highlight whose bar is open, or an empty text. */
    const std::string &opened() const { return open_; }
    /** The text of the selected words or of the open highlight. */
    std::string text() const;
    /**
     * Makes a highlight of the selected words. When that fails they are selected again, unless something else was selected
     * meanwhile. While their page is out of sight they are taken once more by the next call.
     */
    void highlight(const std::string &color, const std::string &note, PageMarks::Report report);

    /** What lies at a point, and the pointer that a mouse has there. */
    Json pointAt(const StagePoint &at) const;
    /** What the bar and the handles need, or null. */
    Json state() const;
    /** Adds what is drawn on a page to its members in the state of the reader. */
    void describePage(Json &page, bool isShown) const;

    /** How many presses of Enter have asked for the bar. */
    int barAsked() const { return barAsked_; }
    /** Something to announce or to show, and how many there have been. */
    struct Message
    {
        int count = 0;
        std::string text{};

        void say(std::string sentence)
        {
            ++count;
            text = std::move(sentence);
        }
    };
    const Message &spoken() const { return spoken_; }
    const Message &notice() const { return notice_; }
    void say(std::string sentence) { spoken_.say(std::move(sentence)); }

    /** Something has changed outside of a call. */
    Signal<> changed;

private:
    enum class Text { Coming, Missing, Failed, There };

    Text textOn(int page) const;
    /** Says why nothing can be selected on a page. */
    void refuse(Text text, int page);
    void select(const WordSelection &selection);
    Passage passageOf(const WordSelection &selection) const;
    std::vector<ShownText> shownTexts() const;
    void enter();
    void putFirstCursor();
    void moveTo(CursorKey key, bool selects);
    /** Announces what a key has changed. */
    void sayStep(const std::optional<WordSelection> &before);
    void sayFinds();
    const ShownHighlight *highlightAt(const StagePoint &at) const;

    ReaderPages &pages_;
    PageWords &words_;
    PageMarks &marks_;
    bool hasText_ = false;
    std::optional<WordSelection> selected_;
    /** Counts what was selected or opened, so that a late answer knows whether that was the last. */
    int choice_ = 0;
    std::string open_;
    /** The pages on which Enter was pressed before their words were there. */
    Spread cursorAwaited_;
    bool isMoving_ = false;
    /** From the text to the finger that took its handle. */
    StagePoint grip_;
    /** The passage that was refused last. */
    std::optional<Passage> refused_;
    std::string searched_;
    /** The pages whose finds were announced. */
    std::set<int> saidFinds_;
    int barAsked_ = 0;
    Message spoken_;
    Message notice_;
    Scope scope_;
};

} // namespace baander::client
