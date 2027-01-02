#include "baander/client/library/gestures.h"

#include "baander/client/library/issue_label.h"

namespace baander::client {

Json gesturesOn(std::string_view kind, bool twoPages)
{
    const bool isBook = kind == "book";
    const bool hasWords = isBook || (kind != "pictureBook" && issueKindOf(kind) != IssueKind::Comic);
    Json rows = Json::array();
    const auto add = [&rows](const char *hand, const char *effect) { rows.append(Json::object({{"hand", hand}, {"effect", effect}})); };
    add("Tap at the left or right edge", "Turn the page");
    add("Swipe", "Turn the page");
    add("Tap in the middle", "Show or hide the bars");
    if (isBook) {
        add("Tap on a picture or a table", "Make it larger, and go back");
    } else {
        if (hasWords) add("Double tap on a column", "Fit it to the window, and go back");
        else add("Double tap", "Make the page larger, and go back");
        add("Two fingers apart or together", "Make the page larger or smaller");
    }
    if (hasWords) add("Hold a word", "Select it, and more as the finger moves on");
    if (twoPages) add("Tap the upper corner of a page", "Bookmark it");
    return Json::object({{"title", "Reading by touch"}, {"rows", std::move(rows)}});
}

} // namespace baander::client
