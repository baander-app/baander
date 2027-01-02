#include "baander/client/library/book_view.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/library/choices.h"
#include "baander/client/library/papers.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <iterator>
#include <optional>
#include <utility>

namespace baander::client {

namespace {

constexpr auto kPages = std::to_array<Choice<BookPages>>({
    {BookPages::Fitting, "fitting", "Two where they fit"},
    {BookPages::One, "one", "One page"},
    {BookPages::Two, "two", "Two pages"},
    {BookPages::Scroll, "scroll", "Scroll"},
});
constexpr auto kMargins = std::to_array<Choice<BookMargins>>({
    {BookMargins::Narrow, "narrow", "Narrow"},
    {BookMargins::Normal, "normal", "Normal"},
    {BookMargins::Wide, "wide", "Wide"},
});
constexpr auto kLines = std::to_array<Choice<BookLines>>({
    {BookLines::Printed, "printed", "As printed"},
    {BookLines::Wide, "wide", "Wide"},
    {BookLines::Wider, "wider", "Wider"},
});
constexpr auto kTypefaces = std::to_array<Choice<BookTypeface>>({
    {BookTypeface::Sans, "sans", "Sans-serif"},
    {BookTypeface::Serif, "serif", "Serif"},
    {BookTypeface::Readable, "readable", "Easy to read"},
});
/** More than 3.5 times as much between words as between letters, so that words stay apart where their letters do. */
constexpr double kBetweenLetters = 0.05;
constexpr double kBetweenWords = 0.18;
constexpr auto kTabs = std::to_array<Choice<BookTab>>({
    {BookTab::Contents, "contents", "Contents"},
    {BookTab::Bookmarks, "bookmarks", "Bookmarks"},
});
constexpr auto kSizes = std::to_array({70, 80, 90, 100, 110, 125, 150, 175, 200, 250, 300});
constexpr int kOrdinarySize = 100;
/** The size of ordinary text in CSS pixels. */
constexpr double kOrdinaryPixels = 18;

std::optional<BookView> withChanges(BookView view, const Json &given)
{
    if (!given["simple"].isNull() && !given["simple"].isBool()) return std::nullopt;
    view.isSimple = given["simple"].boolean(view.isSimple);
    if (!given["size"].isNull()) view.size = intOf(given["size"]);
    const bool isOffered = std::ranges::contains(kSizes, view.size) && take(view.pages, kPages, given["pages"])
        && take(view.margins, kMargins, given["margins"]) && take(view.lines, kLines, given["lines"])
        && take(view.typeface, kTypefaces, given["typeface"]) && take(view.paper, kPapers, given["paper"]) && take(view.panel, kTabs, given["panel"]);
    return isOffered ? std::optional(view) : std::nullopt;
}

} // namespace

Json toJson(const BookView &view)
{
    return Json::object({
        {"pages", nameOf(kPages, view.pages)},
        {"size", view.size},
        {"margins", nameOf(kMargins, view.margins)},
        {"lines", nameOf(kLines, view.lines)},
        {"simple", view.isSimple},
        {"typeface", nameOf(kTypefaces, view.typeface)},
        {"paper", nameOf(kPapers, view.paper)},
        {"panel", nameOf(kTabs, view.panel)},
    });
}

double textPixels(const BookView &view)
{
    return kOrdinaryPixels * view.size / kOrdinarySize;
}

Json engineLook(const BookView &view, const BookStage &stage)
{
    const bool scrolls = view.pages == BookPages::Scroll;
    Json look = Json::object({
        {"flow", scrolls ? "scroll" : "pages"},
        {"pages", nameOf(kPages, scrolls ? BookPages::Fitting : view.pages)},
        {"size", textPixels(view)},
        {"margins", nameOf(kMargins, view.margins)},
        {"lines", nameOf(kLines, view.lines)},
        {"paper", nameOf(kPapers, view.paper)},
        {"simple", view.isSimple},
    });
    look.setPresent("simpleFont", stage.simpleFont).setPresent("still", stage.still);
    if (stage.roomBelow > 0) look.set("roomBelow", stage.roomBelow);
    if (const auto families = stage.typefaces[nameOf(kTypefaces, view.typeface)].maybeString()) {
        look.set("simpleFont", joinPresent({*families, stage.simpleFont.string()}, ", "));
        if (view.typeface == BookTypeface::Readable) look.set("simpleSpacing", Json::object({{"letters", kBetweenLetters}, {"words", kBetweenWords}}));
    }
    return look;
}

Json bookViewChoices(const BookView &view, const BookStage &stage)
{
    Json choices = Json::object({{"pages", entries(kPages)}, {"margins", entries(kMargins)}, {"lines", entries(kLines)}, {"paper", entries(kPapers)}});
    Json typefaces = entries(kTypefaces);
    std::erase_if(typefaces.mutableItems(), [&stage](const Json &entry) {
        const std::string name = entry["value"].string();
        return name != nameOf(kTypefaces, BookTypeface::Sans) && stage.typefaces[name].string().empty();
    });
    if (view.isSimple && typefaces.size() > 1) choices.set("typeface", std::move(typefaces));
    return choices;
}

Json bookViewHeadings(const BookView &view)
{
    return Json::object({
        {"pages", "Pages"}, {"size", "Text size, " + std::to_string(view.size) + "\u00a0%"}, {"margins", "Margins"}, {"lines", "Lines"},
        {"simple", "Simple text"}, {"typeface", "Typeface"}, {"paper", "Paper"}});
}

int nextBookSize(const BookView &view, int step)
{
    if (step == 0) return kOrdinarySize;
    const auto at = std::ranges::find(kSizes, view.size);
    if (step > 0) return at == kSizes.end() || std::next(at) == kSizes.end() ? view.size : *std::next(at);
    return at == kSizes.begin() || at == kSizes.end() ? view.size : *std::prev(at);
}

Json bookSizeSteps(const BookView &view)
{
    const auto step = [&view](const char *label, int by) {
        const int size = nextBookSize(view, by);
        return Json::object({{"size", size}, {"label", label}, {"possible", size != view.size}});
    };
    return Json::array({step("Larger", 1), step("Smaller", -1), step("Back to 100\u00a0%", 0)});
}

const BookView &BookViews::chosen()
{
    if (const auto kept = entry_.another()) {
        const auto view = withChanges({}, *kept);
        isKept_ = view && !kept->isNull();
        view_ = view.value_or(BookView());
    }
    if (!isKept_ && systemSize_) view_.size = *std::ranges::min_element(kSizes, {}, [this](int size) { return std::abs(size - *systemSize_); });
    return view_;
}

void BookViews::setSystemSize(int percent)
{
    const int before = chosen().size;
    systemSize_ = percent;
    if (chosen().size != before) changed();
}

bool BookViews::choose(const Json &given)
{
    const auto view = withChanges(chosen(), given);
    if (!view) return false;
    if (std::exchange(view_, *view) == *view) return true;
    isKept_ = true;
    entry_.keep(toJson(view_));
    changed();
    return true;
}

} // namespace baander::client
