#include "baander/client/library/book_files.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/time.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

namespace {

/** An address is replaced this long before it runs out, so that no file is asked for in its last moment. */
constexpr seconds kAhead{600};
/** The largest pictures and fonts take a while on a slow connection. */
constexpr seconds kPatience{60};

using Type = std::pair<std::string_view, std::string_view>;
constexpr auto kResources = std::to_array<Type>({
    {"jpg", "image/jpeg"}, {"png", "image/png"}, {"gif", "image/gif"}, {"webp", "image/webp"}, {"avif", "image/avif"}, {"svg", "image/svg+xml"},
    {"ttf", "font/ttf"}, {"otf", "font/otf"}, {"ttc", "font/collection"}, {"woff", "font/woff"}, {"woff2", "font/woff2"},
});

bool isNumber(std::string_view text)
{
    return !text.empty() && text.front() != '0' && text.size() < 7 && wholeNumber(text).has_value();
}

} // namespace

std::optional<std::string> bookFileType(std::string_view name)
{
    const auto dot = name.rfind('.');
    if (dot == std::string_view::npos) return std::nullopt;
    const std::string_view ending = name.substr(dot + 1);
    const std::string_view stem = name.substr(0, dot);
    if (ending == "xhtml") return isNumber(stem) ? std::optional<std::string>("application/xhtml+xml") : std::nullopt;
    if (ending == "css") return stem.starts_with("s/") && isNumber(stem.substr(2)) ? std::optional<std::string>("text/css") : std::nullopt;
    const auto type = std::ranges::find(kResources, ending, &Type::first);
    if (type == kResources.end() || !stem.starts_with("r/") || !isNumber(stem.substr(2))) return std::nullopt;
    return std::string(type->second);
}

void BookFiles::open()
{
    if (asking_) return;
    state_ = State::Opening;
    failure_.reset();
    ask();
    changed();
}

void BookFiles::ask()
{
    asking_ = true;
    ApiRequest request = getRequest("/api/books/" + percentEncoded(bookId_) + "/files");
    request.inactivityTimeout = kPatience;
    api_.send(std::move(request), scope_.callback([this](const ApiAnswer &answer) { opened(answer); }));
}

void BookFiles::opened(const ApiAnswer &answer)
{
    const Failure failure = answer.ok() ? Failure() : failureOf(answer, loop_.wallNow());
    if (answer.status == 503 && failure.reason == "book_not_ready") return again_.start(std::max(seconds(1), failure.retryAfter));
    asking_ = false;
    const Json data = answer.json()["data"];
    const std::string address = data["url"].string();
    if (answer.ok() && !address.empty()) {
        state_ = State::Open;
        address_ = address.ends_with('/') ? address : address + '/';
        revision_ = data["revision"].string();
        expiresAt_ = parseIsoTime(data["expiresAt"].string());
    } else if (state_ == State::Opening) {
        state_ = State::Failed;
        failure_ = answer.ok() ? unreadable(answer, loop_.wallNow()) : failure;
    }
    for (const Shared &fetch : std::exchange(waiting_, {})) {
        if (fetch->isOver) continue;
        if (answer.ok()) send(fetch);
        else fetch->answered(answer);
    }
    changed();
}

Connection BookFiles::fetch(const std::string &name, std::shared_ptr<HttpSink> sink, Answered answered)
{
    const auto fetch = std::make_shared<Fetch>(Fetch{.name = name, .sink = std::move(sink), .answered = std::move(answered)});
    const bool isOld = expiresAt_ && loop_.wallNow() >= *expiresAt_ - kAhead;
    if (state_ == State::Open && !isOld) {
        send(fetch);
    } else {
        waiting_.push_back(fetch);
        if (!asking_) ask();
    }
    return Connection([fetch] {
        fetch->isOver = true;
        fetch->request.disconnect();
    });
}

void BookFiles::send(const Shared &fetch)
{
    fetch->address = address_;
    ApiRequest request = getRequest(address_ + fetch->name);
    request.sink = fetch->sink;
    request.inactivityTimeout = kPatience;
    const auto id = api_.send(std::move(request), scope_.callback([this, fetch](const ApiAnswer &answer) { fetched(fetch, answer); }));
    fetch->request = api_.cancelAtEnd(id);
}

void BookFiles::fetched(const Shared &fetch, const ApiAnswer &answer)
{
    if (fetch->isOver) return;
    // The server says so also of an address that has run out and of a book that has changed.
    const bool isFirst = std::exchange(fetch->isAskedAgain, true) == false;
    if (answer.status != 404 || !isFirst) {
        fetch->isOver = true;
        return fetch->answered(answer);
    }
    if (fetch->address != address_) return send(fetch);
    waiting_.push_back(fetch);
    if (!asking_) ask();
}

} // namespace baander::client
