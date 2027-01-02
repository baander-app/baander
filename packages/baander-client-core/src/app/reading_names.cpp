#include "baander/client/app/reading_names.h"

#include "baander/client/api/fetch.h"
#include "baander/client/app/named_changes.h"
#include "baander/client/app/saved_file.h"
#include "baander/client/app/search_names.h"
#include "baander/client/app/shared_marks.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/issue_reader.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/own_changes.h"
#include "baander/client/library/page_marks.h"
#include "baander/client/library/page_search.h"
#include "baander/client/library/reader_view.h"
#include "baander/client/library/reading.h"
#include "baander/client/library/reading_positions.h"
#include "baander/client/library/search.h"

#include <algorithm>
#include <expected>
#include <functional>
#include <initializer_list>
#include <map>
#include <memory>
#include <optional>
#include <set>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr int kRows = 50;

/** What the names of one account share. */
struct Reading
{
    Reading(Loop &appLoop, SignedInAccount &account, LiveUpdates &updates, Storage &storage, Log &log, std::shared_ptr<Favorites> loves,
            std::shared_ptr<ReaderHabits> ofReaders)
        : loop(appLoop)
        , api(account.api())
        , live(updates)
        , changes(loop, api)
        , marks(loop, api, live)
        , positions(loop, storage, log, account, "issue-positions")
        , views(storage, log, account)
        , habits(std::move(ofReaders))
        , favorites(std::move(loves))
    {
        scope.connect(marks.changed, [this] { overviewChanged(); });
    }

    /** The row of the list of all marks that this is about, or null. */
    Json listed(const Json &given) const
    {
        const auto row = std::ranges::find_if(listedMarks, [&](const Json &mark) {
            if (mark["issueId"] != given["issueId"]) return false;
            if (const auto id = given["markId"].maybeString()) return mark["markId"].string() == *id;
            return mark["kind"].string() == "bookmark" && mark["page"] == given["page"];
        });
        return row == listedMarks.end() ? Json() : *row;
    }

    /** The removal takes the mark out of the list of all marks at once, by its id: another one of the page has a new id. */
    void removeMark(const Json &given, const OwnChanges::Report &report)
    {
        const auto ofIssue = marks.of(given["issueId"].string());
        const Json row = listed(given);
        const std::string which = given["markId"].maybeString().value_or(given["key"].string());
        const Json &known = which.empty() ? ofIssue->bookmark(intOf(given["page"])) : ofIssue->find(which);
        const Json &mark = known.isNull() ? row : known;
        const std::string id = row["markId"].string();
        if (!id.empty()) removedMarks.insert(id);
        auto removed = marks.whileKept(ofIssue, [this, id, report](std::expected<Json, Failure> outcome) {
            if (!outcome && removedMarks.erase(id) > 0) listChanged();
            report(std::move(outcome));
        });
        const int page = intOf(mark["page"].isNull() ? given["page"] : mark["page"]);
        if (mark["kind"].string() == "highlight") ofIssue->removeHighlight(which.empty() ? id : which, row, std::move(removed));
        else if (page > 0) ofIssue->remove(page, row["note"].string(given["note"].string()), std::move(removed));
        else return removed(refused("mark_gone", "This bookmark is no longer there."));
        listChanged();
    }

    void changeMark(const Json &given, const OwnChanges::Report &report)
    {
        const auto ofIssue = marks.of(given["issueId"].string());
        const std::string which = given["markId"].maybeString().value_or(given["key"].string());
        const auto color = given["color"].maybeString();
        const auto note = given.contains("note") ? std::optional(given["note"].string()) : std::nullopt;
        const Json &known = ofIssue->find(which);
        const Json mark = known.isNull() ? listed(given) : known;
        auto changed = marks.whileKept(ofIssue, [this, color, note, report](std::expected<Json, Failure> outcome) {
            if (const auto open = reader.lock(); open && outcome && color && !note) {
                open->select([&color](ReaderSelection &selection) { selection.say("Highlighted in " + *color); });
            }
            report(std::move(outcome));
        });
        if (which.empty()) return changed(refused("mark_gone", "This highlight is no longer there."));
        if (mark["kind"].string() == "bookmark") ofIssue->set(intOf(mark["page"]), note, false, std::move(changed));
        else ofIssue->changeHighlight(which, color, note, std::move(changed));
    }

    /** Brings back what a removal has answered as `restore`. */
    void restoreMark(const Json &given, const OwnChanges::Report &report)
    {
        const auto ofIssue = marks.of(given["issueId"].string());
        auto restored = marks.whileKept(ofIssue, report);
        const int page = intOf(given["page"]);
        if (given["kind"].string() != "highlight") {
            const auto note = given.contains("note") ? std::optional(given["note"].string()) : std::nullopt;
            const bool isNew = !note && !given["restores"].boolean() && !ofIssue->isBookmarked(page);
            if (isNew) {
                restored = [this, page, issueId = ofIssue->issueId(), restored = std::move(restored)](std::expected<Json, Failure> outcome) {
                    if (const auto open = readerOf(issueId); open && outcome) open->offerNote(page);
                    restored(std::move(outcome));
                };
            }
            return ofIssue->set(page, note, given["restores"].boolean(), std::move(restored));
        }
        Passage passage{.page = page, .text = given["text"].string(), .lines = {}};
        for (const Json &line : given["lines"].items()) passage.lines.push_back(pageBoxOf(line));
        ofIssue->addHighlight(passage, given["color"].string(), given["note"].string(), true, std::move(restored));
    }

    /** The reader of this issue, if it is the one that was opened last. */
    std::shared_ptr<IssueReader> readerOf(const std::string &issueId) const
    {
        const auto open = reader.lock();
        return open && open->issueId() == issueId ? open : nullptr;
    }

    Loop &loop;
    ApiClient &api;
    LiveUpdates &live;
    OwnChanges changes;
    SharedMarks<PageMarks> marks;
    ReadingPositions positions;
    ReaderViews views;
    std::shared_ptr<ReaderHabits> habits;
    std::shared_ptr<Favorites> favorites;
    /** The rows that the list of all marks showed last. */
    Json::Array listedMarks;
    /** The ids of those that were removed here and may stand in an earlier answer. */
    std::set<std::string> removedMarks;
    /** How many watch the overview of an issue, and its marks. */
    std::map<std::string, int> overviews;
    std::map<std::string, int> markLists;
    /** The reader that was opened last, which the operations act on. */
    std::weak_ptr<IssueReader> reader;
    /** The search in the issue of that reader, or the reader itself, is another one. */
    Signal<> searchChanged;
    /** The marks of an issue, the overview of that reader or its shown pages, or the reader itself, are others. */
    Signal<> overviewChanged;
    /** A mark leaves the list of all marks or comes back to it. */
    Signal<> listChanged;
    Scope scope;
};

using Shared = std::shared_ptr<Reading>;
/** By issue, how many watch something of it. */
using Watches = std::map<std::string, int>;

/** Counts one more until the connection goes. With the last one `ended` tells the open reader. */
std::shared_ptr<Connection> counted(const Shared &reading, Watches Reading::*watches, const std::string &issueId, void (*ended)(IssueReader &reader))
{
    ++((*reading).*watches)[issueId];
    return std::make_shared<Connection>([reading, watches, issueId, ended] {
        Watches &left = (*reading).*watches;
        if (--left[issueId] > 0) return;
        left.erase(issueId);
        if (const auto reader = reading->readerOf(issueId)) ended(*reader);
    });
}

/** The rows without the one that a choice is about. */
std::function<Json::Array(const Json::Array &)> without(std::string publicId)
{
    if (publicId.empty()) return {};
    return [publicId = std::move(publicId)](const Json::Array &rows) {
        Json::Array others = rows;
        std::erase_if(others, [&publicId](const Json &row) { return row["publicId"].string() == publicId; });
        return others;
    };
}

/** Without the issues of the other kind, which cannot be joined with this one. */
std::function<Json::Array(const Json::Array &)> onlyOf(std::function<Json::Array(const Json::Array &)> others, std::string kind)
{
    if (kind.empty()) return others;
    return [others = std::move(others), kind = std::move(kind)](const Json::Array &rows) {
        Json::Array kept = others ? others(rows) : rows;
        std::erase_if(kept, [&kind](const Json &row) { return row["kind"].string() != kind; });
        return kept;
    };
}

/** The member's own positions and corrections change what these reads show, and the server tells other devices only. */
ReadRules rulesFor(const Shared &reading, const char *gone = nullptr)
{
    ReadRules rules;
    rules.follow = [reading](const Json &, Resource &resource, Scope &scope) {
        reading->changes.follow(resource, scope);
        scope.connect(reading->positions.saved, [&resource] { resource.expire(); });
    };
    if (gone != nullptr) {
        rules.refused = [gone](Failure &failure) {
            if (failure.status == 404) failure.message = gone;
        };
    }
    return rules;
}

/** The same for titles, which can be loved. */
ReadRules rulesForTitles(const Shared &reading, const char *gone = nullptr)
{
    ReadRules rules = rulesFor(reading, gone);
    rules.follow = [reading, follow = std::move(rules.follow)](const Json &parameters, Resource &resource, Scope &scope) {
        follow(parameters, resource, scope);
        reading->favorites->follow("publication", parameters["publicationId"].string(), resource, scope);
    };
    return rules;
}

/** The same for the issues of a title, which say why there are none. */
ReadRules rulesForIssues(const Shared &reading)
{
    ReadRules rules = rulesFor(reading);
    rules.complete = [](Json &state, const Json &given) {
        const bool isEmpty = state["rows"].empty() && !state["loading"].boolean() && state["failure"].isNull();
        const char *const sentence = given["unread"].boolean() ? "You have read all issues of this title." : "This title has no issues.";
        state.member("value").set("message", isEmpty ? sentence : "");
    };
    return rules;
}

void addReads(NamedRoutes &routes, const Shared &reading)
{
    // The answers hold the member's positions. A change of the catalog reaches this family too.
    const std::vector<std::string> families{"activity"};
    const auto issues = [families](Json &parameters, std::string path, std::string failure) -> ResourceRequest {
        return {
            .path = std::move(path),
            .parts = Parts::Page,
            .size = kRows,
            .families = families,
            .describeRow = [words = dateWordsOf(parameters.take("dates"))](Json &issue) { describeIssue(issue, words); },
            .failure = std::move(failure),
        };
    };
    const auto ofTitle = [issues](Json &parameters) {
        if (parameters.take("order").string() == "oldest") parameters.set("sort", "date_asc");
        if (parameters.take("unread").boolean()) parameters.set("unread", true);
        return issues(parameters, "/api/reading/publications/{publicationId}/issues", "Issues could not be loaded.");
    };

    routes.read("reading.continueReading", [issues](Json &parameters) {
        return issues(parameters, "/api/user/continue-reading", "The issues you are reading could not be loaded.");
    }, rulesFor(reading));
    // The server tells the issues that were read last. One that lies behind these is not offered.
    ReadRules begun = rulesFor(reading);
    begun.complete = [](Json &state, const Json &) {
        const Json &issue = state["rows"].at(0);
        Json offer;
        if (!issue.isNull()) {
            const std::string page = "page " + std::to_string(issue["reading"]["page"].integer());
            const std::string line = issue["issueLine"].string();
            offer = Json::object({{"issueId", issue["publicId"]}, {"text", line.empty() ? "Continue, " + page : "Continue " + line + ", " + page}});
        }
        state.set("value", Json::object({{"offer", std::move(offer)}}));
    };
    routes.read("reading.begunIssue", [issues](Json &parameters) {
        const std::string publicationId = parameters.take("publicationId").string();
        const bool isBegun = parameters.take("startedCount").integer() > 0;
        ResourceRequest request = issues(parameters, isBegun ? "/api/user/continue-reading" : "", "The issues you are reading could not be loaded.");
        request.size = 100;
        request.arrange = [publicationId](const Json::Array &rows) {
            const auto own = std::ranges::find_if(rows, [&publicationId](const Json &row) { return row["publication"]["publicId"].string() == publicationId; });
            return own == rows.end() ? Json::Array() : Json::Array{*own};
        };
        return request;
    }, std::move(begun));
    routes.read("reading.publications", [families](Json &parameters) -> ResourceRequest {
        if (parameters["q"].string().empty()) parameters.remove("q");
        if (parameters.take("lovedFirst").boolean()) parameters.set("sort", "loved_desc");
        return {
            .path = "/api/reading/publications",
            .parts = Parts::Page,
            .size = kRows,
            .families = families,
            .describeRow = [words = dateWordsOf(parameters.take("dates"))](Json &publication) { describePublication(publication, words); },
            .arrange = without(parameters.take("except").string()),
            .failure = "Titles could not be loaded.",
        };
    }, rulesForTitles(reading));
    routes.read("reading.publication", [families](Json &parameters) -> ResourceRequest {
        return {
            .path = "/api/reading/publications/{publicationId}",
            .families = families,
            .describeValue = [words = dateWordsOf(parameters.take("dates"))](Json &publication) { describePublication(publication, words); },
            .failure = "This title could not be loaded.",
        };
    }, rulesForTitles(reading, "This title is no longer in your libraries."));
    routes.read("reading.issues", [ofTitle](Json &parameters) {
        ResourceRequest request = ofTitle(parameters);
        request.arrange = onlyOf(without(parameters.take("except").string()), parameters.take("kind").string());
        return request;
    }, rulesForIssues(reading));
    routes.read("reading.issuesByYear", [ofTitle](Json &parameters) {
        const bool oldestFirst = parameters["order"].string() == "oldest";
        ResourceRequest request = ofTitle(parameters);
        request.arrange = [oldestFirst](const Json::Array &rows) { return issuesByYear(rows, oldestFirst); };
        return request;
    }, rulesForIssues(reading));
    routes.read("reading.issue", [families](Json &parameters) -> ResourceRequest {
        return {
            .path = "/api/reading/issues/{issueId}",
            .families = families,
            .describeValue = [words = dateWordsOf(parameters.take("dates"))](Json &issue) { describeIssue(issue, words); },
            .failure = "The issue could not be loaded.",
        };
    }, rulesFor(reading, "This issue is no longer in your libraries."));
    routes.read("reading.search", [families](Json &parameters) -> ResourceRequest {
        const std::string words = searchedWords(parameters.take("q").string());
        return {
            .path = words.empty() ? "" : "/api/reading/search",
            .parameters = Json::object({{"q", words}}),
            .families = families,
            .describeValue = [words = dateWordsOf(parameters.take("dates"))](Json &found) { describeFoundIssues(found, words); },
            .failure = kPagesNotSearched,
        };
    }, rulesFor(reading));
    routes.read("reading.allMarks", [](Json &parameters) -> ResourceRequest {
        const std::string words(trimmed(parameters.take("q").string()));
        if (!words.empty()) parameters.set("q", words);
        parameters.take("keys");
        return {
            .path = "/api/user/reading-marks",
            .parts = Parts::Page,
            .size = kRows,
            .families = {"marks"},
            .describeRow = [words = dateWordsOf(parameters.take("dates"))](Json &mark) { describeListedMark(mark, words); },
            .failure = "The bookmarks could not be loaded.",
        };
    }, {
        .follow = [reading](const Json &, Resource &resource, Scope &scope) { reading->marks.changes().follow(resource, scope); },
        .complete = [reading](Json &state, const Json &given) {
            dropMarks(state, reading->removedMarks);
            reading->listedMarks = state["rows"].items();
            const bool isEmpty = reading->listedMarks.empty() && !state["loading"].boolean() && state["failure"].isNull();
            state.member("value").set("message", isEmpty ? noMarksText(given["q"].string(), given["keys"].boolean()) : std::string());
        },
        .dependsOn = {&reading->listChanged},
    });
    routes.read("reading.review", [](Json &parameters) -> ResourceRequest {
        return {
            .path = "/api/admin/reading/review",
            .parts = Parts::Page,
            .size = kRows,
            .families = {"catalog"},
            .describeRow = [words = dateWordsOf(parameters.take("dates"))](Json &review) { describeReadingReview(review, words); },
            .failure = "Reading reviews could not be loaded.",
        };
    }, rulesFor(reading));
}

void addCorrections(Registry &names, const Shared &reading)
{
    const auto add = [&](const char *name, std::initializer_list<const char *> needed, const char *method, const char *path,
                         std::function<std::expected<Json, Failure>(const Json &given)> bodyOf) {
        addChange(names, name, needed, [reading, method, path, bodyOf = std::move(bodyOf)](const Json &given, const OwnChanges::Report &report) {
            auto request = filledRequest(method, path, given, [&](const Json &) { return bodyOf(given); });
            if (!request) return report(std::unexpected(std::move(request.error())));
            reading->changes.send(std::move(*request), "The correction could not be saved. Try again.", report);
        });
    };
    add("reading.renamePublication", {"publicationId"}, "PATCH", "/api/admin/reading/publications/{publicationId}", [](const Json &given) {
        return titleChanges(given["publication"], given);
    });
    add("reading.correctIssue", {"issueId", "fields"}, "PATCH", "/api/admin/reading/issues/{issueId}", [](const Json &given) {
        return designationChanges(issueKindOf(given["kind"].string()), given["designation"], given["fields"]);
    });
    add("reading.moveIssue", {"issueId"}, "PATCH", "/api/admin/reading/issues/{issueId}", [](const Json &given) -> std::expected<Json, Failure> {
        if (const auto publication = given["publication"].maybeString()) return Json::object({{"publication", *publication}});
        const std::string title(trimmed(given["newPublicationTitle"].string()));
        if (title.empty()) return refused("title_missing", "Choose a title, or enter a new one.");
        return Json::object({{"newPublicationTitle", title}});
    });
    add("reading.joinIssue", {"issueId", "issue"}, "POST", "/api/admin/reading/issues/{issueId}/join", [](const Json &given) {
        return Json::object({{"issue", given["issue"]}});
    });
    add("reading.separateCopy", {"issueId", "copy"}, "POST", "/api/admin/reading/issues/{issueId}/separate", [](const Json &given) {
        return Json::object({{"copy", given["copy"]}});
    });
    names.addAction("reading.designationForm", [](const NamedCall &call) {
        const Json &given = call.parameters;
        return NamedReply{.value = designationForm(issueKindOf(given["kind"].string()), given["designation"], given["fields"])};
    });
    names.addAction("reading.titleForm", [](const NamedCall &call) {
        return NamedReply{.value = titleForm(call.parameters["publication"], call.parameters)};
    });
}

void addReadMark(Registry &names, const Shared &reading)
{
    addChange(names, "reading.setRead", {"issueId", "read"}, [reading](const Json &given, const OwnChanges::Report &report) {
        const bool read = given["read"].boolean();
        const std::string sentence = std::string("Could not mark the issue as ") + (read ? "read" : "unread") + ". Try again.";
        reading->changes.send(jsonRequest("PUT", "/api/reading/issues/" + percentEncoded(given["issueId"].string()) + "/read", Json::object({{"read", read}})),
                              sentence, report);
    });
}

/** `48 issues were marked as read` for example. */
std::string changedIssuesText(std::int64_t count, const char *one, const char *several)
{
    return countText(count, "issue", "issues") + (count == 1 ? one : several);
}

void addReadAll(Registry &names, const Shared &reading)
{
    addChange(names, "reading.markAllRead", {"publicationId"}, [reading](const Json &given, const OwnChanges::Report &report) {
        const std::string id = given["publicationId"].string();
        reading->changes.send(jsonRequest("PUT", "/api/reading/publications/" + percentEncoded(id) + "/read", Json::object()),
                              "The issues could not be marked as read. Try again.", [id, report](std::expected<Json, Failure> outcome) {
            if (!outcome) return report(std::move(outcome));
            const std::int64_t count = (*outcome)["issues"].integer();
            Json answer = Json::object({{"message", "All issues are read already."}, {"restore", nullptr}});
            if (count > 0) {
                answer.set("message", changedIssuesText(count, " was marked as read", " were marked as read"));
                // The time names the issues of this step, and no later answer has it.
                answer.set("restore", Json::object({{"publicationId", id}, {"readAt", (*outcome)["readAt"]}, {"places", (*outcome)["places"]}}));
            }
            report(std::move(answer));
        });
    });
    addChange(names, "reading.undoAllRead", {"publicationId", "readAt"}, [reading](const Json &given, const OwnChanges::Report &report) {
        Json body = Json::object({{"readAt", given["readAt"]}, {"places", Json::array()}});
        if (given["places"].isArray()) body.set("places", given["places"]);
        reading->changes.send(jsonRequest("POST", "/api/reading/publications/" + percentEncoded(given["publicationId"].string()) + "/read/undo", body),
                              "The issues could not be marked as unread. Try again.", [report](std::expected<Json, Failure> outcome) {
            if (!outcome) return report(std::move(outcome));
            const std::int64_t count = (*outcome)["issues"].integer();
            const std::string message = count == 0 ? "Nothing was changed." : changedIssuesText(count, " is unread again", " are unread again");
            report(Json::object({{"message", message}}));
        });
    });
}

void addIssueView(Registry &names, const Shared &reading, Loop &loop)
{
    names.addState("reading.issueView", loop, [reading](const NamedCall &call) -> std::function<Json()> {
        return [reading, kind = issueKindOf(call.parameters["kind"].string())] { return describedIssueView(reading->views.chosenIssues(), kind); };
    }, reading->views.changed);
    names.addAction("reading.setIssueView", [reading](const NamedCall &call) -> NamedOutcome {
        if (!reading->views.chooseIssues(call.parameters)) return refused("invalid_view", "The list has no such view.");
        return NamedReply{};
    });
}

void addMarks(Registry &names, const Shared &reading, Loop &loop)
{
    names.addState("reading.marks", loop, [reading](const NamedCall &call) -> std::function<Json()> {
        const std::string issueId = call.parameters["issueId"].string();
        const auto watch = reading->marks.watch(issueId, call);
        auto list = counted(reading, &Reading::markLists, issueId, [](IssueReader &reader) { reader.seeMarks(0, -1); });
        return [watch, list = std::move(list), reading, issueId, namesKey = call.parameters["keys"].boolean()] {
            const auto reader = reading->readerOf(issueId);
            return reader ? reader->marksState(namesKey) : watch->marks->state({}, 0, noMarksYet(true, namesKey));
        };
    }, reading->overviewChanged);
    addChange(names, "reading.setBookmark", {"issueId", "page"}, [reading](const Json &given, const OwnChanges::Report &report) {
        reading->restoreMark(given, report);
    });
    addChange(names, "reading.restoreMark", {"issueId", "page"}, [reading](const Json &given, const OwnChanges::Report &report) {
        reading->restoreMark(given, report);
    });
    addChange(names, "reading.changeMark", {"issueId"}, [reading](const Json &given, const OwnChanges::Report &report) {
        reading->changeMark(given, report);
    });
    addChange(names, "reading.removeMark", {"issueId"}, [reading](const Json &given, const OwnChanges::Report &report) {
        reading->removeMark(given, report);
    });
}

void addOverview(Registry &names, const Shared &reading, Loop &loop)
{
    names.addState("reading.overview", loop, [reading](const NamedCall &call) -> std::function<Json()> {
        const std::string issueId = call.parameters["issueId"].string();
        auto watch = counted(reading, &Reading::overviews, issueId, [](IssueReader &reader) { reader.overlook(0, 0); });
        return [watch = std::move(watch), reading, issueId] {
            if (const auto reader = reading->readerOf(issueId)) return reader->overview();
            return Json::object({{"loading", true}, {"current", 0}, {"rightToLeft", false}, {"paired", false}, {"pages", Json::array()}});
        };
    }, reading->overviewChanged);
}

StagePoint pointOf(const Json &given)
{
    return {.x = given["x"].number(), .y = given["y"].number()};
}

void touch(ReaderHands &hands, const Json &given)
{
    const std::string phase = given["phase"].string();
    const std::int64_t id = given["id"].integer();
    const milliseconds time(static_cast<std::int64_t>(given["time"].number()));
    if (phase == "down") hands.down(id, pointOf(given), given["mouse"].boolean());
    else if (phase == "move") hands.moved(id, pointOf(given), time);
    else if (phase == "up") hands.up(id, pointOf(given), time);
    else if (phase == "cancel") hands.cancelled(id);
}

void addReader(Registry &names, const Shared &reading, Loop &loop, ApiClient &api)
{
    names.addState("reading.reader", [reading, &loop, &api](const NamedCall &call, const Registry::Report &report) {
        struct Watch
        {
            /** The reader reports to it when it goes. */
            Shared reading;
            std::shared_ptr<IssueReader> reader;
            Scope scope;
        };
        auto watch = std::make_shared<Watch>();
        watch->reading = reading;
        const auto asked = maybeInt(call.parameters["page"]).and_then([](int page) { return page > 0 ? std::optional(page) : std::nullopt; });
        watch->reader = std::make_shared<IssueReader>(loop, api, reading->live, reading->positions, reading->views, reading->habits->bookViews,
                                                      reading->marks.of(call.parameters["issueId"].string()),
                                                      IssueReader::Opening{.page = asked, .searched = call.parameters["q"].string(),
                                                                           .mark = call.parameters["markId"].string(), .scrolls = call.parameters["scrolls"].boolean(),
                                                                           .words = dateWordsOf(call.parameters["dates"])});
        reading->habits->searches.remember(searchedWords(call.parameters["q"].string()));
        reading->reader = watch->reader;
        watch->scope.connect(watch->reader->searchChanged, [reading = reading.get()] { reading->searchChanged(); });
        watch->scope.connect(watch->reader->overviewChanged, [reading = reading.get()] { reading->overviewChanged(); });
        reading->searchChanged();
        reading->overviewChanged();
        const bool once = !call.commands;
        const auto tell = [reader = watch->reader.get(), report, once] {
            Json state = reader->state();
            if (!once || state["status"].string() != "opening") report(NamedReply{.value = std::move(state)});
        };
        watch->scope.connect(watch->reader->changed, tell);
        if (!once) {
            watch->scope.connect(*call.commands, [reader = watch->reader.get()](WatchCommand command) {
                if (command == WatchCommand::Retry) reader->retry();
                if (command == WatchCommand::Show) reader->setShown(true);
                if (command == WatchCommand::Hide) reader->setShown(false);
            });
        }
        tell();
        return Connection([watch]() mutable { watch.reset(); });
    });

    names.addState("reading.readerSearch", loop, [reading] {
        const auto reader = reading->reader.lock();
        return reader ? reader->searchState() : Json::object();
    }, reading->searchChanged);

    using Act = void (*)(IssueReader &reader, const Json &given);
    const auto act = [&](const char *name, Act action) {
        names.addAction(name, [reading, action](const NamedCall &call) -> NamedOutcome {
            const auto reader = reading->reader.lock();
            if (!reader || !reader->isOpen()) return refused("not_possible", "No issue is open.");
            action(*reader, call.parameters);
            return NamedReply{};
        });
    };
    names.addAction("reading.resize", [reading](const NamedCall &call) -> NamedOutcome {
        const Json &given = call.parameters;
        const auto reader = reading->reader.lock();
        if (!reader) return refused("not_possible", "No issue is open.");
        reader->resize({.width = given["width"].number(), .height = given["height"].number()}, given["pixelRatio"].number(1));
        return NamedReply{};
    });
    names.addAction("reading.cover", [reading](const NamedCall &call) -> NamedOutcome {
        const auto reader = reading->reader.lock();
        if (!reader) return refused("not_possible", "No issue is open.");
        reader->setCovered(call.parameters["covered"].boolean(true));
        return NamedReply{};
    });
    act("reading.turn", [](IssueReader &reader, const Json &given) {
        reader.change([step = given["step"].integer(1)](ReaderPages &pages) { pages.turn(step < 0 ? -1 : 1); });
    });
    act("reading.goTo", [](IssueReader &reader, const Json &given) {
        const int page = given["step"].isNull() ? intOf(given["page"]) : reader.pageOfStep(intOf(given["step"]));
        if (given["jump"].boolean(true)) reader.goTo(page, given["markId"].string());
        else reader.change([page](ReaderPages &pages) { pages.turnTo(page); });
    });
    act("reading.scrolled", [](IssueReader &reader, const Json &given) {
        reader.change([at = StagePoint{.x = given["left"].number(), .y = given["top"].number()}](ReaderPages &pages) { pages.scrolledTo(at); });
    });
    act("reading.goBack", [](IssueReader &reader, const Json &) { reader.change([](ReaderPages &pages) { pages.goBack(); }); });
    act("reading.marksSight", [](IssueReader &reader, const Json &given) { reader.seeMarks(intOf(given["first"]), maybeInt(given["last"]).value_or(-1)); });
    act("reading.overviewSight", [](IssueReader &reader, const Json &given) { reader.overlook(intOf(given["first"]), intOf(given["last"])); });
    names.addAction("reading.press", [reading](const NamedCall &call) -> NamedOutcome {
        const auto reader = reading->reader.lock();
        if (!reader || !reader->isOpen()) return refused("not_possible", "No issue is open.");
        const Json &given = call.parameters;
        const auto pressed = reader->press(given["key"].string(), given["extends"].boolean(), {.atStart = given["atStart"].boolean(), .atEnd = given["atEnd"].boolean()});
        return NamedReply{.value = Json::object({{"taken", pressed.isTaken}, {"textBy", pressed.textBy}})};
    });
    names.addAction("reading.setView", [reading](const NamedCall &call) -> NamedOutcome {
        if (!reading->views.choose(call.parameters)) return refused("invalid_view", "The reader has no such view.");
        // The size that is chosen already leads back from an enlarged page too.
        const auto reader = reading->reader.lock();
        if (reader && !call.parameters["fit"].isNull()) reader->change([](ReaderPages &pages) { pages.endZoom(); });
        return NamedReply{};
    });
    names.addAction("reading.switchFit", [reading](const NamedCall &) {
        // The text in the place of the pages has a size of its own, which the member would not see change.
        if (const auto reader = reading->reader.lock(); reader && reader->isAsText()) return NamedReply{};
        reading->views.choose(Json::object({{"fit", reading->views.chosen().fit == PageFit::Page ? "width" : "page"}}));
        return NamedReply{};
    });
    names.addAction("reading.setDirection", [reading](const NamedCall &call) -> NamedOutcome {
        const auto reader = reading->reader.lock();
        if (!reader || !reader->isOpen()) return refused("not_possible", "No issue is open.");
        const auto direction = readingDirectionOf(call.parameters["direction"].string());
        if (!direction) return refused("invalid_view", "The reader has no such view.");
        reader->chooseDirection(*direction);
        return NamedReply{};
    });
    act("reading.shiftPairs", [](IssueReader &reader, const Json &) { reader.change([](ReaderPages &pages) { pages.shiftPairs(); }); });
    act("reading.zoom", [](IssueReader &reader, const Json &given) {
        reader.zoomBy(given["factor"].number(1), pointOf(given));
    });
    act("reading.touch", [](IssueReader &reader, const Json &given) {
        reader.touch([&given](ReaderHands &hands) { touch(hands, given); });
    });
    act("reading.wheel", [](IssueReader &reader, const Json &given) {
        reader.touch([&given](ReaderHands &hands) {
            const auto time = given["time"].maybeNumber().transform([](double at) { return milliseconds(static_cast<std::int64_t>(at)); });
            hands.wheel(pointOf(given), given["right"].number(), given["down"].number(), given["zooms"].boolean(), time);
        });
    });
    act("reading.readAsText", [](IssueReader &reader, const Json &given) { reader.readAsText(given["on"].boolean(true)); });
    act("reading.goToFind", [](IssueReader &reader, const Json &given) { reader.goToFind(intOf(given["page"])); });
    act("reading.endNoteOffer", [](IssueReader &reader, const Json &) { reader.offerNote(0); });
    const auto ask = [&](const char *name, std::function<Json(IssueReader &reader, const Json &given)> answer) {
        names.addAction(name, [reading, answer = std::move(answer)](const NamedCall &call) -> NamedOutcome {
            const auto reader = reading->reader.lock();
            if (!reader || !reader->isOpen()) return refused("not_possible", "No issue is open.");
            return NamedReply{.value = answer(*reader, call.parameters)};
        });
    };
    const auto find = [reading](IssueReader &reader, std::string_view words) {
        reader.find(words);
        reading->habits->searches.remember(reader.searched());
    };
    ask("reading.find", [find](IssueReader &reader, const Json &given) {
        find(reader, given["q"].string());
        return Json();
    });
    ask("reading.enterSearch", [find](IssueReader &reader, const Json &given) {
        const std::string words = given["q"].string();
        const bool isStep = !reader.searched().empty() && searchedWords(words) == reader.searched() && reader.stepFind(1);
        if (!isStep) find(reader, words);
        return Json::object({{"stepped", isStep}});
    });
    ask("reading.findSelected", [find](IssueReader &reader, const Json &) {
        const std::string words = searchedPassage(reader.selection()->text());
        reader.select([](ReaderSelection &selection) { selection.clear(); });
        if (!words.empty()) find(reader, words);
        return Json::object({{"words", words}});
    });
    ask("reading.stepFind", [](IssueReader &reader, const Json &given) {
        return Json::object({{"stepped", reader.stepFind(given["step"].integer(1) < 0 ? -1 : 1)}});
    });
    ask("reading.nameStep", [](IssueReader &reader, const Json &given) { return reader.nameOfStep(intOf(given["step"])); });
    ask("reading.marksText", [](IssueReader &reader, const Json &) { return Json::object({{"text", reader.marksText()}, {"message", "Copied"}}); });
    act("reading.retryPage", [](IssueReader &reader, const Json &given) { reader.retryPage(intOf(given["page"])); });
    act("reading.retryShown", [](IssueReader &reader, const Json &) { reader.retryShown(); });
    names.addAction("reading.picture", [reading](const NamedCall &call) -> NamedOutcome {
        const Json &given = call.parameters;
        const auto reader = reading->reader.lock();
        const PagePictures::Picture *const picture = reader && reader->issueId() == given["issueId"].string()
            ? reader->picture(intOf(given["page"]), intOf(given["width"])) : nullptr;
        if (picture == nullptr) return refused("not_possible", "The page has gone.");
        return NamedReply{.body = picture->bytes, .bodyType = picture->type};
    });
}

void addSelection(Registry &names, const Shared &reading)
{
    using Select = void (*)(ReaderSelection &selection, const Json &given);
    const auto select = [&](const char *name, Select change) {
        names.addAction(name, [reading, change](const NamedCall &call) -> NamedOutcome {
            const auto reader = reading->reader.lock();
            if (!reader || !reader->isOpen()) return refused("not_possible", "No issue is open.");
            reader->select([&](ReaderSelection &selection) { change(selection, call.parameters); });
            return NamedReply{};
        });
    };
    select("reading.select", [](ReaderSelection &selection, const Json &given) {
        const std::string phase = given["phase"].string();
        if (phase == "down") selection.takeHandle(given["handle"].string() == "start", pointOf(given));
        else if (phase == "move") selection.selectTo(pointOf(given));
        else selection.endSelecting();
    });
    select("reading.clearSelection", [](ReaderSelection &selection, const Json &) { selection.clear(); });
    select("reading.openHighlight", [](ReaderSelection &selection, const Json &given) {
        selection.open(given["markId"].maybeString().value_or(given["key"].string()));
    });
    const auto ask = [&](const char *name, Json (*answer)(const ReaderSelection &selection, const Json &given)) {
        names.addAction(name, [reading, answer](const NamedCall &call) -> NamedOutcome {
            const auto reader = reading->reader.lock();
            if (!reader || reader->selection() == nullptr) return refused("not_possible", "No issue is open.");
            return NamedReply{.value = answer(*reader->selection(), call.parameters)};
        });
    };
    ask("reading.pointAt", [](const ReaderSelection &selection, const Json &given) { return selection.pointAt(pointOf(given)); });
    ask("reading.selectedText", [](const ReaderSelection &selection, const Json &) {
        return Json::object({{"text", selection.text()}, {"message", "Copied"}});
    });
    addChange(names, "reading.highlight", {"color"}, [reading](const Json &given, const OwnChanges::Report &report) {
        const auto reader = reading->reader.lock();
        if (!reader || !reader->isOpen()) return report(refused("not_possible", "No issue is open."));
        auto made = reading->marks.whileKept(reading->marks.of(reader->issueId()), report);
        reader->select([&](ReaderSelection &selection) { selection.highlight(given["color"].string(), given["note"].string(), std::move(made)); });
    });
}

} // namespace

void addReadingNames(Registry &names, Loop &loop, SignedInAccount &account, LiveUpdates &live, Storage &storage, Log &log,
                     std::shared_ptr<Favorites> favorites, std::shared_ptr<ReaderHabits> habits)
{
    ApiClient &api = account.api();
    const auto reading = std::make_shared<Reading>(loop, account, live, storage, log, std::move(favorites), std::move(habits));
    NamedRoutes routes(names, loop, api, live);
    addReads(routes, reading);
    addSearch(names, loop, api, live, "search.reading", {
        .lists = readingSearch,
        .follow = rulesForTitles(reading).follow,
        .complete = [](ResourceState &state, const Json &given) { state.value.set("message", readingSearchMessage(state, given)); },
    });
    addReadMark(names, reading);
    addReadAll(names, reading);
    addIssueView(names, reading, loop);
    addCorrections(names, reading);
    addReader(names, reading, loop, api);
    addMarks(names, reading, loop);
    addOverview(names, reading, loop);
    addSelection(names, reading);
}

void addReadingFileName(Registry &names, Loop &loop, ApiClient &api, Files &files)
{
    addSavedFile(names, loop, api, files, "reading.saveFile", "/api/reading/issues/{issueId}/file", "Could not download the issue. Try again.");
}

} // namespace baander::client
