#include "confinement.h"
#include "overlay.h"
#include "spu.h"

#include <dvdnav/dvdnav.h>
#include <dvdnav/dvdnav_events.h>
#include <poll.h>
#include <signal.h>

#include <algorithm>
#include <array>
#include <cerrno>
#include <cstdint>
#include <cstdio>
#include <cstring>
#include <map>
#include <set>
#include <string>
#include <tuple>
#include <vector>

/* Runs the authored DVD-Video navigation of one confined backup.
 *
 * Standard input carries one command per line: "key up|down|left|right|enter",
 * "pointer X Y", "activate X Y", "menu root|title|chapter|audio|subtitle" and
 * "stop". Coordinates are coded frame pixels.
 *
 * Standard output carries one JSON object per line. A message with a "bytes" field
 * is followed by exactly that many payload bytes. "cell" messages stream the
 * program stream packs of one navigation cell in chunks of at most 1 MiB. A
 * "presentation" message closes a run of complete cells that plays once, loops,
 * or ends in an infinite still. An "overlay" message carries the composed
 * subpicture and button highlight as an RGBA PNG. A long title is reported with a
 * "title" message for ordinary title playback; short titles play inline as
 * presentations. */

namespace {

using namespace baander::disc;

constexpr std::size_t CommandLimit = 128;
constexpr std::size_t ChunkLimit = 1024U * 1024U;
constexpr std::size_t OverlayLimit = 2U * 1024U * 1024U;
constexpr std::size_t PresentationLimit = 96U * 1024U * 1024U;
constexpr long ReadBudget = 160000;
constexpr std::int64_t InlineTitleTicks = 60LL * 90000LL;

std::string jsonString(const std::string &value)
{
    std::string out = "\"";
    for (unsigned char c : value) {
        if (c == '"' || c == '\\') {
            out += '\\';
            out += static_cast<char>(c);
        } else if (c < 0x20) {
            char escaped[8];
            std::snprintf(escaped, sizeof(escaped), "\\u%04x", c);
            out += escaped;
        } else {
            out += static_cast<char>(c);
        }
    }
    return out + "\"";
}

std::string language(std::uint16_t code)
{
    const char first = static_cast<char>(code >> 8), second = static_cast<char>(code & 0xff);
    if (first < 'a' || first > 'z' || second < 'a' || second > 'z') return "null";
    return jsonString(std::string{first, second});
}

class Output {
public:
    explicit Output(int fd) : fd_(fd) {}

    bool send(const std::string &json, const std::string &payload = {})
    {
        std::string message = json;
        message += '\n';
        message += payload;
        std::size_t written = 0;
        while (written < message.size()) {
            const ssize_t result = write(fd_, message.data() + written, message.size() - written);
            if (result < 0 && errno == EINTR) continue;
            if (result <= 0) return false;
            written += static_cast<std::size_t>(result);
        }
        return true;
    }

private:
    int fd_;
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

enum class Phase { Running, Waiting, Content, Stopped };

class Navigator {
public:
    Navigator(dvdnav_t *nav, Output &output) : nav_(nav), output_(output) {}

    int run()
    {
        send("{\"type\":\"ready\",\"protocol\":1,\"format\":\"dvd\",\"libdvdnav\":"
             + jsonString(dvdnav_version()) + "}");
        while (phase_ != Phase::Stopped) {
            if (phase_ == Phase::Running) {
                step();
                if (++sinceCommands_ % 64 == 0) readCommands(0);
            } else {
                readCommands(-1);
            }
        }
        return failed_ ? 1 : 0;
    }

private:
    dvdnav_t *nav_;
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
        case DVDNAV_BLOCK_OK:
        case DVDNAV_NAV_PACKET:
            capture(block.data(), length);
            break;
        case DVDNAV_STILL_FRAME: {
            dvdnav_still_event_t still{};
            std::memcpy(&still, block.data(), sizeof(still));
            if (still.length == 0xff) settle("still", true);
            else dvdnav_still_skip(nav_);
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

    void enterCell(const dvdnav_cell_change_event_t &cell)
    {
        flushChunk();
        int32_t title = 0, programChain = 0, program = 0;
        dvdnav_current_title_program(nav_, &title, &programChain, &program);
        const CellKey key{domain_, titleSet_, programChain, cell.cellN};
        if (dvdnav_is_domain_vts(nav_) && cell.pgc_length > InlineTitleTicks) {
            emitPresentation("once", presentation_.cells);
            presentation_ = {};
            startTitle();
            return;
        }
        if (stableCells_.count(key)) {
            settle("loop", false);
            return;
        }
        const auto repeated = std::find_if(presentation_.cells.begin(), presentation_.cells.end(),
                                           [&key](const CapturedCell &captured) { return captured.key == key; });
        if (repeated != presentation_.cells.end()) {
            emitPresentation("once", {presentation_.cells.begin(), repeated});
            presentation_.cells.erase(presentation_.cells.begin(), repeated);
            settle("loop", true);
            return;
        }
        const auto programChainOf = [](const CellKey &cell) {
            return std::make_tuple(std::get<0>(cell), std::get<1>(cell), std::get<2>(cell));
        };
        if (!presentation_.cells.empty() && programChainOf(presentation_.cells.back().key) != programChainOf(key)) {
            emitPresentation("once", presentation_.cells);
            presentation_ = {};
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
        chunk_.append(reinterpret_cast<const char *>(pack), static_cast<std::size_t>(length));
        if (chunk_.size() >= ChunkLimit) flushChunk();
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

    void emitPresentation(const char *mode, const std::vector<CapturedCell> &cells)
    {
        flushChunk();
        if (cells.empty()) return;
        std::string indices = "[";
        for (const auto &cell : cells) indices += (indices.size() > 1 ? "," : "") + std::to_string(cell.index);
        indices += ']';
        ++sequence_;
        send("{\"type\":\"presentation\",\"sequence\":" + std::to_string(sequence_) + ",\"mode\":"
             + jsonString(mode) + ",\"domain\":"
             + jsonString(presentation_.domain == DVD_DOMAIN_VTSTitle ? "title" : "menu")
             + ",\"width\":" + std::to_string(presentation_.width) + ",\"height\":"
             + std::to_string(presentation_.height) + ",\"aspect\":"
             + jsonString(presentation_.wide ? "16:9" : "4:3") + ",\"cells\":" + indices + "}");
    }

    /* A loop or an infinite still waits for input. A return to the cells of the
     * presentation that last waited settles again without emitting it twice. */
    void settle(const char *mode, bool emit)
    {
        if (emit && !presentation_.cells.empty()) {
            emitPresentation(mode, presentation_.cells);
            stableCells_.clear();
            for (const auto &cell : presentation_.cells) stableCells_.insert(cell.key);
        }
        presentation_ = {};
        chunk_.clear();
        phase_ = Phase::Waiting;
        sentButton_ = -1;
        selectValidButton();
        sendOverlay();
    }

    /* The button register can outlive the menu that set it. Direction keys and
     * activation refuse an out-of-range register, so the first button is selected. */
    void selectValidButton()
    {
        pci_t *pci = dvdnav_get_current_nav_pci(nav_);
        int32_t button = 0;
        const int count = pci ? (pci->hli.hl_gi.btn_ns & 0x3f) : 0;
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
        std::string buttons = "[";
        const int count = pci ? (pci->hli.hl_gi.btn_ns & 0x3f) : 0;
        for (int number = 1; number <= count; ++number) {
            dvdnav_highlight_area_t area{};
            if (dvdnav_get_highlight_area(pci, number, 0, &area) != DVDNAV_STATUS_OK) continue;
            buttons += (buttons.size() > 1 ? "," : "");
            buttons += "{\"number\":" + std::to_string(number) + ",\"x1\":" + std::to_string(area.sx)
                + ",\"y1\":" + std::to_string(area.sy) + ",\"x2\":" + std::to_string(area.ex)
                + ",\"y2\":" + std::to_string(area.ey) + "}";
            if (number == button) {
                highlight = {number, static_cast<int>(area.sx), static_cast<int>(area.sy),
                             static_cast<int>(area.ex), static_cast<int>(area.ey), area.palette};
            }
        }
        buttons += ']';
        const auto pixels = composeOverlay(static_cast<int>(width), static_cast<int>(height),
                                           count > 0 ? activeSubpicture() : nullptr, lookup_, highlight);
        const std::string png = encodePng(static_cast<int>(width), static_cast<int>(height), pixels);
        if (png.empty() || png.size() > OverlayLimit) {
            fail("menu overlay could not be encoded within its size limit");
            return;
        }
        send("{\"type\":\"overlay\",\"presentation\":" + std::to_string(sequence_) + ",\"button\":"
                 + std::to_string(button) + ",\"buttons\":" + buttons + ",\"width\":" + std::to_string(width)
                 + ",\"height\":" + std::to_string(height) + ",\"bytes\":" + std::to_string(png.size()) + "}",
             png);
    }

    /* The VM entered a long title: report it for ordinary title playback. The
     * chapter is the authored part of title; its start comes from the title's
     * chapter table. */
    void startTitle()
    {
        int32_t title = 0, part = 0;
        dvdnav_current_title_info(nav_, &title, &part);
        const int audio = dvdnav_get_active_audio_stream(nav_);
        const int subtitle = dvdnav_get_active_spu_stream(nav_);
        const bool subtitleShown = subtitle >= 0 && (subtitle & 0x80) == 0;
        const int subtitleStream = subtitleShown ? (subtitle & 0x1f) : -1;
        send("{\"type\":\"title\",\"titleKey\":" + jsonString("dvd:title:" + std::to_string(title))
             + ",\"title\":" + std::to_string(title) + ",\"chapter\":" + std::to_string(part)
             + ",\"seconds\":" + std::to_string(static_cast<double>(dvdnav_get_current_time(nav_)) / 90000.0)
             + ",\"audio\":" + std::to_string(audio) + ",\"audioLanguage\":"
             + (audio >= 0 ? language(dvdnav_audio_stream_to_lang(nav_, static_cast<std::uint8_t>(audio))) : "null")
             + ",\"subtitle\":" + std::to_string(subtitleStream) + ",\"subtitleLanguage\":"
             + (subtitleShown ? language(dvdnav_spu_stream_to_lang(nav_, static_cast<std::uint8_t>(subtitleStream)))
                              : "null")
             + "}");
        stableCells_.clear();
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

    void navigate(const char *reason)
    {
        send(std::string("{\"type\":\"navigate\",\"reason\":") + jsonString(reason) + "}");
        presentation_ = {};
        phase_ = Phase::Running;
        blocks_ = 0;
    }

    void command(const std::string &line)
    {
        char word[16] = {0};
        int x = 0, y = 0;
        if (line.size() > CommandLimit) {
            fail("command exceeded its length limit");
            return;
        }
        if (line == "stop") {
            phase_ = Phase::Stopped;
            return;
        }
        if (std::sscanf(line.c_str(), "menu %15s", word) == 1) {
            callMenu(word, line);
            return;
        }
        if (phase_ != Phase::Waiting) {
            ignore(line);
            return;
        }
        pci_t *pci = dvdnav_get_current_nav_pci(nav_);
        dvdnav_status_t status = DVDNAV_STATUS_ERR;
        bool activates = false;
        if (std::sscanf(line.c_str(), "key %15s", word) == 1) {
            const std::string key = word;
            if (key == "up") status = dvdnav_upper_button_select(nav_, pci);
            else if (key == "down") status = dvdnav_lower_button_select(nav_, pci);
            else if (key == "left") status = dvdnav_left_button_select(nav_, pci);
            else if (key == "right") status = dvdnav_right_button_select(nav_, pci);
            else if (key == "enter") {
                status = dvdnav_button_activate(nav_, pci);
                activates = true;
            }
        } else if (std::sscanf(line.c_str(), "pointer %d %d", &x, &y) == 2) {
            status = dvdnav_mouse_select(nav_, pci, x, y);
        } else if (std::sscanf(line.c_str(), "activate %d %d", &x, &y) == 2) {
            status = dvdnav_mouse_activate(nav_, pci, x, y);
            activates = true;
        }
        if (status != DVDNAV_STATUS_OK) {
            ignore(line);
            return;
        }
        if (activates) navigate("activate");
        else sendOverlay();
    }

    void callMenu(const std::string &which, const std::string &line)
    {
        static const std::map<std::string, DVDMenuID_t> menus = {
            {"root", DVD_MENU_Root}, {"title", DVD_MENU_Title}, {"chapter", DVD_MENU_Part},
            {"audio", DVD_MENU_Audio}, {"subtitle", DVD_MENU_Subpicture}};
        const auto found = menus.find(which);
        const bool called = found != menus.end()
            && (dvdnav_menu_call(nav_, found->second) == DVDNAV_STATUS_OK
                || (found->second == DVD_MENU_Root && dvdnav_menu_call(nav_, DVD_MENU_Title) == DVDNAV_STATUS_OK));
        if (!called) {
            ignore(line);
            return;
        }
        stableCells_.clear();
        navigate("menu");
    }
};

} // namespace

int main(int argc, char **argv)
{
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
    const int result = Navigator(nav, output).run();
    dvdnav_close(nav);
    return result;
}
