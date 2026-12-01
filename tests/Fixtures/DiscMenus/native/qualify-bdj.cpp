#include <libbluray/bluray.h>
#include <libbluray/keys.h>
#include <libbluray/overlay.h>

#include <algorithm>
#include <chrono>
#include <cstdint>
#include <cstdio>
#include <cstdlib>
#include <filesystem>
#include <memory>
#include <mutex>
#include <thread>
#include <vector>

namespace fs = std::filesystem;

struct Menu {
    std::mutex mutex;
    std::vector<uint32_t> pixels;
    fs::path captures;
    unsigned width = 0;
    unsigned height = 0;
    bool initial = false;
    bool changed = false;
    bool failed = false;
};

static bool capture(const Menu &menu, const char *name)
{
    const fs::path path = menu.captures / name;
    FILE *file = std::fopen(path.c_str(), "wb");
    if (!file) return false;
    bool valid = std::fprintf(file, "P6\n%u %u\n255\n", menu.width, menu.height) > 0;
    for (uint32_t pixel : menu.pixels) {
        const unsigned char rgb[] = {
            static_cast<unsigned char>(pixel >> 16),
            static_cast<unsigned char>(pixel >> 8),
            static_cast<unsigned char>(pixel),
        };
        if (std::fwrite(rgb, 1, sizeof rgb, file) != sizeof rgb) {
            valid = false;
            break;
        }
    }
    return std::fclose(file) == 0 && valid;
}

static void overlay(void *opaque, const BD_ARGB_OVERLAY *event)
{
    if (!event) return;
    auto &menu = *static_cast<Menu *>(opaque);
    std::lock_guard<std::mutex> guard(menu.mutex);
    if (menu.failed || event->plane != BD_OVERLAY_IG) return;
    try {
        if (event->cmd == BD_ARGB_OVERLAY_INIT) {
            if (event->w != 1920 || event->h != 1080) {
                menu.failed = true;
                return;
            }
            menu.width = event->w;
            menu.height = event->h;
            menu.pixels.assign(static_cast<size_t>(menu.width) * menu.height, 0);
        }
        if (event->cmd == BD_ARGB_OVERLAY_DRAW) {
            if (!event->argb || event->stride < event->w || menu.pixels.empty()
                || event->x + event->w > menu.width || event->y + event->h > menu.height) {
                menu.failed = true;
                return;
            }
            for (unsigned y = 0; y < event->h; ++y) {
                std::copy_n(event->argb + static_cast<size_t>(y) * event->stride, event->w,
                            menu.pixels.data() + static_cast<size_t>(y + event->y) * menu.width + event->x);
            }
        }
        if (event->cmd != BD_ARGB_OVERLAY_FLUSH || menu.pixels.empty()) return;
        const uint32_t left = menu.pixels[550 * menu.width + 300];
        const uint32_t right = menu.pixels[550 * menu.width + 1000];
        std::printf("ARGB left=%08x right=%08x\n", left, right);
        if (!menu.initial && left == 0xffffff00 && right == 0xff808080) {
            menu.initial = capture(menu, "initial.ppm");
            menu.failed = !menu.initial;
        }
        if (menu.initial && !menu.changed && left == 0xff808080 && right == 0xffffff00) {
            menu.changed = capture(menu, "selected.ppm");
            menu.failed = !menu.changed;
        }
    } catch (...) {
        menu.failed = true;
    }
}

int main(int argc, char **argv)
{
    if (argc != 3 || !fs::is_directory(argv[2])) {
        std::fprintf(stderr, "Usage: %s BDJ_FIXTURE_PATH EXISTING_CAPTURE_DIRECTORY\n", argv[0]);
        return 2;
    }
    std::setvbuf(stdout, nullptr, _IOLBF, 0);
    Menu menu;
    menu.captures = fs::absolute(argv[2]);
    fs::create_directories(menu.captures / "cache");
    fs::create_directories(menu.captures / "persistent");
    std::unique_ptr<BLURAY, decltype(&bd_close)> disc(bd_init(), bd_close);
    if (!disc) return 1;
    if (const char *java = std::getenv("JAVA_HOME")) {
        bd_set_player_setting_str(disc.get(), BLURAY_PLAYER_JAVA_HOME, java);
    }
    bd_set_player_setting_str(disc.get(), BLURAY_PLAYER_CACHE_ROOT, (menu.captures / "cache").c_str());
    bd_set_player_setting_str(disc.get(), BLURAY_PLAYER_PERSISTENT_ROOT, (menu.captures / "persistent").c_str());
    bd_set_player_setting(disc.get(), BLURAY_PLAYER_SETTING_PERSISTENT_STORAGE, 0);
    if (!bd_open_disc(disc.get(), argv[1], nullptr)) return 1;
    const BLURAY_DISC_INFO *info = bd_get_disc_info(disc.get());
    if (!info || !info->bdj_detected || !info->bdj_handled) return 1;
    int major, minor, micro;
    bd_get_version(&major, &minor, &micro);
    std::printf("libbluray %d.%d.%d; authored BD-J available\n", major, minor, micro);
    bd_register_argb_overlay_proc(disc.get(), &menu, overlay, nullptr);
    if (!bd_play(disc.get())) return 1;

    const fs::path streamPath = menu.captures / "selected.m2ts";
    const auto closeFile = [](FILE *file) { std::fclose(file); };
    std::unique_ptr<FILE, decltype(closeFile)> stream(std::fopen(streamPath.c_str(), "wb"), closeFile);
    if (!stream) return 1;
    bool sentRight = false;
    bool sentEnter = false;
    unsigned playlist = UINT32_MAX;
    unsigned blocks = 0;
    const auto deadline = std::chrono::steady_clock::now() + std::chrono::seconds(30);
    while (std::chrono::steady_clock::now() < deadline && blocks < 40) {
        BD_EVENT event{};
        unsigned char buffer[6144];
        const int length = bd_read_ext(disc.get(), buffer, sizeof buffer, &event);
        if (event.event == BD_EVENT_PLAYLIST) {
            playlist = event.param;
            std::printf("PLAYLIST %u\n", playlist);
        }
        if (length < 0 || event.event == BD_EVENT_ERROR || event.event == BD_EVENT_ENCRYPTED) return 1;
        if (playlist == 2 && length > 0) {
            if (std::fwrite(buffer, 1, static_cast<size_t>(length), stream.get()) != static_cast<size_t>(length)) return 1;
            ++blocks;
        }
        bool initial;
        bool changed;
        {
            std::lock_guard<std::mutex> guard(menu.mutex);
            if (menu.failed) return 1;
            initial = menu.initial;
            changed = menu.changed;
        }
        if (initial && !sentRight) {
            bd_user_input(disc.get(), -1, BD_VK_RIGHT);
            sentRight = true;
        }
        if (changed && !sentEnter) {
            bd_user_input(disc.get(), -1, BD_VK_ENTER);
            sentEnter = true;
        }
        std::this_thread::sleep_for(std::chrono::milliseconds(2));
    }
    const bool success = sentEnter && playlist == 2 && blocks == 40 && std::fflush(stream.get()) == 0;
    std::printf("%s authored selection changed and selected playlist 2; %u transport blocks\n",
                success ? "PASS" : "FAIL", blocks);
    return success ? 0 : 1;
}
