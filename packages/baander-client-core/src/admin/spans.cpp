#include "baander/client/admin/spans.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"
#include "baander/client/base/time.h"

#include <algorithm>
#include <array>
#include <charconv>
#include <limits>
#include <map>
#include <set>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr std::array kKinds{"Internal", "Client", "Server", "Producer", "Consumer"};

std::int64_t startOf(const Json &span) { return span["start_time_us"].integer(); }
std::int64_t lengthOf(const Json &span) { return span["duration_us"].integer(); }

std::int64_t integerIn(const std::string &text, std::int64_t fallback)
{
    std::int64_t value = 0;
    const char *end = text.data() + text.size();
    const auto read = std::from_chars(text.data(), end, value);
    return read.ec == std::errc() && read.ptr == end ? value : fallback;
}

std::string textOf(const Json &value)
{
    return value.isNumber() ? value.dump() : value.string();
}

/** `0 µs`, `0.042 ms`, `12.5 ms`: a short span keeps its digits. */
std::string lengthText(std::int64_t microseconds)
{
    if (microseconds == 0) return "0 \u00b5s";
    const bool isShort = microseconds > 0 && microseconds < 100;
    return fixedText(static_cast<double>(microseconds) / 1000, isShort ? 3 : 1) + " ms";
}

/** `2026-12-22 10:00:00.000123 UTC` */
std::string timeText(std::int64_t microseconds)
{
    const auto time = std::chrono::floor<milliseconds>(std::chrono::microseconds(microseconds));
    std::string text = isoTime(WallTime(time));
    text.pop_back();
    std::ranges::replace(text, 'T', ' ');
    const std::string rest = std::to_string(microseconds - std::chrono::microseconds(time).count());
    return text + std::string(3 - rest.size(), '0') + rest + " UTC";
}

/** One trace, whose spans are named by their place in the list. */
class Trace
{
public:
    explicit Trace(Json::Array &all) : all_(all) {}

    void add(std::size_t span) { members_.push_back(span); }

    void place()
    {
        std::ranges::sort(members_, [this](std::size_t left, std::size_t right) {
            const std::int64_t leftStart = startOf(all_[left]);
            const std::int64_t rightStart = startOf(all_[right]);
            return leftStart != rightStart ? leftStart < rightStart : idOf(left) < idOf(right);
        });
        for (const std::size_t span : members_) {
            byId_.emplace(idOf(span), span);
            start_ = std::min(start_, startOf(all_[span]));
            end_ = std::max(end_, startOf(all_[span]) + lengthOf(all_[span]));
        }
        std::vector<std::size_t> roots;
        for (const std::size_t span : members_) {
            const auto parent = parentOf(span);
            if (parent == byId_.end()) roots.push_back(span);
            else children_[parent->second].push_back(span);
        }
        for (const std::size_t span : roots) placeBranch(span);
        // What is left names each other as parents.
        for (const std::size_t span : members_) placeBranch(span);
        summarize();
    }

private:
    std::string idOf(std::size_t span) const { return all_[span]["span_id"].string(); }
    std::map<std::string, std::size_t>::const_iterator parentOf(std::size_t span) const
    {
        const std::string parent = all_[span]["parent_span_id"].string();
        return parent.empty() ? byId_.end() : byId_.find(parent);
    }

    /** Has a stack of its own, as a trace can be deeper than the call stack. */
    void placeBranch(std::size_t top)
    {
        std::vector<std::pair<std::size_t, int>> open{{top, 0}};
        while (!open.empty()) {
            const auto [span, depth] = open.back();
            open.pop_back();
            if (!placed_.insert(span).second) continue;
            const std::vector<std::size_t> &children = children_[span];
            describe(span, depth, children.size());
            for (auto child = children.rbegin(); child != children.rend(); ++child) open.emplace_back(*child, depth + 1);
        }
    }

    void describe(std::size_t span, int depth, std::size_t childCount)
    {
        const auto parent = parentOf(span);
        const bool missingParent = parent == byId_.end() && all_[span]["parent_span_id"].maybeString().has_value();
        if (first_ == kNone || (rootMissing_ && !missingParent && depth == 0)) {
            first_ = span;
            rootMissing_ = missingParent;
        }
        depth_ = std::max(depth_, depth + 1);
        const double total = static_cast<double>(std::max<std::int64_t>(1, end_ - start_));
        const std::int64_t offset = startOf(all_[span]) - start_;
        Json place = Json::object({
            {"order", placed_.size() - 1},
            {"depth", depth},
            {"childCount", childCount},
            {"parentKey", depth > 0 ? all_[parent->second]["key"] : Json("")},
            {"missingParent", missingParent},
            {"offset", static_cast<double>(offset) / total},
            {"length", static_cast<double>(lengthOf(all_[span])) / total},
            {"offsetText", lengthText(offset)},
        });
        if (placed_.size() == 1) head_ = span;
        all_[span].set("trace", std::move(place));
    }

    void summarize()
    {
        std::set<std::string> services;
        for (const std::size_t span : members_) services.insert(all_[span]["service"].string());
        const Json &first = all_[first_];
        Json summary = Json::object({
            {"title", first["service"].string() + ": " + first["operation_name"].string() + "  " + first["trace_id"].string().substr(0, 7)},
            {"startText", timeText(start_)},
            {"duration", end_ - start_},
            {"durationText", lengthText(end_ - start_)},
            {"services", services.size()},
            {"depth", depth_},
            {"spans", members_.size()},
            {"rootMissing", rootMissing_},
        });
        all_[head_].member("trace").set("summary", std::move(summary));
    }

    static constexpr std::size_t kNone = std::numeric_limits<std::size_t>::max();

    Json::Array &all_;
    std::vector<std::size_t> members_;
    std::map<std::string, std::size_t> byId_;
    std::map<std::size_t, std::vector<std::size_t>> children_;
    std::set<std::size_t> placed_;
    std::int64_t start_ = std::numeric_limits<std::int64_t>::max();
    std::int64_t end_ = std::numeric_limits<std::int64_t>::min();
    /** The span that names the trace: the first whose parent is not missing, if there is one. */
    std::size_t first_ = kNone;
    bool rootMissing_ = false;
    /** The span that comes first in the waterfall. */
    std::size_t head_ = 0;
    int depth_ = 0;
};

} // namespace

void describeSpan(Json &span)
{
    const std::string status = textOf(span["attributes"]["http.response.status_code"]);
    const std::string kind = textOf(span["kind"]);
    const auto kindNumber = static_cast<std::size_t>(integerIn(kind, -1));
    const std::string file = span["file_path"].string();
    const std::int64_t line = span["line_number"].integer();
    const bool refused = integerIn(status, 0) >= 400;
    const bool isError = refused || lowered(span["status_code"].string()) == "error";
    span.set("key", span["trace_id"].string() + ':' + span["span_id"].string());
    span.set("httpStatus", status);
    span.set("isError", isError);
    span.set("errorLabel", refused ? "Error " + status : isError ? "Error" : "");
    span.set("kindName", kindNumber < kKinds.size() ? kKinds[kindNumber] : kind);
    span.set("durationText", lengthText(lengthOf(span)));
    span.set("shortDurationText", microsecondsText(static_cast<double>(lengthOf(span))));
    span.set("startText", timeText(startOf(span)));
    span.set("sourceText", file.empty() || line == 0 ? file : file + ':' + std::to_string(line));
}

Json::Array placedInTraces(const Json::Array &spans)
{
    Json::Array placed = spans;
    std::map<std::string, Trace> traces;
    for (std::size_t at = 0; at < placed.size(); ++at) {
        traces.try_emplace(placed[at]["trace_id"].string(), placed).first->second.add(at);
    }
    for (auto &[id, trace] : traces) trace.place();
    return placed;
}

Json spanDurations(const Json &entered)
{
    Json durations = Json::object({{"min", nullptr}, {"max", nullptr}, {"minError", ""}, {"maxError", ""}});
    for (const char *limit : {"min", "max"}) {
        const std::string text(trimmed(entered[limit].string()));
        if (text.empty()) continue;
        const auto length = enteredNumber(text);
        if (length && length->number() >= 0) durations.set(limit, length->number() * 1000);
        else durations.set(std::string(limit) + "Error", "Enter zero or more milliseconds.");
    }
    if (durations["min"].isNumber() && durations["max"].isNumber() && durations["min"].number() > durations["max"].number()) {
        durations.set("maxError", "Less than the minimum.");
    }
    durations.set("valid", durations["minError"].string().empty() && durations["maxError"].string().empty());
    return durations;
}

} // namespace baander::client
