#include "bluray_menu.h"

#include "bluray_confinement.h"
#include "bluray_overlay.h"
#include "protocol.h"

#include <dirent.h>
#include <libbluray/bluray.h>
#include <libbluray/keys.h>
#include <poll.h>
#include <signal.h>

#include <algorithm>
#include <array>
#include <chrono>
#include <cmath>
#include <cstdint>
#include <cstdio>
#include <cstdlib>
#include <cstring>
#include <map>
#include <memory>
#include <mutex>
#include <optional>
#include <set>
#include <string>
#include <thread>
#include <utility>
#include <vector>

/* Runs the authored HDMV or BD-J navigation of one confined Blu-ray backup with
 * libbluray and speaks the menu protocol of the DVD runtime.
 *
 * A "cell" is one play item of a playlist: its BDAV transport stream units, in
 * chunks of at most 1 MiB. Presentations close a run of cells that plays once,
 * loops or ends in a still. HDMV menus come from the interactive graphics plane,
 * BD-J menus from the ARGB plane that the title's Java code draws. A playlist at
 * least as long as a title is reported with a "title" message for ordinary
 * playback, unless the HDMV top menu plays it or its graphics show it is a menu.
 * "popup TITLE SECONDS" opens an HDMV pop-up menu over the reported title. */

namespace baander::disc {
namespace {

constexpr std::size_t CommandLimit = 128;
constexpr std::size_t ChunkLimit = 1024U * 1024U;
constexpr std::size_t OverlayLimit = 2U * 1024U * 1024U;
constexpr std::uint64_t PresentationLimit = 256ULL * 1024U * 1024U;
constexpr std::uint64_t ReadBudget = 1024ULL * 1024U * 1024U;
/* Reading ahead after a seek until the pop-up's interactive composition arrives. */
constexpr std::uint64_t PopUpBytes = 64ULL * 1024U * 1024U;
/* The bytes of an undecided long playlist held back until its graphics tell. */
constexpr std::uint64_t DecisionBytes = 16ULL * 1024U * 1024U;
constexpr int AlignedUnit = 6144;
constexpr int EmptyReadLimit = 64;
constexpr int EventPollLimit = 256;
constexpr std::uint32_t TopMenu = 0;
constexpr std::uint32_t FirstPlay = 0xffff;
constexpr double ClockRate = 90000.0;
constexpr std::uint64_t TargetTicks = 99000;
/* BD-J draws and navigates on Java threads; the runtime polls for both. */
constexpr int JavaPollMilliseconds = 20;
constexpr auto JavaQuiet = std::chrono::milliseconds(60);
/* How long after a playlist starts BD-J may still hide its graphics for it. */
constexpr auto JavaHideWindow = std::chrono::milliseconds(300);

#ifndef BAANDER_BLURAY_TITLE_SECONDS
#define BAANDER_BLURAY_TITLE_SECONDS 60
#endif
constexpr std::uint64_t TitleTicks = 90000ULL * BAANDER_BLURAY_TITLE_SECONDS;

#if defined(__x86_64__)
#define BAANDER_MULTIARCH "x86_64-linux-gnu"
#define BAANDER_DEBIAN_ARCH "amd64"
#elif defined(__aarch64__)
#define BAANDER_MULTIARCH "aarch64-linux-gnu"
#define BAANDER_DEBIAN_ARCH "arm64"
#endif
#ifndef BAANDER_BLURAY_JAVA_HOME
#define BAANDER_BLURAY_JAVA_HOME "/usr/lib/jvm/java-21-openjdk-" BAANDER_DEBIAN_ARCH
#endif
#ifndef BAANDER_BLURAY_JAVA_CONFIG
#define BAANDER_BLURAY_JAVA_CONFIG "/etc/java-21-openjdk"
#endif

using Clock = std::chrono::steady_clock;
using TitleInfo = std::unique_ptr<BLURAY_TITLE_INFO, decltype(&bd_free_title_info)>;
/* Playlist and play item identify an authored cell. */
using ItemKey = std::pair<std::uint32_t, std::uint32_t>;

/* Stream tables store ISO 639-2 codes. */
std::string language(const std::uint8_t *code)
{
    std::string value;
    for (int index = 0; index < 3; ++index) {
        const char letter = static_cast<char>(code[index] | 0x20);
        if (letter < 'a' || letter > 'z') return "null";
        value += letter;
    }
    return jsonString(value);
}

struct Geometry {
    int width = 1920, height = 1080;
    bool wide = true;
};

Geometry geometry(const BLURAY_CLIP_INFO &clip)
{
    if (clip.video_stream_count == 0) return {};
    const BLURAY_STREAM_INFO &video = clip.video_streams[0];
    switch (video.format) {
    case BLURAY_VIDEO_FORMAT_480I:
    case BLURAY_VIDEO_FORMAT_480P:
        return {720, 480, video.aspect != BLURAY_ASPECT_RATIO_4_3};
    case BLURAY_VIDEO_FORMAT_576I:
    case BLURAY_VIDEO_FORMAT_576P:
        return {720, 576, video.aspect != BLURAY_ASPECT_RATIO_4_3};
    case BLURAY_VIDEO_FORMAT_720P:
        return {1280, 720, true};
    case BLURAY_VIDEO_FORMAT_2160P:
        return {3840, 2160, true};
    default:
        return {};
    }
}

/* The read-only runtime files a BD-J title loads after confinement: the JRE, its
 * configuration, libbluray's Java classes, shared libraries the JRE opens lazily
 * and the fonts BD-J text falls back to. */
std::vector<std::string> javaRuntimeReads()
{
    std::vector<std::string> reads = {
        BAANDER_BLURAY_JAVA_HOME, BAANDER_BLURAY_JAVA_CONFIG, "/usr/lib/" BAANDER_MULTIARCH, "/etc/ld.so.cache",
        "/etc/fonts", "/usr/share/fontconfig", "/usr/share/fonts", "/var/cache/fontconfig",
    };
    if (DIR *directory = opendir("/usr/share/java")) {
        while (const dirent *entry = readdir(directory)) {
            const std::string name = entry->d_name;
            if (name.starts_with("libbluray-") && name.ends_with(".jar")) reads.push_back("/usr/share/java/" + name);
        }
        closedir(directory);
    }
    return reads;
}

struct CapturedCell {
    ItemKey key;
    int index;
};

struct Presentation {
    std::vector<CapturedCell> cells;
    std::uint64_t bytes = 0;
    bool title = false;
    Geometry geometry;
};

/* Where a title starts, and whether a BD-J title plays it. */
struct Start {
    std::uint64_t position;
    std::uint32_t chapter;
    bool java;
    std::chrono::steady_clock::time_point at;
};

/* A long playlist is a menu in the HDMV top menu and a title in an HDMV movie
 * title. An interactive HDMV title or BD-J can play either. */
enum class Kind { Title, Undecided };

/* The position form of a menu call: the title last reported and a time on its timeline. */
struct Position {
    std::uint32_t playlist;
    double seconds;
};

enum class Phase { Running, Waiting, Content, PopUp, Stopped };

class Navigator {
public:
    Navigator(BLURAY *disc, Output &output, bool javaTitles)
        : disc_(disc), output_(output), javaTitles_(javaTitles), info_(nullptr, bd_free_title_info)
    {
    }

    static void overlay(void *handle, const BD_OVERLAY *event)
    {
        if (event) static_cast<Navigator *>(handle)->drawInteractive(*event);
    }

    static void argbOverlay(void *handle, const BD_ARGB_OVERLAY *event)
    {
        if (event) static_cast<Navigator *>(handle)->drawJava(*event);
    }

    int run()
    {
        int major = 0, minor = 0, micro = 0;
        bd_get_version(&major, &minor, &micro);
        send("{\"type\":\"ready\",\"protocol\":1,\"format\":\"bluray\",\"libbluray\":"
             + jsonString(std::to_string(major) + "." + std::to_string(minor) + "." + std::to_string(micro))
             + ",\"bdj\":" + (javaTitles_ ? "true" : "false") + "}");
        while (phase_ != Phase::Stopped) {
            if (phase_ == Phase::Running) {
                step();
                if (++sinceCommands_ % 64 == 0) readCommands(0);
            } else if (phase_ == Phase::Waiting) {
                readCommands(waitMilliseconds());
                if (phase_ == Phase::Waiting) wait();
            } else {
                readCommands(-1);
            }
        }
        return failed_ ? 1 : 0;
    }

private:
    BLURAY *disc_;
    Output &output_;
    const bool javaTitles_;
    Phase phase_ = Phase::Running;
    bool failed_ = false;
    std::uint64_t bytes_ = 0;
    int emptyReads_ = 0;
    long sinceCommands_ = 0;
    std::string input_;

    std::uint32_t title_ = FirstPlay;
    std::uint32_t playlist_ = UINT32_MAX;
    std::uint32_t playItem_ = 0;
    TitleInfo info_;
    std::uint32_t audio_ = 0xff;
    std::uint32_t subtitle_ = 0xfff;
    bool subtitleShown_ = false;
    /* Reading past the end of a title the viewer finished, without capturing it. */
    bool skipping_ = false;
    /* Playback events of the title a menu call left can precede the menu's title. */
    bool leavingTitle_ = false;
    std::optional<Kind> starting_;
    std::optional<Start> deciding_;
    std::vector<std::pair<int, std::string>> held_;
    std::uint64_t heldBytes_ = 0;
    /* Settled on an HDMV loop whose page the next pass draws again. */
    bool awaitingPage_ = false;
    std::size_t awaitedItems_ = 0;
    std::optional<Clock::time_point> stillUntil_;

    int sequence_ = 0;
    int nextCell_ = 0;
    std::string chunk_;
    Presentation presentation_;
    Geometry shownGeometry_;
    std::set<ItemKey> stableCells_;

    /* Overlay callbacks run on the reading thread for HDMV and on Java threads for BD-J. */
    std::mutex graphics_;
    IndexedPlane interactive_;
    ArgbPlane java_;
    std::uint64_t flushes_ = 0;
    bool pageShown_ = false;
    bool graphicsFailed_ = false;
    Clock::time_point lastFlush_{};
    std::uint64_t sentFlushes_ = 0;

    void send(const std::string &json, const std::string &payload = {})
    {
        if (!output_.send(json, payload)) {
            failed_ = true;
            phase_ = Phase::Stopped;
        }
    }

    void fail(const std::string &message)
    {
        send("{\"type\":\"error\",\"message\":" + jsonString(message) + "}");
        failed_ = true;
        phase_ = Phase::Stopped;
    }

    void drawInteractive(const BD_OVERLAY &event)
    {
        if (event.plane != BD_OVERLAY_IG) return;
        const std::lock_guard<std::mutex> lock(graphics_);
        if (event.palette) interactive_.setPalette(event.palette);
        bool valid = true;
        switch (event.cmd) {
        case BD_OVERLAY_INIT:
            valid = interactive_.initialize(event.w, event.h);
            pageShown_ = false;
            break;
        case BD_OVERLAY_CLOSE:
            interactive_.close();
            pageShown_ = false;
            ++flushes_;
            break;
        case BD_OVERLAY_CLEAR:
            interactive_.clear();
            break;
        case BD_OVERLAY_DRAW:
            valid = !event.img || interactive_.draw(event.x, event.y, event.w, event.h, event.img);
            break;
        case BD_OVERLAY_WIPE:
            valid = interactive_.wipe(event.x, event.y, event.w, event.h);
            break;
        case BD_OVERLAY_FLUSH:
            pageShown_ = interactive_.visible();
            lastFlush_ = Clock::now();
            ++flushes_;
            break;
        default:
            break;
        }
        graphicsFailed_ = graphicsFailed_ || !valid;
    }

    void drawJava(const BD_ARGB_OVERLAY &event)
    {
        if (event.plane != BD_OVERLAY_IG) return;
        const std::lock_guard<std::mutex> lock(graphics_);
        bool valid = true;
        switch (event.cmd) {
        case BD_ARGB_OVERLAY_INIT:
            valid = java_.initialize(event.w, event.h);
            break;
        case BD_ARGB_OVERLAY_CLOSE:
            java_.close();
            ++flushes_;
            break;
        case BD_ARGB_OVERLAY_DRAW:
            valid = java_.draw(event.x, event.y, event.w, event.h, event.stride, event.argb);
            break;
        case BD_ARGB_OVERLAY_FLUSH:
            lastFlush_ = Clock::now();
            ++flushes_;
            break;
        default:
            break;
        }
        graphicsFailed_ = graphicsFailed_ || !valid;
    }

    void step()
    {
        std::array<unsigned char, AlignedUnit> unit{};
        BD_EVENT event{};
        const int length = bd_read_ext(disc_, unit.data(), AlignedUnit, &event);
        if (length < 0) {
            fail("navigation read failed");
            return;
        }
        if (length > 0) {
            emptyReads_ = 0;
            bytes_ += static_cast<std::uint64_t>(length);
            if (bytes_ > ReadBudget) {
                fail("navigation exceeded its read budget before a stable menu");
                return;
            }
            capture(unit.data(), static_cast<std::size_t>(length));
        }
        if (event.event != BD_EVENT_NONE) {
            emptyReads_ = 0;
            dispatch({event});
        } else if (length == 0 && ++emptyReads_ > EmptyReadLimit) {
            finish();
            return;
        }
        if (phase_ == Phase::Running && awaitingPage_ && pageShown()) enterWaiting();
    }

    /* Handles events in order. A title starts after every event queued behind its
     * playlist, because those place it at an authored start mark. */
    void dispatch(const std::vector<BD_EVENT> &events)
    {
        for (const BD_EVENT &event : events) handle(event);
        if (!starting_) return;
        const Kind kind = *starting_;
        starting_.reset();
        if (phase_ != Phase::Running) return;
        for (const BD_EVENT &event : pollEvents()) track(event);
        emitPresentation("once", presentation_.cells);
        presentation_ = {};
        if (kind == Kind::Title) {
            startTitle(startPoint());
            return;
        }
        deciding_ = startPoint();
        /* BD-J hides its graphics to play a title. */
        if (deciding_->java && !javaVisible()) {
            decide(true);
            return;
        }
        enterItem(playItem_);
    }

    void handle(const BD_EVENT &event)
    {
        const bool fatal = event.event == BD_EVENT_ERROR || event.event == BD_EVENT_ENCRYPTED;
        if (leavingTitle_ && !fatal) {
            leavingTitle_ = event.event != BD_EVENT_TITLE && event.event != BD_EVENT_IDLE;
            if (event.event != BD_EVENT_IDLE) {
                track(event);
                return;
            }
        }
        if (starting_ && !fatal) {
            track(event);
            return;
        }
        switch (event.event) {
        case BD_EVENT_ERROR:
            fail("navigation reported a fatal error");
            break;
        case BD_EVENT_ENCRYPTED:
            fail("the backup is encrypted");
            break;
        case BD_EVENT_PLAYLIST:
            startPlaylist(event.param);
            break;
        case BD_EVENT_PLAYITEM:
            enterItem(event.param);
            break;
        case BD_EVENT_MENU:
        case BD_EVENT_POPUP:
            /* An always-on page makes an HDMV playlist a menu, a pop-up makes it a title. */
            if (deciding_ && !deciding_->java && event.param == 1) decide(event.event == BD_EVENT_POPUP);
            break;
        case BD_EVENT_STILL_TIME:
            if (deciding_) decideAtEnd();
            if (phase_ == Phase::Running && !skipping_) {
                settle("still", true, event.param == 0 ? std::nullopt : std::optional<unsigned>(event.param));
            }
            break;
        case BD_EVENT_END_OF_TITLE:
            if (deciding_) decideAtEnd();
            flushChunk();
            /* A BD-J playlist stays at its end until the title's Java code acts. */
            if (javaTitles_ && phase_ == Phase::Running) settleIdle();
            break;
        case BD_EVENT_IDLE:
            if (deciding_) decideAtEnd();
            if (phase_ == Phase::Running) settleIdle();
            break;
        default:
            track(event);
            break;
        }
    }

    /* Stream selection that a title message reports. */
    void track(const BD_EVENT &event)
    {
        switch (event.event) {
        case BD_EVENT_TITLE:
            title_ = event.param;
            break;
        case BD_EVENT_PLAYITEM:
            playItem_ = event.param;
            break;
        case BD_EVENT_AUDIO_STREAM:
            audio_ = event.param;
            break;
        case BD_EVENT_PG_TEXTST:
            subtitleShown_ = event.param != 0;
            break;
        case BD_EVENT_PG_TEXTST_STREAM:
            subtitle_ = event.param;
            break;
        default:
            break;
        }
    }

    /* Events that leave the menu shown, unlike graphics and stream changes. */
    bool navigates(const BD_EVENT &event) const
    {
        switch (event.event) {
        case BD_EVENT_TITLE:
            return event.param != title_;
        case BD_EVENT_PLAYLIST:
        case BD_EVENT_PLAYLIST_STOP:
        case BD_EVENT_PLAYITEM:
        case BD_EVENT_SEEK:
        case BD_EVENT_STILL_TIME:
        case BD_EVENT_END_OF_TITLE:
            return true;
        default:
            return false;
        }
    }

    /* Returns the queued events and runs the HDMV program without reading media. */
    std::vector<BD_EVENT> pollEvents()
    {
        std::vector<BD_EVENT> events;
        std::array<unsigned char, 1> unused{};
        for (int count = 0; count < EventPollLimit; ++count) {
            BD_EVENT event{};
            if (bd_read_ext(disc_, unused.data(), 0, &event) < 0 || event.event == BD_EVENT_NONE) break;
            events.push_back(event);
        }
        return events;
    }

    const BLURAY_TITLE *titleEntry() const
    {
        const BLURAY_DISC_INFO *disc = bd_get_disc_info(disc_);
        return title_ == FirstPlay           ? disc->first_play
            : title_ == TopMenu              ? disc->top_menu
            : title_ <= disc->num_titles     ? disc->titles[title_]
                                             : nullptr;
    }

    bool repeatsMenu(const ItemKey &key) const
    {
        return stableCells_.count(key) || std::any_of(presentation_.cells.begin(), presentation_.cells.end(),
                                                      [&key](const CapturedCell &cell) { return cell.key == key; });
    }

    void startPlaylist(std::uint32_t playlist)
    {
        if (deciding_) decideAtEnd();
        flushChunk();
        skipping_ = false;
        playlist_ = playlist;
        playItem_ = 0;
        info_.reset(bd_get_playlist_info(disc_, playlist, 0));
        if (!info_ || info_->clip_count == 0) {
            fail("navigation selected a playlist that cannot be read");
            return;
        }
        const BLURAY_TITLE *entry = titleEntry();
        const bool java = entry ? entry->bdj : javaTitles_;
        if (phase_ != Phase::Running || info_->duration < TitleTicks || (!java && title_ == TopMenu)) return;
        if (!java && !(entry && entry->interactive)) {
            starting_ = Kind::Title;
        } else if (!repeatsMenu({playlist, 0})) {
            starting_ = Kind::Undecided;
        }
    }

    /* Held bytes become cells of a menu presentation, or are dropped for a title. */
    void decide(bool title)
    {
        const Start start = *deciding_;
        deciding_.reset();
        if (title) {
            held_.clear();
            heldBytes_ = 0;
            chunk_.clear();
            presentation_ = {};
            startTitle(start);
            return;
        }
        for (const auto &[cell, bytes] : held_) {
            send("{\"type\":\"cell\",\"cell\":" + std::to_string(cell) + ",\"bytes\":" + std::to_string(bytes.size())
                     + "}",
                 bytes);
        }
        held_.clear();
        heldBytes_ = 0;
    }

    /* A playlist that ends undecided was a menu, unless BD-J hid its graphics for it. */
    void decideAtEnd()
    {
        decide(deciding_->java && javaHidden(*deciding_));
    }

    /* Java code can start a playlist before it hides its graphics. */
    bool javaHidden(const Start &start)
    {
        while (javaVisible() && Clock::now() < start.at + JavaHideWindow) {
            std::this_thread::sleep_for(std::chrono::milliseconds(10));
        }
        return !javaVisible();
    }

    bool javaVisible()
    {
        const std::lock_guard<std::mutex> lock(graphics_);
        return java_.ready() && java_.visible();
    }

    void enterItem(std::uint32_t item)
    {
        flushChunk();
        playItem_ = item;
        if (phase_ != Phase::Running || skipping_ || !info_ || item >= info_->clip_count) return;
        const ItemKey key{playlist_, item};
        if (awaitingPage_) {
            /* A whole pass without a page leaves the menu without graphics. */
            if (stableCells_.count(key)) {
                if (++awaitedItems_ >= stableCells_.size()) enterWaiting();
                return;
            }
            awaitingPage_ = false;
        }
        if (deciding_ && repeatsMenu(key)) decide(false);
        /* A presentation that played before the loop returned replaces the loop's,
         * so the loop is captured again. */
        if (stableCells_.count(key) && !presentation_.cells.empty()) {
            emitPresentation("once", presentation_.cells);
            presentation_ = {};
            stableCells_.clear();
        }
        if (stableCells_.count(key)) {
            settle("loop", false, std::nullopt);
            return;
        }
        const auto repeated = std::find_if(presentation_.cells.begin(), presentation_.cells.end(),
                                           [&key](const CapturedCell &cell) { return cell.key == key; });
        if (repeated != presentation_.cells.end()) {
            emitPresentation("once", {presentation_.cells.begin(), repeated});
            presentation_.cells.erase(presentation_.cells.begin(), repeated);
            settle("loop", true, std::nullopt);
            return;
        }
        if (!presentation_.cells.empty() && presentation_.cells.back().key.first != playlist_) {
            emitPresentation("once", presentation_.cells);
            presentation_ = {};
        }
        if (presentation_.cells.empty()) {
            presentation_.geometry = geometry(info_->clips[item]);
            presentation_.title = title_ != TopMenu && title_ != FirstPlay;
        }
        presentation_.cells.push_back({key, ++nextCell_});
    }

    void capture(const unsigned char *unit, std::size_t length)
    {
        if (phase_ != Phase::Running || skipping_ || awaitingPage_ || presentation_.cells.empty()) return;
        presentation_.bytes += length;
        if (presentation_.bytes > PresentationLimit) {
            fail("menu presentation exceeded its size limit");
            return;
        }
        chunk_.append(reinterpret_cast<const char *>(unit), length);
        if (chunk_.size() >= ChunkLimit) flushChunk();
        /* BD-J hides its graphics to play a title. */
        if (deciding_ && heldBytes_ + chunk_.size() >= DecisionBytes) {
            decide(!deciding_->java || javaHidden(*deciding_));
        }
    }

    void flushChunk()
    {
        if (chunk_.empty() || presentation_.cells.empty()) {
            chunk_.clear();
            return;
        }
        if (deciding_) {
            heldBytes_ += chunk_.size();
            held_.emplace_back(presentation_.cells.back().index, std::move(chunk_));
            chunk_.clear();
            return;
        }
        send("{\"type\":\"cell\",\"cell\":" + std::to_string(presentation_.cells.back().index)
                 + ",\"bytes\":" + std::to_string(chunk_.size()) + "}",
             chunk_);
        chunk_.clear();
    }

    void emitPresentation(const char *mode, const std::vector<CapturedCell> &cells,
                          std::optional<unsigned> stillSeconds = std::nullopt)
    {
        flushChunk();
        if (cells.empty()) return;
        std::string indices = "[";
        for (const auto &cell : cells) indices += (indices.size() > 1 ? "," : "") + std::to_string(cell.index);
        indices += ']';
        ++sequence_;
        const Geometry &frame = shownGeometry_ = presentation_.geometry;
        send("{\"type\":\"presentation\",\"sequence\":" + std::to_string(sequence_) + ",\"mode\":" + jsonString(mode)
             + ",\"domain\":" + jsonString(presentation_.title ? "title" : "menu") + ",\"width\":"
             + std::to_string(frame.width) + ",\"height\":" + std::to_string(frame.height) + ",\"aspect\":"
             + jsonString(frame.wide ? "16:9" : "4:3") + ",\"container\":\"mpegts\",\"stillSeconds\":"
             + (stillSeconds ? std::to_string(*stillSeconds) : "null") + ",\"cells\":" + indices + "}");
    }

    /* A loop or a still waits for input. A return to the cells of the presentation
     * that last waited settles again without emitting it twice. An HDMV loop
     * closes its graphics at the loop point, so the runtime reads on until the
     * next pass draws the page. */
    void settle(const char *mode, bool emit, std::optional<unsigned> stillSeconds)
    {
        if (emit && !presentation_.cells.empty()) {
            emitPresentation(mode, presentation_.cells, stillSeconds);
            stableCells_.clear();
            for (const auto &cell : presentation_.cells) stableCells_.insert(cell.key);
        }
        presentation_ = {};
        chunk_.clear();
        if (stillSeconds) stillUntil_ = Clock::now() + std::chrono::seconds(*stillSeconds);
        awaitingPage_ = std::strcmp(mode, "loop") == 0 && !javaTitles_ && !pageShown();
        awaitedItems_ = 0;
        if (!awaitingPage_) enterWaiting();
    }

    /* No playlist plays: the title shows graphics only, or has ended. */
    void settleIdle()
    {
        emitPresentation("once", presentation_.cells);
        presentation_ = {};
        enterWaiting();
    }

    /* HDMV settles with its page drawn; BD-J graphics follow once they flush. */
    void enterWaiting()
    {
        awaitingPage_ = false;
        chunk_.clear();
        phase_ = Phase::Waiting;
        sendOverlay(!javaTitles_);
    }

    bool pageShown()
    {
        const std::lock_guard<std::mutex> lock(graphics_);
        return pageShown_;
    }

    void finish()
    {
        if (deciding_) decideAtEnd();
        emitPresentation("once", presentation_.cells);
        presentation_ = {};
        send("{\"type\":\"stopped\"}");
        phase_ = Phase::Stopped;
    }

    /* Sends the composed plane when it flushed since the last overlay. Buttons come
     * from the HDMV object draws; BD-J graphics have no button table. libbluray does
     * not expose the selected button, so "button" is 0 and the image shows it. */
    void sendOverlay(bool force, std::optional<bool> popUp = std::nullopt)
    {
        std::optional<ArgbPlane> javaPlane;
        IndexedPlane interactivePlane;
        {
            const std::lock_guard<std::mutex> lock(graphics_);
            if (graphicsFailed_) {
                fail("menu graphics could not be composed");
                return;
            }
            if (!force && flushes_ == sentFlushes_) return;
            sentFlushes_ = flushes_;
            if (java_.ready()) javaPlane = java_;
            else if (interactive_.ready()) interactivePlane = interactive_;
        }
        if (!javaPlane && !interactivePlane.ready()) {
            interactivePlane.initialize(shownGeometry_.width, shownGeometry_.height);
        }
        const std::string png = javaPlane ? javaPlane->png() : interactivePlane.png();
        const std::vector<Area> &buttons = interactivePlane.buttons();
        const int width = javaPlane ? javaPlane->width() : interactivePlane.width();
        const int height = javaPlane ? javaPlane->height() : interactivePlane.height();
        if (png.empty() || png.size() > OverlayLimit) {
            fail("menu overlay could not be encoded within its size limit");
            return;
        }
        std::string areas = "[";
        for (std::size_t index = 0; index < buttons.size(); ++index) {
            const Area &area = buttons[index];
            areas += (index ? "," : "");
            areas += "{\"number\":" + std::to_string(index + 1) + ",\"x1\":" + std::to_string(area.x1)
                + ",\"y1\":" + std::to_string(area.y1) + ",\"x2\":" + std::to_string(area.x2)
                + ",\"y2\":" + std::to_string(area.y2) + "}";
        }
        areas += ']';
        send("{\"type\":\"overlay\",\"presentation\":" + std::to_string(popUp ? 0 : sequence_) + ",\"button\":0,\"buttons\":"
                 + areas + ",\"width\":" + std::to_string(width) + ",\"height\":" + std::to_string(height)
                 + ",\"bytes\":" + std::to_string(png.size()) + ",\"actionBytes\":0"
                 + (popUp ? std::string(",\"popup\":") + (*popUp ? "true" : "false") : "") + "}",
             png);
    }

    /* Navigation targets playlist marks and play items, and libbluray starts reading
     * at the entry point before the target. An entry point is at most a group of
     * pictures, about a second, ahead of the mark or play item it serves. */
    Start startPoint() const
    {
        const std::uint64_t read = bd_tell_time(disc_);
        std::uint64_t position = UINT64_MAX;
        const auto target = [&](std::uint64_t start) {
            if (start >= read && start - read <= TargetTicks) position = std::min(position, start);
        };
        for (std::uint32_t index = 0; index < info_->mark_count; ++index) target(info_->marks[index].start);
        for (std::uint32_t index = 0; index < info_->clip_count; ++index) target(info_->clips[index].start_time);
        if (position == UINT64_MAX) position = read;
        std::uint32_t chapter = 0;
        for (std::uint32_t index = 0; index < info_->chapter_count; ++index) {
            if (info_->chapters[index].start <= position) chapter = index + 1;
        }
        const BLURAY_TITLE *entry = titleEntry();
        return {position, chapter, entry ? entry->bdj != 0 : javaTitles_, Clock::now()};
    }

    /* The VM entered a long playlist: report it for ordinary title playback. */
    void startTitle(const Start &start)
    {
        const std::uint64_t position = start.position;
        const std::uint32_t chapter = start.chapter;
        const BLURAY_CLIP_INFO &clip = info_->clips[std::min(playItem_, info_->clip_count - 1)];
        const bool audible = audio_ >= 1 && audio_ <= clip.audio_stream_count;
        const bool captioned = subtitleShown_ && subtitle_ >= 1 && subtitle_ <= clip.pg_stream_count;
        char key[32];
        std::snprintf(key, sizeof(key), "bluray:playlist:%05u", playlist_);
        send("{\"type\":\"title\",\"titleKey\":" + jsonString(key) + ",\"title\":" + std::to_string(playlist_)
             + ",\"chapter\":" + std::to_string(chapter) + ",\"seconds\":"
             + std::to_string(static_cast<double>(position) / ClockRate) + ",\"audio\":"
             + std::to_string(audible ? static_cast<int>(audio_) - 1 : -1) + ",\"audioLanguage\":"
             + (audible ? language(clip.audio_streams[audio_ - 1].lang) : "null") + ",\"subtitle\":"
             + std::to_string(captioned ? static_cast<int>(subtitle_) - 1 : -1) + ",\"subtitleLanguage\":"
             + (captioned ? language(clip.pg_streams[subtitle_ - 1].lang) : "null") + "}");
        stableCells_.clear();
        phase_ = Phase::Content;
    }

    int waitMilliseconds() const
    {
        int timeout = javaTitles_ ? JavaPollMilliseconds : -1;
        if (stillUntil_) {
            const auto left = std::chrono::ceil<std::chrono::milliseconds>(*stillUntil_ - Clock::now()).count();
            const int still = static_cast<int>(std::clamp<long long>(left, 0, 1000));
            timeout = timeout < 0 ? still : std::min(timeout, still);
        }
        return timeout;
    }

    /* A finite still ends on its own. BD-J graphics settle after a quiet period,
     * and the title's Java code can start a playlist at any time. */
    void wait()
    {
        if (stillUntil_ && Clock::now() >= *stillUntil_) {
            stillUntil_.reset();
            bd_read_skip_still(disc_);
            phase_ = Phase::Running;
            bytes_ = 0;
            return;
        }
        if (!javaTitles_) return;
        const std::vector<BD_EVENT> events = pollEvents();
        if (std::any_of(events.begin(), events.end(), [this](const BD_EVENT &event) { return navigates(event); })) {
            navigate("activate");
        }
        dispatch(events);
        if (phase_ != Phase::Waiting) return;
        bool quiet;
        {
            const std::lock_guard<std::mutex> lock(graphics_);
            quiet = flushes_ != sentFlushes_ && Clock::now() - lastFlush_ >= JavaQuiet;
        }
        if (quiet) sendOverlay(false);
    }

    void readCommands(int timeout)
    {
        pollfd descriptor{STDIN_FILENO, POLLIN, 0};
        const int ready = poll(&descriptor, 1, timeout);
        if (ready <= 0) return;
        char buffer[256];
        const ssize_t count = read(STDIN_FILENO, buffer, sizeof(buffer));
        if (count < 0 && errno == EINTR) return;
        if (count <= 0) {
            phase_ = Phase::Stopped;
            return;
        }
        input_.append(buffer, static_cast<std::size_t>(count));
        for (std::size_t newline; phase_ != Phase::Stopped && (newline = input_.find('\n')) != std::string::npos;) {
            const std::string line = input_.substr(0, newline);
            input_.erase(0, newline + 1);
            command(line);
        }
        if (input_.size() > CommandLimit) fail("command exceeded its length limit");
    }

    void ignore(const std::string &line)
    {
        send("{\"type\":\"ignored\",\"command\":" + jsonString(line) + "}");
    }

    void navigate(const char *reason)
    {
        send(std::string("{\"type\":\"navigate\",\"reason\":") + jsonString(reason) + "}");
        presentation_ = {};
        chunk_.clear();
        starting_.reset();
        deciding_.reset();
        held_.clear();
        heldBytes_ = 0;
        awaitingPage_ = false;
        stillUntil_.reset();
        phase_ = Phase::Running;
        bytes_ = 0;
        emptyReads_ = 0;
    }

    void command(const std::string &line)
    {
        static const std::map<std::string, std::uint32_t> keys = {
            {"up", BD_VK_UP}, {"down", BD_VK_DOWN}, {"left", BD_VK_LEFT}, {"right", BD_VK_RIGHT}, {"enter", BD_VK_ENTER}};
        char word[16] = {0};
        char extra = 0;
        unsigned title = 0;
        double seconds = 0;
        int x = 0, y = 0;
        if (line.size() > CommandLimit) {
            fail("command exceeded its length limit");
            return;
        }
        if (line == "stop") {
            phase_ = Phase::Stopped;
            return;
        }
        if (std::sscanf(line.c_str(), "ended %u %c", &title, &extra) == 1) {
            ended(title, line);
            return;
        }
        const int fields = std::sscanf(line.c_str(), "menu %15s %u %lf %c", word, &title, &seconds, &extra);
        if (fields == 1 || fields == 3) {
            callMenu(word, fields == 3 ? std::optional<Position>(Position{title, seconds}) : std::nullopt, line);
            return;
        }
        if (std::sscanf(line.c_str(), "popup %u %lf %c", &title, &seconds, &extra) == 2) {
            popUp(Position{title, seconds}, line);
            return;
        }
        if (phase_ != Phase::Waiting && phase_ != Phase::PopUp) {
            ignore(line);
            return;
        }
        if (std::sscanf(line.c_str(), "key %15s", word) == 1 && keys.count(word)) {
            press(keys.at(word), std::strcmp(word, "enter") == 0, line);
        } else if (std::sscanf(line.c_str(), "pointer %d %d", &x, &y) == 2) {
            if (point(x, y, line)) sendOverlay(false);
        } else if (std::sscanf(line.c_str(), "activate %d %d", &x, &y) == 2) {
            if (point(x, y, line)) press(BD_VK_MOUSE_ACTIVATE, true, line);
        } else {
            ignore(line);
        }
    }

    bool point(int x, int y, const std::string &line)
    {
        const bool inside = x >= 0 && y >= 0 && x <= 0xffff && y <= 0xffff
            && bd_mouse_select(disc_, -1, static_cast<std::uint16_t>(x), static_cast<std::uint16_t>(y))
                > (javaTitles_ ? -1 : 0);
        if (!inside) ignore(line);
        return inside;
    }

    /* HDMV draws the new selection, or the activated button, before the input call
     * returns, and runs the button's commands on the next poll. BD-J handles input
     * on its own threads. */
    void press(std::uint32_t key, bool activates, const std::string &line)
    {
        if (bd_user_input(disc_, -1, key) < 0) {
            ignore(line);
            return;
        }
        if (javaTitles_) return;
        const bool popUp = phase_ == Phase::PopUp;
        sendOverlay(false, popUp ? std::optional<bool>(true) : std::nullopt);
        if (!activates) return;
        const std::vector<BD_EVENT> events = pollEvents();
        if (popUp) {
            leavePopUp(events);
            return;
        }
        const bool moved =
            std::any_of(events.begin(), events.end(), [this](const BD_EVENT &event) { return navigates(event); });
        if (moved) navigate("activate");
        dispatch(events);
        if (!moved && phase_ == Phase::Waiting) sendOverlay(false);
    }

    void callMenu(const std::string &which, std::optional<Position> position, const std::string &line)
    {
        if (which != "root" && which != "title") {
            ignore(line);
            return;
        }
        if (position) seek(*position);
        if (bd_menu_call(disc_, -1) <= 0) {
            ignore(line);
            return;
        }
        stableCells_.clear();
        navigate("menu");
        leavingTitle_ = true;
    }

    /* The viewer finished the reported title: navigation continues after its end,
     * where the disc's program runs the commands that follow the playlist. */
    void ended(std::uint32_t title, const std::string &line)
    {
        if (!inTitle(title)) {
            ignore(line);
            return;
        }
        bd_seek(disc_, bd_get_title_size(disc_));
        navigate("ended");
        skipping_ = true;
    }

    bool inTitle(std::uint32_t title) const
    {
        return (phase_ == Phase::Content || phase_ == Phase::PopUp) && title == playlist_;
    }

    /* Places the reported title at the viewer's position. */
    bool seek(const Position &position)
    {
        return inTitle(position.playlist) && std::isfinite(position.seconds) && position.seconds >= 0
            && bd_seek_time(disc_, static_cast<std::uint64_t>(std::llround(position.seconds * ClockRate))) >= 0;
    }

    /* Opens the HDMV pop-up menu of the reported title at the viewer's position, or
     * closes the open one. libbluray decodes the pop-up's interactive composition
     * from the stream after the seek, so the runtime reads ahead without capturing
     * until the pop-up key opens it. */
    void popUp(const Position &position, const std::string &line)
    {
        if (phase_ == Phase::PopUp && position.playlist == playlist_) {
            if (bd_user_input(disc_, -1, BD_VK_POPUP) < 0) {
                ignore(line);
                return;
            }
            leavePopUp(pollEvents());
            return;
        }
        const bool graphics = playItem_ < info_->clip_count && info_->clips[playItem_].ig_stream_count > 0;
        if (phase_ != Phase::Content || javaTitles_ || !graphics || !seek(position)) {
            ignore(line);
            return;
        }
        /* Reading the playlist's last unit would end the title and run its commands. */
        std::array<unsigned char, AlignedUnit> unit{};
        for (std::uint64_t read = 0; bd_user_input(disc_, -1, BD_VK_POPUP) < 0;) {
            BD_EVENT event{};
            const bool reads = read <= PopUpBytes && bd_tell(disc_) + 2 * AlignedUnit < bd_get_title_size(disc_);
            const int length = reads ? bd_read_ext(disc_, unit.data(), AlignedUnit, &event) : -1;
            if (length < 0 || event.event == BD_EVENT_END_OF_TITLE || event.event == BD_EVENT_PLAYLIST) {
                ignore(line);
                return;
            }
            read += static_cast<std::uint64_t>(length);
            track(event);
        }
        for (const BD_EVENT &event : pollEvents()) track(event);
        phase_ = Phase::PopUp;
        sendOverlay(true, true);
    }

    /* A pop-up command that leaves the title navigates as from a menu. One that
     * jumps within the title reports the title again at its new position. */
    void leavePopUp(const std::vector<BD_EVENT> &events)
    {
        const bool moved = std::any_of(events.begin(), events.end(), [this](const BD_EVENT &event) {
            return event.event != BD_EVENT_SEEK && navigates(event);
        });
        const bool seeked = std::any_of(events.begin(), events.end(),
                                        [](const BD_EVENT &event) { return event.event == BD_EVENT_SEEK; });
        const bool closed = std::any_of(events.begin(), events.end(), [](const BD_EVENT &event) {
            return event.event == BD_EVENT_MENU && event.param == 0;
        });
        if (moved || seeked || closed) sendOverlay(true, false);
        if (moved) {
            navigate("activate");
            dispatch(events);
            return;
        }
        for (const BD_EVENT &event : events) track(event);
        if (seeked) {
            startTitle(startPoint());
        } else if (closed) {
            phase_ = Phase::Content;
        } else {
            sendOverlay(false, true);
        }
    }
};

std::string descriptorPath(int fd, const char *suffix = "")
{
    return "/proc/self/fd/" + std::to_string(fd) + suffix;
}

} // namespace

int runBlurayMenu(int argc, char **argv)
{
    if (argc != 5 || argv[2][0] != '/' || argv[4][0] != '/') {
        std::fprintf(stderr, "Usage: %s bluray ABSOLUTE_LIBRARY_ROOT RELATIVE_BACKUP ABSOLUTE_SCRATCH\n", argv[0]);
        return 2;
    }
    /* The worker job owns this process: it must not outlive its parent. A parent
     * that exited before the death signal was set leaves a different parent id. */
    const pid_t parent = getppid();
    if (prctl(PR_SET_PDEATHSIG, SIGKILL) != 0 || getppid() != parent) return 1;
    if (syscall(SYS_close_range, 3U, UINT_MAX, 0) != 0) {
        std::fprintf(stderr, "Disc menu failed: cannot close inherited descriptors\n");
        return 1;
    }
    const int source = open_source(argv[2], argv[3]);
    struct stat status{};
    if (source < 0 || fstat(source, &status) != 0 || (!S_ISREG(status.st_mode) && !S_ISDIR(status.st_mode))) {
        std::fprintf(stderr, "Disc menu failed: source must be a readable regular file or directory\n");
        return 1;
    }
    /* BD-J writes its class cache, persistent storage and temporary files here. */
    const int scratch = open(argv[4], O_PATH | O_DIRECTORY | O_NOFOLLOW | O_CLOEXEC);
    struct stat scratchStatus{};
    if (scratch < 0 || fstat(scratch, &scratchStatus) != 0 || scratchStatus.st_uid != geteuid()
        || (scratchStatus.st_mode & 077) != 0) {
        std::fprintf(stderr, "Disc menu failed: scratch must be a private directory of the runtime's user\n");
        return 1;
    }
    for (const char *name : {"cache", "persistent", "tmp"}) {
        if (mkdirat(scratch, name, 0700) != 0 && errno != EEXIST) {
            std::fprintf(stderr, "Disc menu failed: cannot prepare the session scratch\n");
            return 1;
        }
    }
    if (!limitFileSize()) {
        std::fprintf(stderr, "Disc menu failed: cannot limit the size of written files\n");
        return 1;
    }
    if (!confineBluray(source, scratch, javaRuntimeReads())) {
        std::fprintf(stderr, "Disc menu failed: cannot enforce disc source confinement\n");
        return 1;
    }
    const int out = dup(STDOUT_FILENO);
    if (out < 0 || dup2(STDERR_FILENO, STDOUT_FILENO) < 0) return 1;
    /* libbluray builds BDMV paths from the disc root; reads stay within the pinned BDMV directory. */
    struct stat index{};
    const bool bdmv = S_ISDIR(status.st_mode) && fstatat(source, "index.bdmv", &index, 0) == 0;
    const std::string disc = descriptorPath(source, bdmv ? "/.." : "");
    const std::string tmp = descriptorPath(scratch, "/tmp");
    const std::string javaOptions = "-XX:-UsePerfData -XX:+UseSerialGC -Xmx512m -XX:ReservedCodeCacheSize=64m "
                                    "-XX:MaxMetaspaceSize=128m -Djava.io.tmpdir="
        + tmp + " -Duser.home=" + tmp;
    setenv("JAVA_TOOL_OPTIONS", javaOptions.c_str(), 1);
    /* libbluray keeps per-disc properties in the user cache directory. */
    setenv("XDG_CACHE_HOME", descriptorPath(scratch, "/cache").c_str(), 1);
    BLURAY *bluray = bd_init();
    if (!bluray) return 1;
    bd_set_player_setting_str(bluray, BLURAY_PLAYER_JAVA_HOME, BAANDER_BLURAY_JAVA_HOME);
    bd_set_player_setting_str(bluray, BLURAY_PLAYER_CACHE_ROOT, descriptorPath(scratch, "/cache").c_str());
    bd_set_player_setting_str(bluray, BLURAY_PLAYER_PERSISTENT_ROOT, descriptorPath(scratch, "/persistent").c_str());
    for (const auto setting : {BLURAY_PLAYER_SETTING_MENU_LANG, BLURAY_PLAYER_SETTING_AUDIO_LANG,
                               BLURAY_PLAYER_SETTING_PG_LANG}) {
        bd_set_player_setting_str(bluray, setting, "eng");
    }
    const BLURAY_DISC_INFO *info = bd_open_disc(bluray, disc.c_str(), nullptr) ? bd_get_disc_info(bluray) : nullptr;
    const char *refusal = !info || !info->bluray_detected ? "cannot open Blu-ray navigation"
        : (info->aacs_detected && !info->aacs_handled) || (info->bdplus_detected && !info->bdplus_handled)
        ? "the backup is encrypted"
        : info->bdj_detected && !info->bdj_handled ? "BD-J titles need the Java runtime"
        : !info->bdj_detected && !narrowToSource(source) ? "cannot narrow disc source confinement"
                                                          : nullptr;
    if (refusal) {
        std::fprintf(stderr, "Disc menu failed: %s\n", refusal);
        bd_close(bluray);
        return 1;
    }
    Output output(out);
    Navigator navigator(bluray, output, info->bdj_detected);
    bd_register_overlay_proc(bluray, &navigator, Navigator::overlay);
    if (info->bdj_detected) bd_register_argb_overlay_proc(bluray, &navigator, Navigator::argbOverlay, nullptr);
    if (!bd_play(bluray)) {
        std::fprintf(stderr, "Disc menu failed: cannot start disc navigation\n");
        bd_close(bluray);
        return 1;
    }
    const int result = navigator.run();
    bd_close(bluray);
    return result;
}

} // namespace baander::disc
