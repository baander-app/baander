#include <dvdnav/dvdnav.h>
#include <dvdnav/dvdnav_events.h>
#include <algorithm>
#include <array>
#include <chrono>
#include <cstdint>
#include <cstdio>
#include <cstring>
#include <fstream>
#include <iomanip>
#include <iostream>
#include <stdexcept>
#include <string>

struct CloseDisc {
    dvdnav_t* handle = nullptr;
    ~CloseDisc() {
        if (handle) dvdnav_close(handle);
    }
};

static void require(bool condition, const char* message) {
    if (!condition) throw std::runtime_error(message);
}

struct Proof {
    dvdnav_t* nav;
    std::ofstream menu;
    std::ofstream selected;
    std::ofstream palette;
    const std::chrono::steady_clock::time_point deadline =
        std::chrono::steady_clock::now() + std::chrono::seconds(10);
    std::array<std::uint32_t, 16> clut{};
    std::size_t menuBytes = 0;
    std::size_t selectedBytes = 0;
    int clutChanges = 0;
    int spuStreams = 0;
    int spuPackets = 0;
    int highlights = 0;
    int navPackets = 0;
    int stills = 0;
    int title = -1;
    int chapter = -1;
    int highlight = 0;
    bool activated = false;

    void read() {
        require(std::chrono::steady_clock::now() < deadline, "native navigation exceeded ten seconds");
        std::array<std::uint8_t, DVD_VIDEO_LB_LEN> data{};
        int event = 0;
        int length = 0;
        require(dvdnav_get_next_block(nav, data.data(), &event, &length) == DVDNAV_STATUS_OK,
                "dvdnav_get_next_block failed");
        std::int32_t currentTitle = -1, currentPart = -1;
        require(dvdnav_current_title_info(nav, &currentTitle, &currentPart) == DVDNAV_STATUS_OK,
                "dvdnav_current_title_info failed");
        title = currentTitle;
        chapter = currentPart;
        if (event == DVDNAV_BLOCK_OK || event == DVDNAV_NAV_PACKET) {
            require(length > 0 && length <= static_cast<int>(data.size()), "invalid block length");
            if (!activated && title == 0) {
                menu.write(reinterpret_cast<const char*>(data.data()), length);
                require(menu.good(), "menu packet capture failed");
                menuBytes += length;
                for (int i = 0; i + 10 < length; ++i) {
                    if (data[i] == 0 && data[i + 1] == 0 && data[i + 2] == 1 && data[i + 3] == 0xbd) {
                        const int substream = i + 9 + data[i + 8];
                        if (substream < length && data[substream] >= 0x20 && data[substream] <= 0x3f) ++spuPackets;
                    }
                }
            }
            if (activated && title == 2 && chapter == 2) {
                selected.write(reinterpret_cast<const char*>(data.data()), length);
                require(selected.good(), "selected packet capture failed");
                selectedBytes += length;
            }
        }
        switch (event) {
        case DVDNAV_SPU_CLUT_CHANGE:
            require(length >= static_cast<int>(sizeof(clut)), "incomplete CLUT event");
            std::memcpy(clut.data(), data.data(), sizeof(clut));
            ++clutChanges;
            if (!activated) {
                palette.seekp(0);
                for (std::uint32_t color : clut) {
                    palette << std::hex << std::setw(8) << std::setfill('0') << color << '\n';
                }
                require(palette.good(), "menu palette capture failed");
            }
            std::cout << "event CLUT entries=16\n";
            break;
        case DVDNAV_SPU_STREAM_CHANGE: {
            require(length >= static_cast<int>(sizeof(dvdnav_spu_stream_change_event_t)), "incomplete SPU event");
            dvdnav_spu_stream_change_event_t stream{};
            std::memcpy(&stream, data.data(), sizeof(stream));
            ++spuStreams;
            std::cout << "event SPU logical=" << stream.logical << " wide=" << stream.physical_wide
                      << " letterbox=" << stream.physical_letterbox << " pan_scan=" << stream.physical_pan_scan << '\n';
            break;
        }
        case DVDNAV_HIGHLIGHT: {
            require(length >= static_cast<int>(sizeof(dvdnav_highlight_event_t)), "incomplete highlight event");
            dvdnav_highlight_event_t selectedHighlight{};
            std::memcpy(&selectedHighlight, data.data(), sizeof(selectedHighlight));
            highlight = static_cast<int>(selectedHighlight.buttonN);
            ++highlights;
            std::cout << "event HIGHLIGHT button=" << highlight << " display=" << selectedHighlight.display << '\n';
            break;
        }
        case DVDNAV_NAV_PACKET:
            ++navPackets;
            break;
        case DVDNAV_STILL_FRAME:
            ++stills;
            break;
        case DVDNAV_WAIT:
            require(dvdnav_wait_skip(nav) == DVDNAV_STATUS_OK, "wait skip failed");
            break;
        case DVDNAV_CELL_CHANGE:
            std::cout << "event CELL title=" << title << " chapter=" << chapter
                      << " ticks=" << dvdnav_get_current_time(nav) << '\n';
            break;
        case DVDNAV_STOP:
            throw std::runtime_error("unexpected stop before proof completed");
        default:
            break;
        }
    }

    void area(int button, int mode) {
        auto* pci = dvdnav_get_current_nav_pci(nav);
        require(pci != nullptr, "missing menu PCI");
        dvdnav_highlight_area_t area{};
        require(dvdnav_get_highlight_area(pci, button, mode, &area) == DVDNAV_STATUS_OK,
                "missing authored highlight area");
        std::cout << "highlight-area button=" << button << " mode=" << mode
                  << " rect=" << area.sx << ',' << area.sy << ',' << area.ex << ',' << area.ey
                  << " palette=" << area.palette << '\n';
        require(area.sx == 90 && area.ex == 602, "authored button horizontal area differs");
        require(area.sy == static_cast<unsigned>(220 + (button - 1) * 120), "authored button vertical area differs");
        require(mode != 1 || area.palette != 0, "authored highlight palette missing");
    }
};

int main(int argc, char** argv) {
    if (argc != 3 || argv[1][0] != '/' || argv[2][0] != '/') {
        std::cerr << "Usage: qualify-dvd ABSOLUTE_DVD_PATH ABSOLUTE_CAPTURE_DIRECTORY\n";
        return 2;
    }
    try {
        std::cout << "libdvdnav=" << dvdnav_version() << '\n';
        CloseDisc disc;
        require(dvdnav_open(&disc.handle, argv[1]) == DVDNAV_STATUS_OK, "open failed");
        require(dvdnav_set_readahead_flag(disc.handle, 0) == DVDNAV_STATUS_OK, "readahead setting failed");
        require(dvdnav_set_PGC_positioning_flag(disc.handle, 1) == DVDNAV_STATUS_OK, "PGC positioning setting failed");
        Proof proof{disc.handle, std::ofstream(std::string(argv[2]) + "/menu.mpg", std::ios::binary),
                    std::ofstream(std::string(argv[2]) + "/selected.mpg", std::ios::binary),
                    std::ofstream(std::string(argv[2]) + "/menu-clut.txt")};
        require(proof.menu.good() && proof.selected.good() && proof.palette.good(), "capture files unavailable");
        for (int count = 0; count < 10000 && !proof.stills; ++count) proof.read();
        require(proof.title == 0 && proof.stills > 0, "original menu still missing");
        require(proof.clutChanges > 0 && proof.spuStreams > 0 && proof.spuPackets > 0 && proof.navPackets > 0,
                "original menu packet or graphics metadata missing");
        auto* pci = dvdnav_get_current_nav_pci(disc.handle);
        require(pci != nullptr && (pci->hli.hl_gi.btn_ns & 0x3f) == 3, "authored three-button menu missing");
        std::int32_t selected = 0;
        require(dvdnav_get_current_highlight(disc.handle, &selected) == DVDNAV_STATUS_OK && selected == 1,
                "default authored highlight differs");
        proof.area(1, 1);
        for (int expected = 2; expected <= 3; ++expected) {
            require(dvdnav_lower_button_select(disc.handle, dvdnav_get_current_nav_pci(disc.handle)) == DVDNAV_STATUS_OK,
                    "down input failed");
            for (int count = 0; count < 100 && proof.highlight != expected; ++count) proof.read();
            require(dvdnav_get_current_highlight(disc.handle, &selected) == DVDNAV_STATUS_OK && selected == expected,
                    "authored direction graph did not select expected button");
            require(proof.highlight == expected, "highlight event did not reach selected button");
            proof.area(expected, 1);
        }
        proof.area(3, 2);
        require(dvdnav_button_activate(disc.handle, dvdnav_get_current_nav_pci(disc.handle)) == DVDNAV_STATUS_OK,
                "activate input failed");
        proof.activated = true;
        for (int count = 0; count < 10000 && proof.selectedBytes < 204800; ++count) proof.read();
        require(proof.title == 2 && proof.chapter == 2 && proof.selectedBytes >= 204800,
                "authored scene did not enter selected title and chapter");
        std::cout << "PASS menu_bytes=" << proof.menuBytes << " spu_packets=" << proof.spuPackets
                  << " highlights=" << proof.highlights << " selected_bytes=" << proof.selectedBytes
                  << " selected_title=" << proof.title << " selected_chapter=" << proof.chapter
                  << " selected_ticks=" << dvdnav_get_current_time(disc.handle) << '\n';
        proof.menu.close();
        proof.selected.close();
        proof.palette.close();
        require(proof.menu.good() && proof.selected.good() && proof.palette.good(), "capture close failed");
    } catch (const std::exception& error) {
        std::cerr << "FAIL " << error.what() << '\n';
        return 1;
    }
    return 0;
}
