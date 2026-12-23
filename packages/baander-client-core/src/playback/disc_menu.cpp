#include "baander/client/playback/disc_menu.h"

#include "baander/client/api/failure.h"
#include "baander/client/api/fetch.h"
#include "baander/client/api/query.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <ranges>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kNotOpened = "The disc menu could not be opened. Try again.";
constexpr const char *kStopped = "The disc menu stopped working. Close it and open it again.";
constexpr const char *kLost = "The disc menu stopped responding. Close it and open it again.";
constexpr const char *kClosed = "The disc menu was closed by the server. Open it again to continue.";
constexpr const char *kFilmNotLoaded = "The disc menu video could not be loaded. Close it and open it again.";
constexpr const char *kFilmNotPlayed = "The disc menu video could not be played. Close it and open it again.";
constexpr const char *kHighlightNotLoaded = "The disc menu overlay could not be loaded. Close it and open it again.";
constexpr const char *kNotReached = "That choice did not reach the disc menu. Try again.";

/** From one read to the next while nothing else tells of changes. */
constexpr milliseconds kPoll{250};
/** While a title plays, when only the viewer's own doing changes the session. */
constexpr seconds kTitlePoll{2};
/** While the server pushes the changes. */
constexpr seconds kPushedPoll{5};
/** The menu is lost when no read has succeeded for this long. The server ends a session after a minute without one. */
constexpr seconds kLostAfter{45};
/** A read without an answer for this long is given up, so that the next one may find a connection that works. */
constexpr seconds kReadTimeout{10};
/** The last coordinate and the last second of a title that the server takes. */
constexpr int kLastPoint = 1919;
constexpr double kLastSecond = 86'400;

std::optional<DiscMenuState> readState(const Json &status)
{
    using enum DiscMenuState;
    constexpr std::array kStates{Preparing, Menu, Content, Failed, Closed};
    const auto found = std::ranges::find(kStates, status.string(), discMenuStateName);
    return found == kStates.end() ? std::nullopt : std::optional(*found);
}

DiscMenuPresentation readPresentation(const Json &json)
{
    return {
        .sequence = intOf(json["sequence"]),
        .mode = json["mode"].string(),
        .aspect = json["aspect"].string(),
        .width = intOf(json["width"]),
        .height = intOf(json["height"]),
        .ready = json["ready"].boolean(),
        .stillSeconds = json["stillSeconds"].maybeNumber(),
    };
}

DiscMenuOverlay readOverlay(const Json &json)
{
    DiscMenuOverlay overlay{
        .revision = intOf(json["revision"]),
        .presentation = intOf(json["presentation"]),
        .button = intOf(json["button"]),
        .buttons = {},
        .width = intOf(json["width"]),
        .height = intOf(json["height"]),
        .popup = json["popup"].boolean(),
        .hasPressedImage = json["actionUrl"].maybeString().has_value(),
    };
    for (const Json &button : json["buttons"].items()) {
        overlay.buttons.push_back({
            .number = intOf(button["number"]),
            .x1 = intOf(button["x1"]),
            .y1 = intOf(button["y1"]),
            .x2 = intOf(button["x2"]),
            .y2 = intOf(button["y2"]),
        });
    }
    return overlay;
}

DiscMenuTitle readTitle(const Json &json)
{
    return {
        .videoId = json["videoPublicId"].string(),
        .number = intOf(json["number"]),
        .sequence = intOf(json["sequence"]),
        .startSeconds = json["startSeconds"].number(),
        .tracks = {
            .audioStream = maybeInt(json["audioStream"]),
            .audioLanguage = json["audioLanguage"].string(),
            .subtitleStream = maybeInt(json["subtitleStream"]),
            .subtitleLanguage = json["subtitleLanguage"].string(),
        },
    };
}

std::optional<DiscMenuSession> readSession(const Json &json)
{
    const auto state = readState(json["status"]);
    DiscMenuSession session{
        .id = json["id"].string(),
        .state = state.value_or(DiscMenuState::Failed),
        .revision = maybeInt(json["revision"]).value_or(-1),
        .presentations = {},
        .overlay = {},
        .title = {},
        .error = json["error"].string(),
    };
    if (!state || session.id.empty() || session.revision < 0) return {};
    for (const Json &presentation : json["presentations"].items()) session.presentations.push_back(readPresentation(presentation));
    if (json["overlay"].isObject()) session.overlay = readOverlay(json["overlay"]);
    if (json["title"].isObject()) session.title = readTitle(json["title"]);
    return session;
}

std::string pathOf(const std::string &session, std::string_view rest, const std::string &requestId)
{
    return withQuery("/api/disc-menus/" + percentEncoded(session) + std::string(rest), Json::object({{"requestId", requestId}}));
}

void closeAtServer(ApiClient &api, const std::string &session, const std::string &requestId)
{
    if (session.empty()) return;
    ApiRequest request;
    request.method = "DELETE";
    request.path = pathOf(session, {}, requestId);
    api.send(std::move(request), [](const ApiAnswer &) {});
}

/** Why the server did not open a menu. */
std::string openRefusal(const ApiAnswer &answer)
{
    switch (answer.status) {
    case 404: return "This disc backup could not be found. Return to the movie and try again.";
    case 409: return answer.json()["error"]["message"].maybeString().value_or("The disc menu is not available for this source.");
    case 503: return "The server has no room to open a disc menu right now. Try again in a few minutes.";
    default: return kNotOpened;
    }
}

bool isGone(const ApiAnswer &answer)
{
    return answer.status == 404 || answer.status == 410;
}

/** The same request may reach the server a moment later. */
bool isTransient(const ApiAnswer &answer)
{
    return answer.error != HttpError::None || answer.status == 0 || answer.status == 408 || answer.status == 429 || answer.status >= 500;
}

/** Whether it gives way to the next one when it has played. A still without a time waits for the viewer. */
bool passes(const DiscMenuPresentation &presentation)
{
    return presentation.mode == "once" || (presentation.mode == "still" && presentation.stillSeconds);
}

bool isPoint(int x, int y)
{
    return x >= 0 && x <= kLastPoint && y >= 0 && y <= kLastPoint;
}

double titlePosition(double seconds)
{
    return std::min(kLastSecond, std::max(0.0, std::round(seconds * 1000) / 1000));
}

} // namespace

std::string_view discMenuStateName(DiscMenuState state)
{
    switch (state) {
    case DiscMenuState::Idle: return "idle";
    case DiscMenuState::Opening: return "opening";
    case DiscMenuState::Preparing: return "preparing";
    case DiscMenuState::Menu: return "menu";
    case DiscMenuState::Content: return "content";
    case DiscMenuState::Failed: return "failed";
    case DiscMenuState::Closed: return "closed";
    }
    return {};
}

DiscMenu::DiscMenu(Loop &loop, Files &files, std::string folder)
    : loop_(loop)
    , files_(files)
    , folder_(std::move(folder))
    , poll_(loop, [this] { read(); })
{
}

DiscMenu::~DiscMenu()
{
    reset();
    for (const std::string &file : dropped_) files_.remove(file);
}

void DiscMenu::endUpdate()
{
    if (--updates_ > 0) return;
    // A listener may destroy this menu.
    Files &files = files_;
    const std::vector<std::string> dropped = std::exchange(dropped_, {});
    const DiscMenuChange change = std::exchange(change_, {});
    if (change != DiscMenuChange()) changed(change);
    for (const std::string &file : dropped) files.remove(file);
}

void DiscMenu::setApiClient(ApiClient *api)
{
    if (api_ == api) return;
    // The client of the member before may be gone.
    api_ = nullptr;
    if (isLive() || state_ == DiscMenuState::Opening) close();
    api_ = api;
}

// The session.

void DiscMenu::open(const std::string &videoId, const std::string &requestId)
{
    const Update update(*this);
    reset();
    state_ = DiscMenuState::Opening;
    requestId_ = requestId.empty() ? loop_.uuid() : requestId;
    if (api_ == nullptr) return fail(kNoClient);
    if (videoId.empty()) return fail("No disc title was requested.");

    auto take = opening_.callback([this](const ApiAnswer &answer, bool &taken) {
        taken = true;
        opened(answer);
    });
    const Json body = Json::object({{"videoPublicId", videoId}, {"requestId", requestId_}});
    api_->send(jsonRequest("POST", "/api/disc-menus", body), [api = api_, id = requestId_, take](const ApiAnswer &answer) mutable {
        bool taken = false;
        take(answer, taken);
        // The viewer closed the menu before the server had opened it.
        if (!taken) closeAtServer(*api, answer.json()["data"]["id"].string(), id);
    });
}

void DiscMenu::opened(const ApiAnswer &answer)
{
    const Update update(*this);
    if (!answer.ok()) return fail(openRefusal(answer));
    auto session = readSession(answer.json()["data"]);
    if (!session) return fail(kNotOpened);
    run_.lastRead = loop_.now();
    apply(*std::move(session));
    watch();
    scheduleRead();
}

void DiscMenu::close()
{
    if (state_ == DiscMenuState::Closed && errorMessage_.empty()) return;
    const Update update(*this);
    reset();
    state_ = DiscMenuState::Closed;
}

void DiscMenu::reset()
{
    end(AtServer::Open);
    dropFilm();
    dropHighlight();
    session_.reset();
    errorMessage_.clear();
    lostDuringTitle_ = false;
    setNotice({});
    change_.state = true;
}

void DiscMenu::end(AtServer session)
{
    if (isLive()) {
        if (socket_ != nullptr) socket_->send(Json::object({{"type", "disc_menu.unwatch"}, {"sessionId", session_->id}}));
        if (api_ != nullptr && session == AtServer::Open) closeAtServer(*api_, session_->id, requestId_);
    }
    opening_.restart();
    poll_.stop();
    drop(filmLoad_);
    drop(highlightLoad_);
    run_ = {};
}

void DiscMenu::fail(std::string message, AtServer session)
{
    const bool onTitle = isTitlePlaying() && !run_.callingMenu;
    end(session);
    dropFilm();
    dropHighlight();
    setNotice({});
    lostDuringTitle_ = onTitle;
    errorMessage_ = std::move(message);
    state_ = DiscMenuState::Failed;
    change_.state = true;
}

bool DiscMenu::isLive() const
{
    return state_ == DiscMenuState::Preparing || state_ == DiscMenuState::Menu || state_ == DiscMenuState::Content;
}

std::string DiscMenu::sessionPath(std::string_view rest) const
{
    return pathOf(session_->id, rest, requestId_);
}

void DiscMenu::apply(DiscMenuSession next)
{
    // Answers and pushes overtake each other.
    if (session_ && (next.id != session_->id || next.revision <= session_->revision)) return;
    if (next.state == DiscMenuState::Failed) return fail(next.error.empty() ? kStopped : next.error);

    const bool starts = next.title && next.title->sequence > run_.startedTitle;
    if (next.state == DiscMenuState::Closed) {
        fail(kClosed, AtServer::Ended);
        state_ = DiscMenuState::Closed;
        // A title that the disc started just before it closed still plays.
        lostDuringTitle_ = lostDuringTitle_ || next.title;
        change_.titleStarted = starts;
        session_ = std::move(next);
        return;
    }

    const bool wasContent = state_ == DiscMenuState::Content;
    const bool isContent = next.state == DiscMenuState::Content;
    const bool sameTitle = isTitlePlaying() && next.title && next.title->sequence == session_->title->sequence;
    session_ = std::move(next);
    state_ = session_->state;
    change_.state = true;
    // The disc answers a call by leaving the title, or by starting it again where it forbids the call.
    run_.callingMenu = run_.callingMenu && isContent && sameTitle;
    if (isContent) {
        run_.cursor = {};
        run_.pointed = {};
        run_.pressed = 0;
        if (starts) {
            run_.startedTitle = session_->title->sequence;
            change_.titleStarted = true;
        }
    } else if (wasContent) {
        change_.menuReturned = true;
    }
    showFilm();
    showHighlight();
    if (isContent != wasContent) scheduleRead();
}

VideoRequest DiscMenu::titleRequest() const
{
    VideoRequest request;
    if (!session_ || !session_->title) return request;
    request.videoId = session_->title->videoId;
    request.requestId = requestId_;
    request.discTitle = true;
    request.discTracks = session_->title->tracks;
    request.startPosition = session_->title->startSeconds;
    return request;
}

// Reading the session.

void DiscMenu::read()
{
    if (run_.reading) {
        run_.readAgain = true;
        return;
    }
    poll_.stop();
    run_.reading = true;
    ApiRequest request = getRequest(sessionPath());
    request.inactivityTimeout = kReadTimeout;
    api_->send(std::move(request), opening_.callback([this](const ApiAnswer &answer) { readAnswered(answer); }));
}

void DiscMenu::readAnswered(const ApiAnswer &answer)
{
    const Update update(*this);
    run_.reading = false;
    const bool again = std::exchange(run_.readAgain, false);
    if (isGone(answer)) return fail(kClosed, AtServer::Ended);
    auto session = answer.ok() ? readSession(answer.json()["data"]) : std::nullopt;
    run_.readFailing = !session;
    if (!session) {
        if (loop_.now() - run_.lastRead >= kLostAfter) return fail(kLost);
        return scheduleRead();
    }
    run_.lastRead = loop_.now();
    apply(*std::move(session));
    if (!isLive()) return;
    const bool endUnsent = std::exchange(run_.endUnsent, false);
    if (endUnsent && isTitlePlaying() && session_->title->sequence == run_.endedTitle) giveEnd();
    if (again) read();
    else scheduleRead();
}

void DiscMenu::scheduleRead()
{
    if (!isLive() || run_.reading) return;
    if (run_.readFailing) poll_.start(kPoll);
    else if (run_.pushed) poll_.start(kPushedPoll);
    else poll_.start(state_ == DiscMenuState::Content ? kTitlePoll : kPoll);
}

// The live socket.

void DiscMenu::setLiveSocket(LiveSocket *socket)
{
    if (socket_ == socket) return;
    socket_ = socket;
    watching_.restart();
    pushEnded();
    if (socket == nullptr) return;
    watching_.connect(socket->connected, [this] { watch(); });
    watching_.connect(socket->disconnected, [this] { pushEnded(); });
    watching_.connect(socket->messageReceived, [this](const Json &message) { receive(message); });
    watch();
}

void DiscMenu::watch()
{
    if (socket_ == nullptr || !isLive()) return;
    socket_->send(Json::object({{"type", "disc_menu.watch"}, {"sessionId", session_->id}, {"requestId", requestId_}}));
}

void DiscMenu::receive(const Json &message)
{
    if (!isLive()) return;
    const std::string type = message["type"].string();
    if (type == "disc_menu.watch_refused" && message["sessionId"].string() == session_->id) return pushEnded();
    if (type != "disc_menu.state") return;
    auto session = readSession(message["data"]);
    if (!session || session->id != session_->id) return;
    const Update update(*this);
    const bool isFirst = !std::exchange(run_.pushed, true);
    apply(*std::move(session));
    if (isFirst) scheduleRead();
}

void DiscMenu::pushEnded()
{
    if (std::exchange(run_.pushed, false)) read();
}

// What the viewer does.

bool DiscMenu::takesInput() const
{
    return state_ == DiscMenuState::Menu || (state_ == DiscMenuState::Content && session_->overlay && session_->overlay->popup);
}

bool DiscMenu::isShown() const
{
    switch (state_) {
    case DiscMenuState::Idle: return false;
    case DiscMenuState::Closed: return !errorMessage_.empty();
    case DiscMenuState::Content: return takesInput() || run_.callingMenu;
    case DiscMenuState::Opening:
    case DiscMenuState::Preparing:
    case DiscMenuState::Menu:
    case DiscMenuState::Failed: return true;
    }
    return false;
}

bool DiscMenu::key(std::string_view name)
{
    constexpr std::array<std::string_view, 5> kKeys{"up", "down", "left", "right", "enter"};
    if (!std::ranges::contains(kKeys, name)) return false;
    const Update update(*this);
    if (name == "enter") press();
    return give(Json::object({{"kind", "key"}, {"key", name}}));
}

bool DiscMenu::pointTo(int x, int y)
{
    if (!takesInput() || !session_->overlay || !isPoint(x, y)) return false;
    const DiscMenuOverlay &overlay = *session_->overlay;
    const auto button = std::ranges::find_if(overlay.buttons, [x, y](const DiscMenuButton &area) {
        return x >= area.x1 && x <= area.x2 && y >= area.y1 && y <= area.y2;
    });
    const int chosen = run_.pointed.revision == overlay.revision ? run_.pointed.button : overlay.button;
    if (button == overlay.buttons.end() || button->number == chosen) return false;
    run_.pointed = {.revision = overlay.revision, .button = button->number};
    return give(Json::object({{"kind", "pointer"}, {"x", x}, {"y", y}}));
}

bool DiscMenu::activate(int x, int y)
{
    if (!isPoint(x, y)) return false;
    const Update update(*this);
    press();
    return give(Json::object({{"kind", "activate"}, {"x", x}, {"y", y}}));
}

bool DiscMenu::returnToMenu(double seconds)
{
    if (!isTitlePlaying()) return false;
    const Update update(*this);
    run_.callingMenu = true;
    change_.state = true;
    return give(Json::object({{"kind", "menu"}, {"menu", "root"}, {"title", session_->title->number}, {"seconds", titlePosition(seconds)}}));
}

bool DiscMenu::togglePopup(double seconds)
{
    if (!isTitlePlaying()) return false;
    return give(Json::object({{"kind", "popup"}, {"title", session_->title->number}, {"seconds", titlePosition(seconds)}}));
}

void DiscMenu::titleEnded()
{
    if (!isTitlePlaying() || session_->title->sequence == run_.endedTitle) return;
    run_.endedTitle = session_->title->sequence;
    run_.endUnsent = false;
    giveEnd();
}

void DiscMenu::giveEnd()
{
    give(Json::object({{"kind", "ended"}, {"title", session_->title->number}}));
}

bool DiscMenu::takes(const Json &input) const
{
    const std::string kind = input["kind"].string();
    if (kind == "menu") return state_ == DiscMenuState::Menu || state_ == DiscMenuState::Content;
    if (kind == "ended" || kind == "popup") return state_ == DiscMenuState::Content;
    return takesInput();
}

bool DiscMenu::give(Json input)
{
    if (!takes(input)) return false;
    const bool isMove = input["kind"].string() == "pointer";
    if (isMove && !run_.inputs.empty() && run_.inputs.back()["kind"].string() == "pointer") run_.inputs.back() = std::move(input);
    else run_.inputs.push_back(std::move(input));
    sendNext();
    return true;
}

void DiscMenu::sendNext()
{
    if (run_.sending) return;
    // The disc went on before these were sent, and what it shows now does not take them.
    while (!run_.inputs.empty() && !takes(run_.inputs.front())) run_.inputs.pop_front();
    if (run_.inputs.empty()) return;
    const Json input = std::move(run_.inputs.front());
    run_.inputs.pop_front();
    run_.sending = true;
    api_->send(jsonRequest("POST", sessionPath("/input"), input),
               opening_.callback([this, kind = input["kind"].string()](const ApiAnswer &answer) { inputAnswered(kind, answer); }));
}

void DiscMenu::inputAnswered(const std::string &kind, const ApiAnswer &answer)
{
    const Update update(*this);
    run_.sending = false;
    if (isGone(answer)) return fail(kClosed, AtServer::Ended);
    if (answer.ok()) {
        setNotice({});
        if (auto session = readSession(answer.json()["data"])) apply(*std::move(session));
        if (!isLive()) return;
        if (!run_.pushed) read();
    } else if (kind == "ended") {
        // The viewer did nothing here, so there is nothing to tell them.
        run_.endUnsent = isTransient(answer);
    } else {
        if (kind == "menu") run_.callingMenu = false;
        setNotice(kNotReached);
        change_.state = true;
        read();
    }
    sendNext();
}

void DiscMenu::press()
{
    if (!takesInput() || !session_->overlay || !highlight_ || highlight_->pressedImage.empty()) return;
    if (highlight_->overlay.revision != session_->overlay->revision) return;
    run_.pressed = highlight_->overlay.revision;
    change_.highlight = true;
}

bool DiscMenu::isPressed() const
{
    return highlight_ && !highlight_->pressedImage.empty() && highlight_->overlay.revision == run_.pressed;
}

void DiscMenu::setNotice(const std::string &notice)
{
    if (notice_ == notice) return;
    notice_ = notice;
    change_.notice = true;
}

// The films and the highlight.

const DiscMenuPresentation *DiscMenu::target() const
{
    if (!isLive() || state_ == DiscMenuState::Content || session_->presentations.empty()) return nullptr;
    const std::vector<DiscMenuPresentation> &list = session_->presentations;
    const auto current = std::ranges::find(list, run_.cursor.sequence, &DiscMenuPresentation::sequence);
    // No two in a session have the same number, so the list has begun anew.
    if (current == list.end()) return &list.front();
    const auto next = current + 1;
    const bool goesOn = run_.cursor.ended && passes(*current) && next != list.end() && next->ready;
    return goesOn ? &*next : &*current;
}

const DiscMenuPresentation *DiscMenu::lastReady() const
{
    if (target() == nullptr) return nullptr;
    for (const DiscMenuPresentation &presentation : std::views::reverse(session_->presentations)) {
        if (presentation.ready) return &presentation;
    }
    return nullptr;
}

bool DiscMenu::canSkip() const
{
    const DiscMenuPresentation *last = lastReady();
    return last != nullptr && last != target();
}

bool DiscMenu::skipToMenu()
{
    const DiscMenuPresentation *last = lastReady();
    if (last == nullptr) return false;
    const Update update(*this);
    run_.cursor = {.sequence = last->sequence};
    change_.state = true;
    showFilm();
    return true;
}

void DiscMenu::presentationEnded(int sequence)
{
    const DiscMenuPresentation *current = target();
    // One that is on the screen while another is on its way no longer decides what follows.
    if (current == nullptr || current->sequence != sequence || !film_ || film_->presentation.sequence != sequence) return;
    const Update update(*this);
    run_.cursor = {.sequence = sequence, .ended = true};
    change_.state = true;
    showFilm();
}

void DiscMenu::failPresentation()
{
    if (!isLive()) return;
    const Update update(*this);
    fail(kFilmNotPlayed);
}

void DiscMenu::showFilm()
{
    const DiscMenuPresentation *next = target();
    if (next == nullptr) return dropFilm();
    const bool isShown = film_ && film_->presentation.sequence == next->sequence;
    if (isShown) return drop(filmLoad_);
    if (!next->ready) return dropFilm();
    if (filmLoad_ && filmLoad_->number == next->sequence) return;
    load(filmLoad_, next->sequence, "/presentations/" + std::to_string(next->sequence), ".mp4", kFilmNotLoaded,
         [this, presentation = *next](std::string file) {
             dropFilm();
             film_ = {.presentation = presentation, .file = std::move(file)};
             change_.film = true;
         });
}

void DiscMenu::showHighlight()
{
    if (!takesInput() || !session_->overlay) return dropHighlight();
    const DiscMenuOverlay &overlay = *session_->overlay;
    if (highlight_ && highlight_->overlay.revision == overlay.revision) return;
    if (highlightLoad_ && highlightLoad_->number == overlay.revision) return;
    // The one before stays until this one is there, so that the choice does not vanish between two buttons of a menu.
    if (highlight_ && highlight_->overlay.presentation != overlay.presentation) dropHighlight();
    const std::string path = "/overlays/" + std::to_string(overlay.revision);
    load(highlightLoad_, overlay.revision, path, ".png", kHighlightNotLoaded, [this, overlay, path](std::string file) {
        dropHighlight();
        highlight_ = {.overlay = overlay, .image = std::move(file), .pressedImage = {}};
        change_.highlight = true;
        if (!overlay.hasPressedImage) return;
        load(highlightLoad_, overlay.revision, path + "/action", ".png", kHighlightNotLoaded, [this](std::string pressed) {
            highlight_->pressedImage = std::move(pressed);
            change_.highlight = true;
        });
    });
}

void DiscMenu::load(std::optional<Load> &slot, int number, const std::string &path, const char *ending, const char *failure,
                    std::function<void(std::string file)> done)
{
    drop(slot);
    std::string file = folder_ + '/' + std::to_string(++lastFile_) + ending;
    std::unique_ptr<FileWriter> writer = files_.writer();
    if (!files_.createFolder(folder_) || !writer->open(file, 0)) return fail(failure);
    ApiRequest request = getRequest(sessionPath(path));
    request.sink = writer->sink();
    const ApiClient::RequestId id = api_->send(std::move(request), opening_.callback(
        [this, &slot, failure, done = std::move(done)](const ApiAnswer &answer) {
            const Update update(*this);
            if (!answer.ok()) return fail(failure);
            std::string stored = slot->file;
            slot.reset();
            if (files_.size(stored).value_or(0) > 0) return done(std::move(stored));
            dropped_.push_back(std::move(stored));
            fail(failure);
        }));
    slot = Load{.number = number, .file = std::move(file), .writer = std::move(writer), .request = api_->cancelAtEnd(id)};
}

void DiscMenu::drop(std::optional<Load> &slot)
{
    if (!slot) return;
    dropped_.push_back(std::move(slot->file));
    slot.reset();
}

void DiscMenu::dropFilm()
{
    drop(filmLoad_);
    if (!film_) return;
    dropped_.push_back(std::move(film_->file));
    film_.reset();
    change_.film = true;
}

void DiscMenu::dropHighlight()
{
    drop(highlightLoad_);
    if (!highlight_) return;
    dropped_.push_back(std::move(highlight_->image));
    if (!highlight_->pressedImage.empty()) dropped_.push_back(std::move(highlight_->pressedImage));
    highlight_.reset();
    change_.highlight = true;
}

} // namespace baander::client
