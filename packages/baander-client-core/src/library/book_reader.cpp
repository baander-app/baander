#include "baander/client/library/book_reader.h"

#include "baander/client/admin/figures.h"
#include "baander/client/api/fetch.h"
#include "baander/client/api/query.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/books.h"
#include "baander/client/library/images.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/member_marks.h"

#include <algorithm>
#include <array>
#include <iterator>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kNotLoaded = "The book could not be loaded.";
constexpr const char *kNotPrepared = "The book could not be prepared for reading.";
/** The controls of the reader go away after this time without input. */
constexpr milliseconds kControlsRest{3000};
/** How long a new bookmark offers its note. */
constexpr milliseconds kNoteOfferRest{8000};
/** After so many turns nobody wants to go back to where a jump began. */
constexpr int kForgetsJumpsAfter = 5;
/** The cover stands over the height of the window until the large one comes. */
constexpr int kSmallCover = 600;
/** More books than a series has. */
constexpr int kWholeSeries = 100;
constexpr const char *kChanged = "This book has changed, so it was loaded again.";
/** The book and its files are read anew when a scan has changed the text between the two answers. */
constexpr int kMismatches = 3;

using Name = std::pair<std::string_view, const char *>;
/** The keys that the pages take, by their names here and in the DOM. */
constexpr auto kKeys = std::to_array<Name>({
    {"right", "ArrowRight"}, {"left", "ArrowLeft"}, {"down", "ArrowDown"}, {"up", "ArrowUp"}, {"home", "Home"}, {"end", "End"},
    {"pageDown", "PageDown"}, {"pageUp", "PageUp"}, {"enter", "Enter"},
});
/** Those that select too. */
constexpr std::size_t kMovingKeys = 6;
constexpr auto kSizeKeys = std::to_array<std::pair<std::string_view, int>>({{"zoomIn", 1}, {"zoomOut", -1}, {"zoomReset", 0}});

Json engineSections(const Json &sections)
{
    Json list = Json::array();
    int number = 0;
    for (const Json &section : sections.items()) {
        const Json &size = section["size"];
        list.append(Json::object({
            {"number", ++number},
            {"length", section["length"]},
            {"linear", section["linear"].boolean(true)},
            {"fixedSize", size.isArray() ? Json::object({{"width", size.at(0)}, {"height", size.at(1)}}) : Json()},
            {"side", section["side"]},
        }));
    }
    return list;
}

Json engineChapters(const Json &chapters)
{
    Json list = Json::array();
    for (const Json &chapter : chapters.items()) list.append(Json::object({{"title", chapter["title"]}, {"place", chapter["place"]}}));
    return list;
}

/** What the question about a link out of the book says. A book can hold any address, and only those of the web and of mail are opened. */
Json outsideLink(const std::string &address)
{
    const auto url = Url::parse(address);
    if (!url || (!url->isHttp() && url->scheme() != "mailto")) return {};
    std::string name = url->isHttp() ? url->host() : url->path();
    if (url->isHttp() && url->port()) name += ':' + std::to_string(*url->port());
    return Json::object({{"title", "Open " + name + " in the browser?"}, {"name", name}, {"address", url->text()}, {"confirm", "Open"}});
}

} // namespace

BookReader::BookReader(Loop &loop, ApiClient &api, ReadingPositions &positions, BookViews &views, std::shared_ptr<BookMarks> marks, Opening opening)
    : loop_(loop)
    , api_(api)
    , positions_(positions)
    , views_(views)
    , marks_(std::move(marks))
    , bookId_(marks_->bookId())
    , opening_(std::move(opening))
    , files_(loop, api, bookId_)
    , finds_(loop, api, bookId_)
    , look_(loop, [this] { stay(); })
{
    scope_.connect(files_.changed, [this] { filesChanged(); });
    scope_.connect(marks_->changed, [this] {
        // A highlight that was removed, here or on another device, takes its bar along.
        if (!pressed_.empty() && marks_->find(pressed_).isNull()) closeBar();
        tellMarks();
        sightChanged();
        changed();
    });
    scope_.connect(views_.changed, [this] {
        tellLook();
        changed();
    });
    scope_.connect(positions_.outdated, [this](const std::string &path) {
        if (path == positionPath()) readChanged();
    });
    scope_.connect(positions_.lostChanged, [this] { changed(); });
    scope_.connect(finds_.changed, [this] {
        tellFinds();
        sayFinds();
        sightChanged();
        changed();
    });
    read();
    setShown(true);
}

BookReader::~BookReader()
{
    positions_.leave();
}

void BookReader::read()
{
    reading_ = true;
    failure_.reset();
    api_.send(getRequest("/api/books/" + percentEncoded(bookId_)), scope_.callback([this](const ApiAnswer &answer) { opened(answer); }));
}

void BookReader::retry()
{
    if (reading_ || (isOpen() && !failure_)) return;
    // The book itself can fail when it is read anew, with its files there.
    if (isReadable() && !failure_) return files_.open();
    read();
    changed();
}

void BookReader::opened(const ApiAnswer &answer)
{
    reading_ = false;
    if (!answer.ok()) {
        failure_ = withFallback(failureOf(answer, loop_.wallNow()), kNotLoaded);
        if (failure_->status == 404) failure_->message = "This book is not in your libraries.";
        return changed();
    }
    book_ = answer.json()["data"];
    describeBook(book_);
    outline_ = BookOutline(book_);
    // The member goes on from a place in this text that the server has yet to hear of.
    if (const Json unheard = positions_.unheard(positionPath(), book_["reading"]); readBookPlace(unheard) && unheard["revision"] == book_["revision"]) {
        Json reading = book_["reading"].isObject() ? book_["reading"] : Json::object();
        book_.set("reading", reading.set("place", toJson(*readBookPlace(unheard))));
    }
    shownBook_ = book_;
    for (const char *member : {"sections", "chapters", "description"}) shownBook_.remove(member);
    isShowing_ = false;
    sight_.reset();
    jumps_.clear();
    countedAt_.reset();
    findRun_.reset();
    enlarged_.clear();
    isLooking_ = false;
    hasStood_ = false;
    hasRenewed_ = false;
    saidOfPictures_.clear();
    followLook();
    marks_->setRevision(book_["revision"].string());
    contentsChanged();
    if (!isReadable()) return changed();
    if (finds_.words().empty()) finds_.find(opening_.searched);
    if (files_.state() == BookFiles::State::Open) return filesChanged();
    files_.open();
}

void BookReader::readChanged()
{
    if (reading_) return;
    notice_.say(kChanged);
    isShowing_ = false;
    // What is in sight until then is a place of the text before.
    isLooking_ = false;
    followLook();
    // The places of a link and of the finds are those of the text before.
    opening_.place.reset();
    opening_.searched = finds_.words();
    finds_.find({});
    selected_.reset();
    note_ = {};
    closeBar();
    mismatches_ = 0;
    marks_->retry();
    files_.open();
    read();
    changed();
}

BookMarks::Report BookReader::noticing(BookMarks::Report report)
{
    auto isChanged = scope_.callback([this] { readChanged(); });
    return [isChanged, report = std::move(report)](std::expected<Json, Failure> outcome) mutable {
        const bool hasOtherText = !outcome && hasChanged(outcome.error());
        if (hasOtherText) outcome.error().message = std::string(kChanged) + " Try once more.";
        report(std::move(outcome));
        if (hasOtherText) isChanged();
    };
}

bool BookReader::isReadable() const
{
    return book_["isReadable"].boolean() && !outline_.empty();
}

void BookReader::filesChanged()
{
    if (files_.state() == BookFiles::State::Open && !reading_) {
        // The text has changed between the two answers, and with it every place.
        if (files_.revision() != book_["revision"].string() && ++mismatches_ < kMismatches) read();
        else if (isListening_ && !isShowing_) tellOpen();
    }
    changed();
}

void BookReader::setShown(bool shown)
{
    marksShown_ = shown ? marks_->show() : Connection();
    look_.setShown(shown);
    if (!shown) positions_.leave();
}

void BookReader::setCovered(bool covered)
{
    isCovered_ = covered;
    followLook();
}

void BookReader::followLook()
{
    const bool mayStay = isLooking_ && sight_ && !isCovered_ && enlarged_.empty() && outline_.isPlaceToRead(sight_->start, sight_->end);
    look_.watch(mayStay ? std::optional(shownCount_) : std::nullopt);
}

void BookReader::stay()
{
    isLooking_ = false;
    hasTurned_ = true;
    stand();
    changed();
}

void BookReader::stand()
{
    hasStood_ = true;
    positions_.stand(positionPath(), Json::object({{"section", sight_->start.section}, {"character", sight_->start.character}, {"end", toJson(sight_->end)},
                                                   {"revision", book_["revision"]}}));
}

Json BookReader::takeCommands()
{
    isOpenTaken_ = isShowing_;
    return Json(std::exchange(commands_, {}));
}

void BookReader::tell(Json command)
{
    // A book that is not open yet has its marks and its look along when it opens.
    if (!isShowing_) return;
    commands_.push_back(std::move(command));
    ++told_;
    changed();
}

void BookReader::tellOpen()
{
    const Json place = book_["reading"]["place"];
    toldMarks_ = marks_->drawn();
    toldFinds_ = {};
    commands_.clear();
    isShowing_ = true;
    isOpenTaken_ = false;
    hasBegun_ = false;
    tell(Json::object({
        {"type", "open"},
        {"files", opening_.address + filesFolder()},
        {"title", book_["title"]},
        {"language", book_["language"]},
        {"rightToLeft", book_["rightToLeft"].boolean()},
        {"sections", engineSections(book_["sections"])},
        {"chapters", engineChapters(book_["chapters"])},
        {"look", engineLook(views_.chosen(), opening_.stage)},
        {"enlarges", opening_.enlarges},
        {"marks", toldMarks_},
        // A view that had to begin anew shows the pages that were in sight.
        {"at", sight_ ? toJson(sight_->held) : opening_.place ? toJson(*opening_.place) : place.isNull() ? Json("start") : place},
    }));
    if (hasCover()) tell(Json::object({{"type", "cover"}, {"address", opening_.address + filesFolder() + std::string(kBookCover)}}));
    tellFinds();
}

void BookReader::tellMarks()
{
    Json marks = marks_->drawn();
    if (!isShowing_ || marks == toldMarks_) return;
    toldMarks_ = std::move(marks);
    tell(Json::object({{"type", "marks"}, {"marks", toldMarks_}}));
}

void BookReader::tellFinds()
{
    Json finds = finds_.drawn(chosenFind());
    if (!isShowing_ || finds == toldFinds_ || (finds.empty() && toldFinds_.isNull())) return;
    toldFinds_ = std::move(finds);
    tell(Json::object({{"type", "finds"}, {"finds", toldFinds_}}));
}

void BookReader::tellLook()
{
    tell(Json::object({{"type", "look"}, {"look", engineLook(views_.chosen(), opening_.stage)}}));
}

void BookReader::setStill(Json still)
{
    if (opening_.stage.still == still) return;
    opening_.stage.still = std::move(still);
    tellLook();
}

void BookReader::resize(double width, double roomBelow)
{
    width_ = width;
    if (std::exchange(opening_.stage.roomBelow, roomBelow) != roomBelow) tellLook();
    changed();
}

void BookReader::shrink()
{
    // The engine has the same key for it as the pages have.
    if (!enlarged_.empty()) tell(Json::object({{"type", "key"}, {"key", "Escape"}, {"shift", false}}));
}

Connection BookReader::fetch(const std::string &path, std::shared_ptr<HttpSink> sink, BookFiles::Answered answered)
{
    const std::string folder = filesFolder();
    const std::string name = path.starts_with(folder) ? path.substr(folder.size()) : std::string();
    if (name == kBookCover && hasCover()) return fetchCover(std::move(sink), std::move(answered));
    if (files_.revision().empty() || !bookFileType(name)) {
        ApiAnswer nothing;
        nothing.status = 404;
        answered(nothing);
        return Connection();
    }
    return files_.fetch(name, std::move(sink), std::move(answered));
}

bool BookReader::hasCover() const
{
    const Json::Array &sections = book_["sections"].items();
    const auto first = std::ranges::find_if(sections, [](const Json &section) { return section["linear"].boolean(true); });
    // A section of one character is a picture.
    return first != sections.end() && (*first)["length"].integer() == 1 && !book_["coverUrl"].string().empty();
}

Connection BookReader::fetchCover(std::shared_ptr<HttpSink> sink, BookFiles::Answered answered)
{
    ApiRequest request = getRequest(sizedImage(book_["coverUrl"].string(), kSmallCover));
    request.sink = std::move(sink);
    const auto id = api_.send(std::move(request), scope_.callback([this, answered = std::move(answered)](const ApiAnswer &answer) {
        // Without it the engine says in words that the picture is on its way.
        if (!answer.ok()) tell(Json::object({{"type", "cover"}, {"address", nullptr}}));
        answered(answer);
    }));
    return api_.cancelAtEnd(id);
}

void BookReader::hear(const Json &event)
{
    const std::string type = event["type"].string();
    // The engine begins with what becomes of a section. A jump on the way replaces the place by `open`, which then never comes.
    if (type == "section" || (type == "place" && event["by"].string() == "open")) hasBegun_ = isOpenTaken_;
    if (type != "ready" && !(isShowing_ && hasBegun_)) return;
    if (type == "ready") {
        isListening_ = true;
        isShowing_ = false;
        filesChanged();
    } else if (type == "place") {
        see(event);
    } else if (type == "edge") {
        if (event["side"].string() == "end") ++wakes_;
    } else if (type == "tap") {
        hearTap(event);
    } else if (type == "selection") {
        hearSelection(event["selected"]);
    } else if (type == "cursor") {
        hasCursor_ = true;
        const std::int64_t count = event["selected"].integer();
        spoken_.say(event["word"].string() + (count == 0 ? std::string() : ", " + countText(count, "word", "words") + " selected"));
    } else if (type == "mark") {
        note_ = {};
        openHighlight(event["mark"].string());
        pressedBox_ = event["box"];
        if (event["hand"].string() == "keys") ++barAsked_;
    } else if (type == "note") {
        closeBar();
        note_ = Json::object({{"title", std::string(trimmed("Note " + event["label"].string()))}, {"paragraphs", event["content"]}, {"box", event["box"]},
                              {"place", event["to"]}, {"goText", "Go to the note"}});
    } else if (type == "link") {
        note_ = {};
        hearLink(event["to"]);
    } else if (type == "enlarged") {
        enlarged_ = event["part"].string();
        if (!enlarged_.empty()) spoken_.say("The " + enlarged_ + " is enlarged");
        followLook();
    } else if (type == "section") {
        hearSection(event);
    } else if (type == "pictures") {
        hearPictures(event);
    } else {
        return;
    }
    changed();
}

void BookReader::see(const Json &event)
{
    const auto start = readBookPlace(event["start"]);
    const auto end = readBookPlace(event["end"]);
    if (!start || !end) return;
    const std::string by = event["by"].string();
    Sight sight{.start = *start, .end = *end, .held = readBookPlace(event["held"]).value_or(*start),
                .shareStart = event["share"]["start"].number(), .shareEnd = event["share"]["end"].number(), .chapter = {}, .pages = {}};
    if (const auto chapter = event["chapter"].maybeInteger()) sight.chapter = static_cast<std::size_t>(*chapter);
    for (const Json &page : event["pages"].items()) {
        sight.pages.push_back({.start = readBookPlace(page["start"]).value_or(*start), .end = readBookPlace(page["end"]).value_or(*end),
                               .box = page["box"], .text = page["text"].string()});
    }
    const bool isOtherChapter = !sight_ || sight_->chapter != sight.chapter;
    const bool wasAtEnd = sight_ && (isAtEnd(*sight_) || isRead());
    // Another layout shows the same words, and can come while a jump is on its way.
    const bool isMoved = by != "layout";
    bool stands = false;
    if (isMoved) {
        const bool hasRead = by == "turn" || by == "scroll";
        const bool isElsewhere = !sight_ || sight_->start != *start;
        const bool isBack = by == "jump" && isReturning_;
        const bool isJump = by == "jump" && !isReturning_ && sight_ && isElsewhere;
        const bool isStep = findRun_ && findRun_->isOnItsWay;
        const bool isTurn = by == "turn" || (by == "scroll" && hasPassed(sight));
        if (isStep) findRun_->isOnItsWay = false;
        else if (by != "scroll") findRun_.reset();
        if (isTurn) countTurn();
        if (by != "scroll" || isTurn) countedAt_ = sight;
        if (isJump && !(isStep && findRun_->hasWayBack)) {
            jumps_.push_back({.place = sight_->held, .chapter = outline_.chapterTitle(sight_->held), .share = percentText(sight_->shareEnd),
                              .isBeginning = sight_->shareStart == 0 || percentText(sight_->shareEnd) == percentText(0), .isLook = isLooking_});
            turnsSinceJump_ = 0;
            if (isStep) findRun_->hasWayBack = true;
        }
        // While somebody scrolls the sentence is said when it becomes another, and not with every line.
        if (by != "scroll" && isElsewhere) ++shownCount_;
        // A look at the last page is no reason to call the book read, except when it opens there and has nowhere to turn.
        const bool isWhole = by == "open" && !opening_.place && !isLooking_ && isAtEnd(sight);
        stands = hasRead || isWhole || (isBack && hasStood_ && !returnsToLook_);
        // The pages of a link, or of a jump that was faster than the first ones.
        const bool isLed = !sight_ && (by == "jump" || (by == "open" && opening_.place));
        isLooking_ = isJump || isLed || (isBack ? returnsToLook_ : isLooking_ && !hasRead);
        isReturning_ = false;
        hasTurned_ = hasTurned_ || hasRead;
        hasCursor_ = false;
        failedSection_ = 0;
        if ((isAtEnd(sight) || outline_.isReadAt(sight.end)) && !wasAtEnd) ++wakes_;
    } else {
        // The same words stand elsewhere, and the heights are counted from there.
        countedAt_ = sight;
    }
    sight_ = std::move(sight);
    if (noteOffer().isNull() && enlarged_.empty()) offered_.clear();
    if (isRead()) lookForNext();
    if (stands) stand();
    followLook();
    note_ = {};
    closeBar();
    if (isMoved) sayFinds();
    tellFinds();
    if (isOtherChapter) contentsChanged();
    sightChanged();
}

bool BookReader::hasPassed(const Sight &sight) const
{
    return countedAt_ && (countedAt_->end <= sight.start || sight.end <= countedAt_->start);
}

void BookReader::countTurn()
{
    findRun_.reset();
    if (++turnsSinceJump_ >= kForgetsJumpsAfter) jumps_.clear();
}

void BookReader::lookForNext()
{
    if (std::exchange(isNextAsked_, true)) return;
    const std::string series = book_["series"].string();
    if (series.empty()) {
        next_ = Json();
        return;
    }
    const Json parameters = Json::object({{"series", series}, {"library", book_["libraryPublicId"]}, {"sort", "number_asc"}, {"limit", kWholeSeries}});
    api_.send(getRequest(withQuery("/api/books", parameters)), scope_.callback([this](const ApiAnswer &answer) {
        const Json::Array books = answer.ok() ? answer.json()["data"].items() : Json::Array();
        const auto own = std::ranges::find_if(books, [this](const Json &book) { return book["publicId"].string() == bookId_; });
        // One that cannot be opened is passed over.
        const auto next = own == books.end() ? own
            : std::find_if(std::next(own), books.end(), [](const Json &book) { return bookProblem(book["state"].string()).empty(); });
        next_ = next == books.end() ? Json() : *next;
        changed();
    }));
}

Json BookReader::wayOn() const
{
    if (!isRead() || !next_) return {};
    if (next_->isNull()) return Json::object({{"bookId", ""}, {"label", "All books"}, {"name", ""}});
    return Json::object({{"bookId", (*next_)["publicId"]}, {"label", "Next book"}, {"name", (*next_)["title"]}, {"language", (*next_)["language"]}});
}

std::optional<int> BookReader::chosenFind() const
{
    const bool isChosen = findRun_ && steppedFind_ < finds_.count();
    return isChosen ? std::optional(steppedFind_) : std::nullopt;
}

FoundPlaces BookReader::found() const
{
    return {.count = finds_.count(), .chosen = chosenFind(), .nextInSight = sight_ ? finds_.firstFrom(sight_->start) : 0};
}

bool BookReader::stepFind(int step)
{
    const auto next = findAfter(found(), step);
    if (next) goToFind(*next);
    return next.has_value();
}

void BookReader::goToFind(int find)
{
    if (find < 0 || find >= finds_.count()) return;
    steppedFind_ = find;
    steppedWords_ = finds_.words();
    findRun_ = FindRun{.hasWayBack = findRun_ && findRun_->hasWayBack && !jumps_.empty(), .isOnItsWay = true};
    ++wakes_;
    tellFinds();
    goTo(finds_.placeOf(find));
    sightChanged();
}

void BookReader::sayFinds()
{
    const int count = finds_.countIn([this](const BookPlace &place) { return isShown(place); });
    if (count > 0) spoken_.say(countText(count, "find", "finds") + " on these pages");
}

void BookReader::hearSelection(const Json &selected)
{
    if (selected.isNull()) return selected_.reset();
    const bool isAsked = selected["asked"].boolean();
    if (isAsked && !(selected_ && selected_->isAsked)) ++barAsked_;
    selected_ = Selected{
        .passage = {.section = intOf(selected["section"]), .start = intOf(selected["start"]), .end = intOf(selected["end"]), .text = selected["text"].string()},
        .box = selected["box"], .isSettled = selected["settled"].boolean(true), .isAsked = isAsked};
    note_ = {};
    closeBar();
}

void BookReader::hearTap(const Json &event)
{
    hasCursor_ = false;
    // A press beside a note or an open highlight closes it and does nothing else.
    if (!note_.isNull() || !pressed_.empty()) {
        note_ = {};
        return closeBar();
    }
    // A mouse brings the controls by moving.
    if (event["hand"].string() != "finger") return;
    const std::string zone = event["zone"].string();
    const bool goesOn = (zone == "right") != book_["rightToLeft"].boolean();
    if (zone == "middle" || views_.chosen().pages == BookPages::Scroll || !hasPages(goesOn)) ++taps_;
    else turn(goesOn ? 1 : -1);
}

bool BookReader::hasPages(bool after) const
{
    return sight_ && (!outline_.isInOrder(sight_->start) || (after ? sight_->shareEnd < 1 : sight_->shareStart > 0));
}

void BookReader::hearLink(const Json &to)
{
    const auto address = to["address"].maybeString();
    if (!address) return go(to);
    link_ = outsideLink(*address);
    if (link_.isNull()) notice_.say("This link leads to nothing that a browser opens.");
}

void BookReader::hearSection(const Json &event)
{
    const int section = intOf(event["section"]);
    if (event["state"].string() == "failed") failedSection_ = section;
    else if (failedSection_ == section) failedSection_ = 0;
}

void BookReader::hearPictures(const Json &event)
{
    const std::int64_t failed = event["failed"].integer();
    if (failed == 0 && event["loading"].integer() == 0) {
        hasRenewed_ = false;
        saidOfPictures_.clear();
        return;
    }
    if (failed == 0) return sayOfPictures("Loading the picture…");
    // The pages say it in the place of each picture.
    const std::string reason = failed == 1 ? "The picture could not be loaded." : groupedText(failed) + " pictures could not be loaded.";
    if (std::exchange(hasRenewed_, true)) return sayOfPictures(reason);
    files_.renew(scope_.callback([this, reason](bool isThere) {
        if (isThere) tell(Json::object({{"type", "retry"}}));
        else sayOfPictures(reason);
    }));
}

void BookReader::sayOfPictures(const std::string &sentence)
{
    if (std::exchange(saidOfPictures_, sentence) != sentence) say(sentence);
}

void BookReader::go(Json target)
{
    tell(Json::object({{"type", "go"}, {"to", std::move(target)}}));
}

void BookReader::turn(int step)
{
    tell(Json::object({{"type", "turn"}, {"by", step < 0 ? -1 : 1}}));
}

void BookReader::goTo(const BookPlace &place) { go(toJson(place)); }

void BookReader::goToShare(double share) { go(Json::object({{"share", std::clamp(share, 0.0, 1.0)}})); }

void BookReader::moveBy(double share)
{
    if (!sight_) return;
    goToShare(share > 0 ? std::max(sight_->shareEnd, sight_->shareStart + share) : sight_->shareStart + share);
}

void BookReader::goBack()
{
    if (jumps_.empty()) return;
    const BookPlace place = jumps_.back().place;
    returnsToLook_ = jumps_.back().isLook;
    jumps_.pop_back();
    turnsSinceJump_ = 0;
    findRun_.reset();
    isReturning_ = true;
    goTo(place);
}

bool BookReader::press(std::string_view key, bool selects)
{
    if (key == "escape") {
        if (!enlarged_.empty()) {
            shrink();
        } else if (!note_.isNull()) {
            closeNote();
        } else if (!pressed_.empty()) {
            closeBar();
            changed();
        } else if (hasCursor_ && isShowing_) {
            // The engine ends the selection first and leaves the cursor, for the next words.
            if (!selected_) hasCursor_ = false;
            tell(Json::object({{"type", "key"}, {"key", "Escape"}, {"shift", false}}));
        } else if (selected_) {
            clearSelection();
        } else {
            return false;
        }
        return true;
    }
    if (const auto size = std::ranges::find(kSizeKeys, key, &std::pair<std::string_view, int>::first); size != kSizeKeys.end()) {
        if (!outline_.isFixed()) views_.choose(Json::object({{"size", nextBookSize(views_.chosen(), size->second)}}));
        return true;
    }
    const auto known = std::ranges::find(kKeys, key, &Name::first);
    if (known == kKeys.end() || (selects && known - kKeys.begin() >= static_cast<std::ptrdiff_t>(kMovingKeys))) return false;
    tell(Json::object({{"type", "key"}, {"key", known->second}, {"shift", selects}}));
    return true;
}

void BookReader::retrySections()
{
    failedSection_ = 0;
    tell(Json::object({{"type", "retry"}}));
}

void BookReader::find(std::string_view words)
{
    finds_.find(words);
    if (finds_.words() != steppedWords_) findRun_.reset();
}

void BookReader::openHighlight(const std::string &which)
{
    const std::string key(marks_->keyIn(which));
    if (pressed_ == key) return;
    pressed_ = key;
    pressedBox_ = {};
    tell(Json::object({{"type", "choose"}, {"mark", key.empty() ? Json() : Json(key)}}));
}

void BookReader::closeBar() { openHighlight({}); }

void BookReader::clearSelection()
{
    if (selected_) tell(Json::object({{"type", "select"}, {"passage", nullptr}}));
    selected_.reset();
    closeBar();
    changed();
}

std::string BookReader::selectedText() const
{
    return !pressed_.empty() ? marks_->find(pressed_)["text"].string() : selected_ ? selected_->passage.text : std::string();
}

void BookReader::highlight(const std::string &color, const std::string &note, BookMarks::Report report)
{
    if (!selected_) return report(refused("nothing_selected", "Select some words first."));
    const BookPassage passage = selected_->passage;
    if (const std::string problem = passageProblem(passage); !problem.empty()) return report(refused("passage_too_long", problem));
    clearSelection();
    auto ended = scope_.callback([this, passage, color, isColor = trimmed(note).empty()](bool isMade) {
        if (!isMade) {
            tell(Json::object({{"type", "select"},
                               {"passage", Json::object({{"section", passage.section}, {"start", passage.start}, {"end", passage.end}})}}));
        } else if (isColor) {
            say("Highlighted in " + color);
        }
    });
    marks_->addHighlight(passage, outline_.chapterTitle(passage.place()), outline_.shareOf(passage.place()), color, note,
                         [ended, report = noticing(std::move(report))](std::expected<Json, Failure> outcome) mutable {
        ended(outcome.has_value());
        report(std::move(outcome));
    });
}

bool BookReader::isShown(const BookPlace &place) const
{
    return sight_ && std::ranges::any_of(sight_->pages, [&place](const Page &page) { return page.holds(place); });
}

const BookReader::Page *BookReader::pageFor(std::optional<int> page) const
{
    if (!sight_ || sight_->pages.empty()) return nullptr;
    const auto count = static_cast<int>(sight_->pages.size());
    if (page) return *page >= 0 && *page < count ? &sight_->pages[static_cast<std::size_t>(*page)] : nullptr;
    const auto held = std::ranges::find_if(sight_->pages, [this](const Page &one) { return one.holds(sight_->held); });
    return held == sight_->pages.end() ? &sight_->pages.front() : &*held;
}

std::vector<std::string> BookReader::bookmarksOn(const Page &page) const
{
    std::vector<std::string> keys;
    for (const Json &mark : marks_->all()) {
        if (isBookmark(mark) && page.holds({.section = intOf(mark["section"]), .character = intOf(mark["start"])})) keys.push_back(mark["key"].string());
    }
    return keys;
}

void BookReader::switchBookmark(std::optional<int> which, BookMarks::Report report)
{
    const Page *const page = pageFor(which);
    if (page == nullptr) return report(refused("not_possible", "No book is open."));
    if (const auto present = bookmarksOn(*page); !present.empty()) return marks_->remove(present, {}, std::move(report));
    const BookPlace place = page->holds(sight_->held) ? sight_->held : page->start;
    auto offer = scope_.callback([this](const std::string &key) {
        offered_ = key;
        changed();
    });
    marks_->addBookmark(place, outline_.chapterTitle(place), outline_.shareOf(place),
                        noticing([offer, report = std::move(report)](std::expected<Json, Failure> outcome) mutable {
        if (outcome) offer((*outcome)["mark"]["key"].string());
        report(std::move(outcome));
    }));
}

void BookReader::endNoteOffer()
{
    offered_.clear();
    changed();
}

Json BookReader::noteOffer() const
{
    const Json mark = offered_.empty() || !enlarged_.empty() || !sight_ ? Json() : marks_->find(offered_);
    if (mark.isNull()) return {};
    const auto place = readBookPlace(mark["place"]);
    const auto page = std::ranges::find_if(sight_->pages, [&place](const Page &one) { return place && one.holds(*place); });
    if (page == sight_->pages.end()) return {};
    return Json::object({{"page", static_cast<std::int64_t>(page - sight_->pages.begin())}, {"mark", mark}, {"label", mark["noteText"]}, {"rest", kNoteOfferRest.count()}});
}

std::string BookReader::marksText() const
{
    return marks_->asText(book_["title"].string());
}

void BookReader::closeNote()
{
    note_ = {};
    changed();
}

void BookReader::goToNote()
{
    const Json place = note_["place"];
    if (place.isNull()) return;
    note_ = {};
    go(place);
}

void BookReader::closeLink()
{
    link_ = {};
    changed();
}

void BookReader::say(std::string text)
{
    spoken_.say(std::move(text));
    changed();
}

std::string BookReader::nameOfShare(double share) const
{
    return placeName(outline_.chapterTitle(outline_.placeAt(share)), std::clamp(share, 0.0, 1.0));
}

Json BookReader::contents() const
{
    Json rows = Json::array();
    const Json place = book_["reading"]["place"];
    const auto read = readBookPlace(place);
    const auto current = sight_ ? sight_->chapter : read ? outline_.chapterAt(*read) : std::nullopt;
    for (Json chapter : book_["chapters"].items()) {
        const bool isCurrent = current && chapter["index"].integer() == static_cast<std::int64_t>(*current);
        rows.append(chapter.set("current", isCurrent).set("key", asText(chapter["index"])));
    }
    const bool isLoading = book_.isNull();
    const std::string message = !isLoading && rows.empty() ? "This book has no list of its chapters." : "";
    return Json::object({
        {"loading", isLoading}, {"message", message}, {"current", current ? Json(static_cast<std::int64_t>(*current)) : Json()},
        {"sharesText", book_["sharesText"].string()}, {"rows", std::move(rows)}});
}

Json BookReader::searchState() const
{
    return finds_.state([this](const BookPlace &place) { return isShown(place); }, chosenFind());
}

Json BookReader::selectionState() const
{
    Json state = Json::object({{"bookId", bookId_}});
    if (!pressed_.empty() && !pressedBox_.isNull()) {
        const Json mark = marks_->find(pressed_);
        if (mark.isNull()) return {};
        for (const char *member : {"key", "markId", "color", "note", "text"}) state.set(member, mark[member]);
        return state.set("kind", "highlight").set("title", mark["title"]).set("box", pressedBox_).set("moving", false).set("problemText", "")
            .set("noteLabel", mark["noteText"]).set("removable", true);
    }
    if (!selected_) return {};
    for (const char *member : {"key", "markId", "color", "note"}) state.set(member, "");
    return state.set("kind", "words").set("title", outline_.nameOf(selected_->passage.place())).set("text", selected_->passage.text).set("box", selected_->box)
        .set("moving", !selected_->isSettled).set("problemText", passageProblem(selected_->passage)).set("noteLabel", "Note").set("removable", false);
}

Json BookReader::turnState(bool atRight) const
{
    const bool goesOn = atRight != book_["rightToLeft"].boolean();
    return Json::object({
        {"step", goesOn ? 1 : -1},
        {"label", goesOn ? "Next page" : "Previous page"},
        {"possible", hasPages(goesOn)},
    });
}

Json BookReader::pagesState() const
{
    Json pages = Json::array();
    if (!sight_) return pages;
    const auto middleOf = [](const Page &page) { return page.box["left"].number() + page.box["width"].number() / 2; };
    const bool isPair = sight_->pages.size() > 1;
    for (const Page &page : sight_->pages) {
        // The last page of a chapter can stand alone beside an empty one, and its outer corner is the left one then too.
        const double middle = width_ > 0 ? width_ / 2 - 1 : isPair ? (middleOf(sight_->pages.front()) + middleOf(sight_->pages.back())) / 2 : 0;
        const bool isLeft = middleOf(page) < middle;
        const std::vector<std::string> bookmarks = bookmarksOn(page);
        const auto withNote = std::ranges::find_if(bookmarks, [this](const std::string &key) { return !marks_->find(key)["note"].string().empty(); });
        Json noted = withNote == bookmarks.end() ? Json() : marks_->find(*withNote);
        const std::string name = !isPair ? "this page" : isLeft ? "the left page" : "the right page";
        const std::string label = !noted.isNull() ? "Edit the note of " + name : bookmarks.empty() ? "Bookmark " + name
            : isPair ? "Remove the bookmark of " + name : "Remove the bookmark";
        Json drawn = page.box;
        drawn.set("text", page.text).set("bookmarked", !bookmarks.empty()).set("bookmarkLabel", label).set("ribbonAtLeft", isLeft);
        drawn.set("ribbonButton", isPair || !noted.isNull()).set("noted", std::move(noted));
        pages.append(std::move(drawn));
    }
    return pages;
}

Json BookReader::state() const
{
    const BookView &view = views_.chosen();
    const auto status = [this] {
        if (failure_ || (isReadable() && files_.state() == BookFiles::State::Failed)) return "failed";
        if (book_.isNull()) return "opening";
        if (!isReadable()) return "unreadable";
        return isOpen() ? "reading" : "preparing";
    }();
    std::string message = failure_ ? failure_->message : std::string();
    if (!failure_ && files_.failure()) message = withFallback(*files_.failure(), kNotPrepared).message;
    if (status == std::string_view("unreadable")) message = book_["problemText"].maybeString().value_or("This book has no text.");
    const auto said = [](const Message &one) { return Json::object({{"count", one.count}, {"text", one.text}}); };
    Json state = Json::object({
        {"status", status},
        {"book", shownBook_},
        {"busy", reading_ || files_.state() == BookFiles::State::Opening},
        {"message", message},
        {"mayRetry", failure_ ? failure_->status != 404 : status == std::string_view("failed")},
        {"openingText", "Opening the book…"},
        {"commands", told_},
        {"viewChoices", bookViewChoices(opening_.stage)},
        {"viewHeadings", bookViewHeadings(view)},
        {"sizeSteps", bookSizeSteps(view)},
        {"fixed", outline_.isFixed()},
        {"offersSearch", hasWords()},
        {"rightToLeft", book_["rightToLeft"].boolean()},
        {"noteLimit", kLongestNote},
        {"highlightColors", highlightColors()},
        {"controlsRest", kControlsRest.count()},
        {"taps", taps_},
        {"wakes", wakes_},
        {"barAsked", barAsked_},
        {"spoken", said(spoken_)},
        {"notice", said(notice_)},
        {"turned", hasTurned_},
        {"shownCount", shownCount_},
        {"selection", selectionState()},
        {"wordCursor", hasCursor_},
        {"note", note_},
        {"link", link_},
        {"failedText", failedSection_ > 0 ? "This part of the book could not be loaded." : ""},
    });
    state.set("view", shownBookView(view, opening_.stage));
    const Page *const concerned = pageFor({});
    const bool isMarked = concerned != nullptr && !bookmarksOn(*concerned).empty();
    const auto number = concerned == nullptr ? 0 : static_cast<std::int64_t>(concerned - sight_->pages.data());
    state.set("bookmark", Json::object({{"set", isMarked}, {"label", isMarked ? "Remove the bookmark" : "Bookmark this page"}, {"page", number}}));
    const Left back = jumps_.empty() ? Left() : jumps_.back();
    const std::string backTo = jumps_.empty() ? std::string()
        : "Back to " + (!back.chapter.empty() ? back.chapter : back.isBeginning ? std::string("the beginning") : back.share);
    // The comma goes with a name that is cut.
    const std::string backStart = backTo.empty() || back.chapter.empty() ? backTo : backTo + ",";
    const std::string backShare = back.chapter.empty() ? std::string() : " " + back.share;
    state.set("returnLabel", backStart + backShare).set("returnStart", backStart).set("returnEnd", backShare);
    const FoundPlaces places = found();
    const std::string all = groupedText(finds_.total());
    state.set("findStrip", findStrip(places, places.chosen ? std::to_string(*places.chosen + 1) + " of " + all : all + (finds_.total() == 1 ? " find" : " finds")));
    state.set("wayOn", wayOn());
    state.set("noteOffer", noteOffer());
    Json enlarged;
    if (!enlarged_.empty()) enlarged = Json::object({{"part", enlarged_}, {"label", "Whole page"}});
    state.set("enlarged", std::move(enlarged));
    state.set("placeProblem", positions_.isLost(positionPath()) ? kPlaceNotSaved : "");
    state.set("leftTurn", turnState(false));
    state.set("rightTurn", turnState(true));
    Json pages = pagesState();
    if (sight_) {
        // After a jump its target has the name, also where that begins on the second page.
        const std::string chapter = outline_.chapterTitle(sight_->held);
        state.set("chapterText", chapter);
        state.set("shareText", percentText(sight_->shareEnd));
        state.set("timeLeftText", outline_.timeLeftText(sight_->chapter, sight_->end));
        const std::string place = placeName(chapter, sight_->shareEnd);
        state.set("placeText", place);
        const bool hasBookmark = std::ranges::any_of(pages.items(), [](const Json &page) { return page["bookmarked"].boolean(); });
        state.set("shownText", place + (hasBookmark ? ", bookmarked" : ""));
        state.set("share", sight_->shareEnd);
    }
    state.set("pages", std::move(pages));
    return state;
}

} // namespace baander::client
