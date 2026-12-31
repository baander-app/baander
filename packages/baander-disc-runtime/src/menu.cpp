#include "bluray_menu.h"
#include "command_confinement.h"
#include "confinement.h"
#include "dvd_chain.h"
#include "menu_protocol.h"
#include "overlay.h"
#include "spu.h"

#include <dvdnav/dvdnav.h>
#include <dvdnav/dvdnav_events.h>
#include <dvdread/dvd_reader.h>
#include <dvdread/ifo_read.h>
#include <poll.h>
#include <signal.h>

#include <algorithm>
#include <array>
#include <cerrno>
#include <chrono>
#include <cstdint>
#include <cstdio>
#include <cstring>
#include <map>
#include <memory>
#include <optional>
#include <set>
#include <string>
#include <tuple>
#include <vector>

/* libdvdnav 6.1 exports this seek without declaring it. It finds the VOBU for a
 * program chain time through the title set's time map, or by interpolating within
 * the cell when the map is unusable. Mode 0 is the only implemented mode. */
extern "C" dvdnav_status_t dvdnav_jump_to_sector_by_time(dvdnav_t *self, uint64_t time_in_pts_ticks, int32_t mode);

/* Runs the authored DVD-Video navigation of one confined backup.
 *
 * Standard input carries one command per line: "key up|down|left|right|enter",
 * "pointer X Y", "activate X Y", "menu root|title|chapter|audio|subtitle" with an
 * optional "TITLE SECONDS" position, "ended TITLE" and "stop". Coordinates are
 * coded frame pixels.
 *
 * Standard output carries one JSON object per line. A message with a "bytes" field
 * is followed by exactly that many payload bytes, and an overlay's "actionBytes"
 * follow those. "cell" messages stream the program stream packs of one navigation
 * cell in chunks of at most 1 MiB. A "presentation" message closes a run of
 * complete cells that plays once, loops, or ends in a still. An "overlay" message
 * carries the composed subpicture with the selected button in its select colours,
 * then in its action colours, as RGBA PNGs. A long title is reported with a
 * "title" message for ordinary title playback; short titles, and longer ones that
 * loop or branch between their cells, play inline as presentations. */

namespace {

using namespace baander::disc;
using Clock = std::chrono::steady_clock;

constexpr std::size_t CommandLimit = 128;
constexpr std::size_t OverlayLimit = 2U * 1024U * 1024U;
constexpr std::size_t PresentationLimit = 256U * 1024U * 1024U;
/* The longest stretch of an interactive title that plays here: its encode delays the viewer. */
constexpr std::size_t InlineStretchLimit = 96U * 1024U * 1024U;
constexpr long ReadBudget = 160000;
constexpr std::int64_t InlineTitleTicks = 60LL * TicksPerSecond;

std::string language(std::uint16_t code)
{
    const char first = static_cast<char>(code >> 8), second = static_cast<char>(code & 0xff);
    if (first < 'a' || first > 'z' || second < 'a' || second > 'z') return "null";
    return jsonString(std::string{first, second});
}

/* The program chains of the title sets, which libdvdnav does not expose. */
class ProgramChains {
public:
    explicit ProgramChains(std::string path) : path_(std::move(path)) {}

    /* Null when the title set or its chain cannot be read. */
    const pgc_t *find(int titleSet, int number)
    {
        if (titleSet < 1 || number < 1) return nullptr;
        auto found = titleSets_.find(titleSet);
        if (found == titleSets_.end()) {
            if (!reader_) reader_.reset(DVDOpen(path_.c_str()));
            found = titleSets_.emplace(titleSet, TitleSet(reader_ ? ifoOpen(reader_.get(), titleSet) : nullptr)).first;
        }
        const ifo_handle_t *titles = found->second.get();
        if (!titles || !titles->vts_pgcit || !titles->vts_pgcit->pgci_srp
            || number > titles->vts_pgcit->nr_of_pgci_srp) {
            return nullptr;
        }
        return titles->vts_pgcit->pgci_srp[number - 1].pgc;
    }

private:
    struct Close {
        void operator()(dvd_reader_t *reader) const { DVDClose(reader); }
        void operator()(ifo_handle_t *titles) const { ifoClose(titles); }
    };
    using TitleSet = std::unique_ptr<ifo_handle_t, Close>;

    std::string path_;
    std::unique_ptr<dvd_reader_t, Close> reader_;
    std::map<int, TitleSet> titleSets_;
};

/* Domain, title set, program chain and cell number identify an authored cell. */
using CellKey = std::tuple<int, int, int, int>;

struct CapturedCell {
    CellKey key;
    int index;
};

struct Presentation {
    std::vector<CapturedCell> cells;
    std::size_t bytes = 0;
    int domain = 0;
    std::uint32_t width = 720, height = 480;
    bool wide = false;
};

/* A position menu call waits until the VM has entered the requested title. */
struct PendingMenu {
    DVDMenuID_t menu;
    std::int64_t ticks;
    std::string line;
};

/* The program chains of an ending title that were sought to their last VOBU. */
struct Ending {
    int title = 0;
    std::set<int> chains;
    int chain = 0;
    int tailCell = 0;
    bool sought = true;
};

enum class Phase { Running, Waiting, Content, Stopped };

class Navigator {
public:
    Navigator(dvdnav_t *nav, ProgramChains &chains, Output &output) : nav_(nav), chains_(chains), output_(output) {}

    int run()
    {
        send("{\"type\":\"ready\",\"protocol\":1,\"format\":\"dvd\",\"libdvdnav\":"
             + jsonString(dvdnav_version()) + "}");
        while (phase_ != Phase::Stopped) {
            if (phase_ == Phase::Running) {
                step();
                if (++sinceCommands_ % 64 == 0) readCommands(0);
            } else if (stillDeadline_) {
                const auto remaining
                    = std::chrono::ceil<std::chrono::milliseconds>(*stillDeadline_ - Clock::now()).count();
                if (remaining > 0) readCommands(static_cast<int>(remaining));
                else endStill();
            } else {
                readCommands(-1);
            }
        }
        return failed_ ? 1 : 0;
    }

private:
    dvdnav_t *nav_;
    ProgramChains &chains_;
    Output &output_;
    Phase phase_ = Phase::Running;
    bool failed_ = false;
    long blocks_ = 0;
    long sinceCommands_ = 0;
    int sequence_ = 0;
    int nextCell_ = 0;
    std::string chunk_;
    std::array<std::uint32_t, 16> lookup_{};
    int spuPhysical_ = 0;
    std::map<int, SubpictureAssembler> assemblers_;
    std::map<int, Subpicture> subpictures_;
    Presentation presentation_;
    std::set<CellKey> stableCells_;
    int domain_ = 0, titleSet_ = 0;
    std::string input_;
    int sentButton_ = -1;
    /* The cell at which a search for a waiting loop's buttons began. */
    std::optional<CellKey> buttonSearch_;
    std::optional<Clock::time_point> stillDeadline_;
    bool titlePending_ = false;
    std::optional<int> playingTitle_;
    std::optional<PendingMenu> pendingMenu_;
    std::optional<Ending> ending_;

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

    void step()
    {
        std::array<std::uint8_t, DVD_VIDEO_LB_LEN> block{};
        int event = 0, length = 0;
        if (dvdnav_get_next_block(nav_, block.data(), &event, &length) != DVDNAV_STATUS_OK) {
            fail(std::string("navigation read failed: ") + dvdnav_err_to_string(nav_));
            return;
        }
        if (++blocks_ > ReadBudget) {
            fail("navigation exceeded its read budget before a stable menu");
            return;
        }
        switch (event) {
        case DVDNAV_NAV_PACKET:
            if (titlePending_) {
                startTitle();
                break;
            }
            capture(block.data(), length);
            if (buttonSearch_ && hasButtons()) awaitInput();
            break;
        case DVDNAV_BLOCK_OK:
            capture(block.data(), length);
            break;
        case DVDNAV_STILL_FRAME: {
            dvdnav_still_event_t still{};
            std::memcpy(&still, block.data(), sizeof(still));
            const auto seconds = stillSeconds(still.length);
            if (seconds == 0) {
                dvdnav_still_skip(nav_);
                break;
            }
            settle("still", seconds);
            awaitInput();
            if (seconds) stillDeadline_ = Clock::now() + std::chrono::seconds(*seconds);
            break;
        }
        case DVDNAV_WAIT:
            dvdnav_wait_skip(nav_);
            break;
        case DVDNAV_SPU_CLUT_CHANGE:
            std::memcpy(lookup_.data(), block.data(), sizeof(lookup_));
            break;
        case DVDNAV_SPU_STREAM_CHANGE: {
            dvdnav_spu_stream_change_event_t stream{};
            std::memcpy(&stream, block.data(), sizeof(stream));
            if (stream.physical_wide >= 0) spuPhysical_ = stream.physical_wide;
            break;
        }
        case DVDNAV_VTS_CHANGE: {
            dvdnav_vts_change_event_t change{};
            std::memcpy(&change, block.data(), sizeof(change));
            domain_ = change.new_domain;
            titleSet_ = change.new_vtsN;
            break;
        }
        case DVDNAV_CELL_CHANGE: {
            dvdnav_cell_change_event_t cell{};
            std::memcpy(&cell, block.data(), sizeof(cell));
            enterCell(cell);
            break;
        }
        case DVDNAV_HOP_CHANNEL:
            for (auto &[stream, assembler] : assemblers_) assembler.reset();
            subpictures_.clear();
            stableCells_.clear();
            break;
        case DVDNAV_STOP:
            emitPresentation("once", presentation_.cells);
            presentation_ = {};
            send("{\"type\":\"stopped\"}");
            phase_ = Phase::Stopped;
            break;
        default:
            break;
        }
    }

    /* An interactive chain plays here at any length, as long as each stretch of it stays within
     * InlineStretchLimit: FFmpeg would end at its first jump back and show no buttons. */
    bool playsInline(int programChain)
    {
        const pgc_t *chain = chains_.find(titleSet_, programChain);
        return chain && dvd_chain_is_interactive(chain)
            && dvd_chain_longest_stretch(chain) <= InlineStretchLimit / DVD_VIDEO_LB_LEN;
    }

    void enterCell(const dvdnav_cell_change_event_t &cell)
    {
        flushChunk();
        titlePending_ = false;
        if (pendingMenu_ && openPendingMenu(cell.pgc_length)) return;
        int32_t title = 0, programChain = 0, program = 0;
        dvdnav_current_title_program(nav_, &title, &programChain, &program);
        if (ending_ && continueEnding(title, programChain, cell.cellN)) return;
        const CellKey key{domain_, titleSet_, programChain, cell.cellN};
        if (buttonSearch_) {
            switch (searchButtons(stableCells_, *buttonSearch_, key)) {
            case ButtonSearch::Continue:
                return;
            case ButtonSearch::RoundEnded:
                awaitInput();
                return;
            case ButtonSearch::LoopLeft:
                buttonSearch_.reset();
                break;
            }
        }
        if (dvdnav_is_domain_vts(nav_) && cell.pgc_length > InlineTitleTicks && !playsInline(programChain)) {
            emitPresentation("once", presentation_.cells);
            presentation_ = {};
            /* Reported at the next NAV packet, whose cell elapsed time places a
             * resume inside the cell. */
            titlePending_ = true;
            return;
        }
        std::vector<CellKey> captured;
        for (const auto &cell : presentation_.cells) captured.push_back(cell.key);
        const auto sameProgramChain = [](const CellKey &left, const CellKey &right) {
            return std::get<0>(left) == std::get<0>(right) && std::get<1>(left) == std::get<1>(right)
                && std::get<2>(left) == std::get<2>(right);
        };
        const CellJoinResult join = joinCell(stableCells_, captured, key, sameProgramChain);
        switch (join.join) {
        case CellJoin::Settle:
            settleLoop(key, false);
            return;
        case CellJoin::Loop: {
            const auto repeated = presentation_.cells.begin() + static_cast<std::ptrdiff_t>(join.repeat);
            emitPresentation("once", {presentation_.cells.begin(), repeated});
            presentation_.cells.erase(presentation_.cells.begin(), repeated);
            settleLoop(key, true);
            return;
        }
        case CellJoin::Replay:
            stableCells_.clear();
            [[fallthrough]];
        case CellJoin::Close:
            emitPresentation("once", presentation_.cells);
            presentation_ = {};
            break;
        case CellJoin::Append:
            break;
        }
        if (presentation_.cells.empty()) {
            presentation_.domain = domain_;
            dvdnav_get_video_resolution(nav_, &presentation_.width, &presentation_.height);
            presentation_.wide = dvdnav_get_video_aspect(nav_) == 3;
        }
        presentation_.cells.push_back({key, ++nextCell_});
    }

    void capture(const std::uint8_t *pack, int length)
    {
        if (presentation_.cells.empty() || length <= 0) return;
        presentation_.bytes += static_cast<std::size_t>(length);
        if (presentation_.bytes > PresentationLimit) {
            fail("menu presentation exceeded its size limit");
            return;
        }
        appendCellUnit(chunk_, pack, static_cast<std::size_t>(length), [this] { flushChunk(); });
        forEachPrivateStream(pack, static_cast<std::size_t>(length),
                             [this](std::uint8_t substream, const std::uint8_t *payload, std::size_t size) {
            if (substream < 0x20 || substream > 0x3f) return;
            const int stream = substream - 0x20;
            if (auto unit = assemblers_[stream].append(payload, size)) {
                if (auto picture = decodeSubpicture(*unit)) subpictures_[stream] = std::move(*picture);
            }
        });
    }

    void flushChunk()
    {
        if (chunk_.empty() || presentation_.cells.empty()) {
            chunk_.clear();
            return;
        }
        send("{\"type\":\"cell\",\"cell\":" + std::to_string(presentation_.cells.back().index)
                 + ",\"bytes\":" + std::to_string(chunk_.size()) + "}",
             chunk_);
        chunk_.clear();
    }

    void emitPresentation(const char *mode, const std::vector<CapturedCell> &cells,
                          std::optional<int> stillTime = std::nullopt)
    {
        flushChunk();
        if (cells.empty()) return;
        PresentationFields fields{++sequence_, mode, presentation_.domain == DVD_DOMAIN_VTSTitle,
                                  presentation_.width, presentation_.height, presentation_.wide, {}, stillTime};
        for (const auto &cell : cells) fields.cells.push_back(cell.index);
        send(presentationMessage(fields));
    }

    /* Emits the presentation that waits next. A return to the cells of the one that last
     * waited settles again without emitting it twice. */
    void settle(const char *mode, std::optional<int> stillTime = std::nullopt)
    {
        if (!presentation_.cells.empty()) {
            emitPresentation(mode, presentation_.cells, stillTime);
            stableCells_.clear();
            for (const auto &cell : presentation_.cells) stableCells_.insert(cell.key);
        }
        presentation_ = {};
        chunk_.clear();
    }

    /* A loop can start with a cell that has no buttons, such as a lead-in. Reading on through
     * the loop then finds the cell that has them; one whole round without any ends the search. */
    void settleLoop(const CellKey &start, bool emit)
    {
        if (emit) settle("loop");
        if (hasButtons()) {
            awaitInput();
            return;
        }
        buttonSearch_ = start;
        blocks_ = 0;
    }

    /* A loop or a still waits for input; a finite still also waits for its time. */
    void awaitInput()
    {
        buttonSearch_.reset();
        phase_ = Phase::Waiting;
        sentButton_ = -1;
        selectValidButton();
        sendOverlay();
    }

    /* The still's time has passed: navigation continues after it. */
    void endStill()
    {
        sendNavigate("still");
        stillDeadline_.reset();
        dvdnav_still_skip(nav_);
        phase_ = Phase::Running;
        blocks_ = 0;
    }

    bool hasButtons()
    {
        const pci_t *pci = dvdnav_get_current_nav_pci(nav_);
        return pci && buttonCount(*pci) > 0;
    }

    /* The button register can outlive the menu that set it. Direction keys and
     * activation refuse an out-of-range register, so the first button is selected. */
    void selectValidButton()
    {
        pci_t *pci = dvdnav_get_current_nav_pci(nav_);
        int32_t button = 0;
        const int count = pci ? buttonCount(*pci) : 0;
        if (count > 0 && dvdnav_get_current_highlight(nav_, &button) == DVDNAV_STATUS_OK
            && (button < 1 || button > count)) {
            dvdnav_button_select(nav_, pci, 1);
        }
    }

    const Subpicture *activeSubpicture() const
    {
        const auto found = subpictures_.find(spuPhysical_);
        if (found != subpictures_.end()) return &found->second;
        return subpictures_.empty() ? nullptr : &subpictures_.begin()->second;
    }

    void sendOverlay()
    {
        pci_t *pci = dvdnav_get_current_nav_pci(nav_);
        int32_t button = 0;
        if (dvdnav_get_current_highlight(nav_, &button) != DVDNAV_STATUS_OK) button = 0;
        if (button == sentButton_) return;
        sentButton_ = button;
        std::uint32_t width = 720, height = 480;
        dvdnav_get_video_resolution(nav_, &width, &height);
        Highlight highlight;
        ButtonColours colours;
        std::string buttons = "[";
        const int count = pci ? buttonCount(*pci) : 0;
        for (int number = 1; number <= count; ++number) {
            dvdnav_highlight_area_t area{};
            if (dvdnav_get_highlight_area(pci, number, 0, &area) != DVDNAV_STATUS_OK) continue;
            buttons += (buttons.size() > 1 ? "," : "");
            buttons += "{\"number\":" + std::to_string(number) + ",\"x1\":" + std::to_string(area.sx)
                + ",\"y1\":" + std::to_string(area.sy) + ",\"x2\":" + std::to_string(area.ex)
                + ",\"y2\":" + std::to_string(area.ey) + "}";
            if (number == button) {
                colours = buttonColours(*pci, number);
                highlight = {number, static_cast<int>(area.sx), static_cast<int>(area.sy),
                             static_cast<int>(area.ex), static_cast<int>(area.ey), colours.select};
            }
        }
        buttons += ']';
        const auto images = encodeOverlayStates(static_cast<int>(width), static_cast<int>(height),
                                                count > 0 ? activeSubpicture() : nullptr, lookup_, highlight,
                                                colours.action);
        if (images.select.empty() || images.select.size() > OverlayLimit || images.action.size() > OverlayLimit) {
            fail("menu overlay could not be encoded within its size limit");
            return;
        }
        send("{\"type\":\"overlay\",\"presentation\":" + std::to_string(sequence_) + ",\"button\":"
                 + std::to_string(button) + ",\"buttons\":" + buttons + ",\"width\":" + std::to_string(width)
                 + ",\"height\":" + std::to_string(height) + ",\"bytes\":" + std::to_string(images.select.size())
                 + ",\"actionBytes\":" + std::to_string(images.action.size()) + "}",
             images.select + images.action);
    }

    /* The VM entered a long title: report it for ordinary title playback. The
     * chapter is the authored part of title. The time is the program chain time of
     * the VOBU the VM entered, so a resume reports its own position. */
    void startTitle()
    {
        titlePending_ = false;
        int32_t title = 0, part = 0;
        dvdnav_current_title_info(nav_, &title, &part);
        const int audio = dvdnav_get_active_audio_stream(nav_);
        const int subtitle = dvdnav_get_active_spu_stream(nav_);
        const bool subtitleShown = subtitle >= 0 && (subtitle & 0x80) == 0;
        const int subtitleStream = subtitleShown ? (subtitle & 0x1f) : -1;
        send("{\"type\":\"title\",\"titleKey\":" + jsonString("dvd:title:" + std::to_string(title))
             + ",\"title\":" + std::to_string(title) + ",\"chapter\":" + std::to_string(part)
             + ",\"seconds\":"
             + std::to_string(static_cast<double>(presentationTicks(dvdnav_get_current_time(nav_), ntsc()))
                              / TicksPerSecond)
             + ",\"audio\":" + std::to_string(audio) + ",\"audioLanguage\":"
             + (audio >= 0 ? language(dvdnav_audio_stream_to_lang(nav_, static_cast<std::uint8_t>(audio))) : "null")
             + ",\"subtitle\":" + std::to_string(subtitleStream) + ",\"subtitleLanguage\":"
             + (subtitleShown ? language(dvdnav_spu_stream_to_lang(nav_, static_cast<std::uint8_t>(subtitleStream)))
                              : "null")
             + "}");
        stableCells_.clear();
        playingTitle_ = title;
        phase_ = Phase::Content;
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

    /* Drops what the earlier navigation captured, waited for or reported. */
    void resetNavigation()
    {
        presentation_ = {};
        chunk_.clear();
        phase_ = Phase::Running;
        blocks_ = 0;
        buttonSearch_.reset();
        stillDeadline_.reset();
        titlePending_ = false;
        playingTitle_.reset();
        pendingMenu_.reset();
        ending_.reset();
    }

    void sendNavigate(const char *reason)
    {
        send(std::string("{\"type\":\"navigate\",\"reason\":") + jsonString(reason) + "}");
    }

    void navigate(const char *reason)
    {
        sendNavigate(reason);
        resetNavigation();
    }

    /* NTSC title sets have frames 480 or 240 lines high, PAL ones 576 or 288. */
    bool ntsc()
    {
        std::uint32_t width = 0, height = 0;
        dvdnav_get_video_resolution(nav_, &width, &height);
        return height == 480 || height == 240;
    }

    void command(const std::string &line)
    {
        if (line.size() > CommandLimit) {
            fail("command exceeded its length limit");
            return;
        }
        const Command parsed = parseCommand(line);
        switch (parsed.kind) {
        case Command::Kind::Stop:
            phase_ = Phase::Stopped;
            return;
        case Command::Kind::Menu:
            callMenu(parsed, line);
            return;
        case Command::Kind::Ended:
            endTitle(parsed, line);
            return;
        case Command::Kind::Invalid:
            ignore(line);
            return;
        default:
            break;
        }
        if (phase_ != Phase::Waiting) {
            ignore(line);
            return;
        }
        pci_t *pci = dvdnav_get_current_nav_pci(nav_);
        dvdnav_status_t status = DVDNAV_STATUS_ERR;
        bool activates = false;
        if (parsed.kind == Command::Kind::Key) {
            if (parsed.word == "up") status = dvdnav_upper_button_select(nav_, pci);
            else if (parsed.word == "down") status = dvdnav_lower_button_select(nav_, pci);
            else if (parsed.word == "left") status = dvdnav_left_button_select(nav_, pci);
            else if (parsed.word == "right") status = dvdnav_right_button_select(nav_, pci);
            else {
                status = dvdnav_button_activate(nav_, pci);
                activates = true;
            }
        } else if (parsed.kind == Command::Kind::Pointer) {
            status = dvdnav_mouse_select(nav_, pci, parsed.x, parsed.y);
        } else {
            status = dvdnav_mouse_activate(nav_, pci, parsed.x, parsed.y);
            activates = true;
        }
        if (status != DVDNAV_STATUS_OK) {
            ignore(line);
            return;
        }
        int32_t button = 0;
        if (parsed.kind == Command::Kind::Key && dvdnav_get_current_highlight(nav_, &button) == DVDNAV_STATUS_OK
            && autoActivates(*pci, button)) {
            activates = true;
        }
        if (activates) navigate("activate");
        else sendOverlay();
    }

    bool enterMenu(DVDMenuID_t menu)
    {
        return dvdnav_menu_call(nav_, menu) == DVDNAV_STATUS_OK
            || (menu == DVD_MENU_Root && dvdnav_menu_call(nav_, DVD_MENU_Title) == DVDNAV_STATUS_OK);
    }

    /* The position form plays the title first, so that its program chain is current
     * when the menu is called from the requested time. */
    void callMenu(const Command &parsed, const std::string &line)
    {
        static const std::map<std::string, DVDMenuID_t> menus = {
            {"root", DVD_MENU_Root}, {"title", DVD_MENU_Title}, {"chapter", DVD_MENU_Part},
            {"audio", DVD_MENU_Audio}, {"subtitle", DVD_MENU_Subpicture}};
        const DVDMenuID_t menu = menus.at(parsed.word);
        if (!parsed.ticks) {
            if (!enterMenu(menu)) {
                ignore(line);
                return;
            }
            stableCells_.clear();
            navigate("menu");
            return;
        }
        int32_t titles = 0;
        if (dvdnav_get_number_of_titles(nav_, &titles) != DVDNAV_STATUS_OK || parsed.title > titles
            || dvdnav_title_play(nav_, parsed.title) != DVDNAV_STATUS_OK) {
            ignore(line);
            return;
        }
        resetNavigation();
        pendingMenu_ = PendingMenu{menu, *parsed.ticks, line};
    }

    /* The VM entered the requested title. Placing it at the requested time before
     * the menu call makes that time the resume point. The time-map seek fails past
     * the last cell and can step beyond a cell in its last VOBUs, so the time is
     * held one second before the program chain's end. The sector search, which a
     * still refuses, covers a failed time-map seek; failing both leaves the title
     * start. If no menu answers, navigation continues in the title. Program chain
     * and seek times are navigation times. */
    bool openPendingMenu(std::int64_t programChainTicks)
    {
        const PendingMenu pending = *pendingMenu_;
        pendingMenu_.reset();
        const std::int64_t ticks = std::min(navigationTicks(pending.ticks, ntsc()),
                                            std::max<std::int64_t>(0, programChainTicks - TicksPerSecond));
        if (ticks > 0
            && dvdnav_jump_to_sector_by_time(nav_, static_cast<std::uint64_t>(ticks), 0) != DVDNAV_STATUS_OK) {
            dvdnav_sector_search(nav_, 1, SEEK_END);
        }
        if (!enterMenu(pending.menu)) {
            ignore(pending.line);
            return false;
        }
        stableCells_.clear();
        navigate("menu");
        return true;
    }

    /* The viewer reached the end of the reported title: run its post commands from
     * the last VOBU of its program chain and follow where they lead. */
    void endTitle(const Command &parsed, const std::string &line)
    {
        int32_t title = 0, programChain = 0, program = 0;
        if (phase_ != Phase::Content || !endsReportedTitle(parsed, playingTitle_)
            || dvdnav_current_title_program(nav_, &title, &programChain, &program) != DVDNAV_STATUS_OK
            || dvdnav_sector_search(nav_, 1, SEEK_END) != DVDNAV_STATUS_OK) {
            ignore(line);
            return;
        }
        navigate("ended");
        ending_ = Ending{title, {programChain}, programChain};
    }

    /* While a title ends, the cells from its last VOBU play out unreported, and a
     * further program chain of the same title is sought to its end as well. Any
     * other cell, including a return to a chain that already ended, ends the
     * ending. */
    bool continueEnding(int title, int programChain, int cellNumber)
    {
        Ending &ending = *ending_;
        if (dvdnav_is_domain_vts(nav_) && title == ending.title) {
            if (ending.sought && programChain == ending.chain) {
                ending.sought = false;
                ending.tailCell = cellNumber;
                return true;
            }
            if (!ending.sought && programChain == ending.chain && cellNumber > ending.tailCell) return true;
            if (!ending.chains.count(programChain) && dvdnav_sector_search(nav_, 1, SEEK_END) == DVDNAV_STATUS_OK) {
                ending.chains.insert(programChain);
                ending.chain = programChain;
                ending.sought = true;
                return true;
            }
        }
        ending_.reset();
        return false;
    }
};

} // namespace

int main(int argc, char **argv)
{
    if (argc > 1 && std::strcmp(argv[1], "bluray") == 0) return baander::disc::runBlurayMenu(argc, argv);
    if (argc > 1 && std::strcmp(argv[1], "confine") == 0) {
        static const command_program programs[] = {
            {"/usr/bin/ffmpeg", COMMAND_DISC, 0, 0},
            {"/usr/bin/ffprobe", COMMAND_DISC, 0, 0},
            {"/usr/bin/pdfinfo", COMMAND_DOCUMENT, 0, 0},
            {"/usr/bin/pdftotext", COMMAND_DOCUMENT, 0, 0},
            {"/usr/bin/pdftoppm", COMMAND_DOCUMENT, 0, 0},
            {"/usr/bin/tesseract", COMMAND_DOCUMENT, 1, 0},
            {"/usr/bin/baander-comic", COMMAND_DOCUMENT, 0, COMMAND_ARCHIVE_FILE_BYTES},
            {"/usr/local/bin/php", COMMAND_SCRIPT, 0, COMMAND_ARCHIVE_FILE_BYTES},
        };
        return command_run(argc, argv, programs, sizeof(programs) / sizeof(programs[0]));
    }
    if (argc != 4 || std::strcmp(argv[1], "dvd") != 0 || argv[2][0] != '/') {
        std::fprintf(stderr, "Usage: %s dvd ABSOLUTE_LIBRARY_ROOT RELATIVE_BACKUP\n", argv[0]);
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
    if (!confine_source(source, &status)) {
        std::fprintf(stderr, "Disc menu failed: cannot enforce disc source confinement\n");
        return 1;
    }
    const int out = dup(STDOUT_FILENO);
    if (out < 0 || dup2(STDERR_FILENO, STDOUT_FILENO) < 0) return 1;
    char path[64];
    std::snprintf(path, sizeof(path), "/proc/self/fd/%d", source);
    dvdnav_t *nav = nullptr;
    if (dvdnav_open(&nav, path) != DVDNAV_STATUS_OK) {
        std::fprintf(stderr, "Disc menu failed: cannot open DVD navigation\n");
        return 1;
    }
    dvdnav_set_readahead_flag(nav, 0);
    dvdnav_set_PGC_positioning_flag(nav, 1);
    char english[] = "en";
    dvdnav_menu_language_select(nav, english);
    dvdnav_audio_language_select(nav, english);
    dvdnav_spu_language_select(nav, english);
    Output output(out);
    ProgramChains chains(path);
    const int result = Navigator(nav, chains, output).run();
    dvdnav_close(nav);
    return result;
}
