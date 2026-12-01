#include <libbluray/bluray.h>
#include <libbluray/keys.h>
#include <libbluray/overlay.h>

#include <inttypes.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#define READ_BUDGET 3000
#define MAX_PIXELS (3840U * 2160U)

typedef struct {
    unsigned width, height;
    unsigned char *pixels;
    BD_PG_PALETTE_ENTRY palette[256];
} Plane;

typedef struct {
    Plane planes[3];
    const char *captures;
    FILE *selected;
    unsigned selected_blocks;
    int capture_selected;
    unsigned draws, flushes, visible_pixels, playlist_stops, title_events, playlist_events;
    uint64_t hash, bytes;
    uint32_t playlist, title;
    int menu, popup_available, failed;
} Probe;

static int require(Probe *probe, int condition, const char *message)
{
    printf("%s %s\n", condition ? "PASS" : "FAIL", message);
    if (!condition) {
        probe->failed = 1;
    }
    return condition;
}

static unsigned char clamp(int value)
{
    return value < 0 ? 0 : value > 255 ? 255 : (unsigned char)value;
}

static void rgb_pixel(const Plane *plane, size_t index, unsigned char rgb[3])
{
    unsigned color = plane->pixels[index];
    BD_PG_PALETTE_ENTRY entry = plane->palette[color];
    int y = entry.Y - 16, cr = entry.Cr - 128, cb = entry.Cb - 128;

    /* BT.709 conversion; index 255 is transparent regardless of its palette. */
    rgb[0] = clamp((298 * y + 459 * cr + 128) >> 8);
    rgb[1] = clamp((298 * y - 55 * cb - 136 * cr + 128) >> 8);
    rgb[2] = clamp((298 * y + 541 * cb + 128) >> 8);
    if (color == 255 || entry.T == 0) {
        memset(rgb, 0, 3);
    }
}

static void flush_plane(Probe *probe, unsigned number)
{
    Plane *plane = &probe->planes[number];
    uint64_t hash = UINT64_C(14695981039346656037);
    unsigned visible = 0;
    FILE *capture = NULL;

    if (probe->captures) {
        char path[4096];
        int length = snprintf(path, sizeof path, "%s/overlay-%03u-plane%u.ppm",
                              probe->captures, probe->flushes, number);
        if (!require(probe, length > 0 && (size_t)length < sizeof path, "capture path fits")) {
            return;
        }
        capture = fopen(path, "wb");
        if (!require(probe, capture != NULL, "capture opens")) {
            return;
        }
        fprintf(capture, "P6\n%u %u\n255\n", plane->width, plane->height);
    }
    for (size_t i = 0; i < (size_t)plane->width * plane->height; i++) {
        unsigned char rgb[3];
        unsigned color = plane->pixels[i];
        rgb_pixel(plane, i, rgb);
        if (color != 255 && plane->palette[color].T) {
            visible++;
        }
        for (unsigned j = 0; j < 3; j++) {
            hash = (hash ^ rgb[j]) * UINT64_C(1099511628211);
        }
        if (capture && fwrite(rgb, 1, 3, capture) != 3) {
            probe->failed = 1;
        }
    }
    if (capture) {
        int write_failed = ferror(capture);
        int close_failed = fclose(capture);
        require(probe, !write_failed && !close_failed, "capture writes completely");
    }
    probe->flushes++;
    if (number == BD_OVERLAY_IG) {
        probe->visible_pixels = visible;
        probe->hash = hash;
    }
    printf("FLUSH plane=%u visible=%u hash=%016" PRIx64 "\n", number, visible, hash);
}

static int valid_rectangle(const Plane *plane, const BD_OVERLAY *overlay)
{
    return overlay->x <= plane->width && overlay->y <= plane->height
        && overlay->w <= plane->width - overlay->x
        && overlay->h <= plane->height - overlay->y;
}

static void draw_bitmap(Probe *probe, Plane *plane, const BD_OVERLAY *overlay)
{
    const BD_PG_RLE_ELEM *run = overlay->img;
    unsigned x = 0, y = 0;

    /* libbluray's decoded RLE uses a zero-length element to terminate each row. */
    while (y < overlay->h) {
        unsigned length = run->len, color = run->color;
        run++;
        if (!length) {
            if (x != overlay->w) {
                require(probe, 0, "bitmap row covers its declared width");
                return;
            }
            x = 0;
            y++;
            continue;
        }
        if (color > 255 || length > overlay->w - x) {
            require(probe, 0, "bitmap run fits palette and declared row width");
            return;
        }
        memset(plane->pixels + (size_t)(overlay->y + y) * plane->width + overlay->x + x,
               (int)color, length);
        x += length;
    }
    probe->draws++;
}

static void overlay_callback(void *handle, const BD_OVERLAY *overlay)
{
    Probe *probe = handle;
    if (!overlay || overlay->plane > 2 || probe->failed) {
        return;
    }
    Plane *plane = &probe->planes[overlay->plane];
    printf("OVERLAY command=%u plane=%u rectangle=%u,%u,%u,%u image=%d palette=%d\n",
           overlay->cmd, overlay->plane, overlay->x, overlay->y, overlay->w, overlay->h,
           overlay->img != NULL, overlay->palette != NULL);

    if (overlay->cmd == BD_OVERLAY_INIT) {
        size_t count = (size_t)overlay->w * overlay->h;
        if (!require(probe, count > 0 && count <= MAX_PIXELS, "overlay dimensions fit")) {
            return;
        }
        free(plane->pixels);
        plane->pixels = malloc(count);
        if (!require(probe, plane->pixels != NULL, "overlay allocation succeeds")) {
            return;
        }
        plane->width = overlay->w;
        plane->height = overlay->h;
        memset(plane->pixels, 255, count);
    }
    if (overlay->palette) {
        memcpy(plane->palette, overlay->palette, sizeof plane->palette);
    }
    if (overlay->cmd == BD_OVERLAY_CLOSE) {
        free(plane->pixels);
        plane->pixels = NULL;
        if (overlay->plane == BD_OVERLAY_IG) {
            probe->visible_pixels = 0;
        }
        return;
    }
    if (!plane->pixels) {
        require(probe, 0, "overlay command has an initialized plane");
        return;
    }
    switch (overlay->cmd) {
    case BD_OVERLAY_CLEAR:
        memset(plane->pixels, 255, (size_t)plane->width * plane->height);
        break;
    case BD_OVERLAY_DRAW:
        if (!require(probe, valid_rectangle(plane, overlay), "draw rectangle fits")) {
            break;
        }
        if (overlay->img) {
            draw_bitmap(probe, plane, overlay);
        }
        break;
    case BD_OVERLAY_WIPE:
        if (!require(probe, valid_rectangle(plane, overlay), "wipe rectangle fits")) {
            break;
        }
        for (unsigned y = overlay->y; y < overlay->y + overlay->h; y++) {
            memset(plane->pixels + (size_t)y * plane->width + overlay->x, 255, overlay->w);
        }
        break;
    case BD_OVERLAY_FLUSH:
        flush_plane(probe, overlay->plane);
        break;
    default:
        break;
    }
}

static int read_packet(BLURAY *disc, Probe *probe)
{
    unsigned char buffer[6144];
    BD_EVENT event = {0};
    int length = bd_read_ext(disc, buffer, sizeof buffer, &event);
    if (length < 0) {
        return require(probe, 0, "navigation read succeeds");
    }
    probe->bytes += (unsigned)length;
    if (event.event) {
        printf("EVENT type=%u parameter=%u bytes=%d\n", event.event, event.param, length);
    }
    switch (event.event) {
    case BD_EVENT_TITLE: probe->title = event.param; probe->title_events++; break;
    case BD_EVENT_PLAYLIST: probe->playlist = event.param; probe->playlist_events++; break;
    case BD_EVENT_PLAYLIST_STOP: probe->playlist_stops++; break;
    case BD_EVENT_MENU: probe->menu = (int)event.param; break;
    case BD_EVENT_POPUP: probe->popup_available = (int)event.param; break;
    case BD_EVENT_ERROR:
    case BD_EVENT_ENCRYPTED:
        return require(probe, 0, "navigation has no error or encryption event");
    default: break;
    }
    if (length > 0 && probe->capture_selected && probe->captures && probe->playlist == 2
        && probe->selected_blocks < 40) {
        if (!probe->selected) {
            char path[4096];
            int size = snprintf(path, sizeof path, "%s/selected.m2ts", probe->captures);
            if (!require(probe, size > 0 && (size_t)size < sizeof path, "selected stream path fits")) {
                return 0;
            }
            probe->selected = fopen(path, "wb");
            if (!require(probe, probe->selected != NULL, "selected stream capture opens")) {
                return 0;
            }
        }
        if (!require(probe, fwrite(buffer, 1, (size_t)length, probe->selected) == (size_t)length,
                     "selected stream capture writes")) {
            return 0;
        }
        probe->selected_blocks++;
    }
    return !probe->failed;
}

static void drain_events(BLURAY *disc, Probe *probe)
{
    for (unsigned i = 0; i < 30 && !probe->failed; i++) {
        read_packet(disc, probe);
    }
}

static int press(BLURAY *disc, Probe *probe, uint32_t key)
{
    int result = bd_user_input(disc, -1, key);
    printf("INPUT key=%u result=%d\n", key, result);
    return require(probe, result > 0, "input changes selection or executes a command");
}

static void qualify_hdmv(BLURAY *disc, Probe *probe)
{
    for (unsigned i = 0; i < READ_BUDGET && !probe->failed && !probe->visible_pixels; i++) {
        read_packet(disc, probe);
    }
    if (!require(probe, probe->visible_pixels > 0 && probe->draws > 0 && probe->flushes > 0,
                 "first-play emits visible menu bitmap and flush")) {
        return;
    }
    require(probe, probe->playlist == 0 && probe->menu == 1, "first-play opens menu playlist 0");
    uint64_t initial = probe->hash;
    press(disc, probe, BD_VK_DOWN);
    require(probe, probe->hash != initial, "Down changes rendered selection");
    press(disc, probe, BD_VK_UP);
    require(probe, probe->hash == initial, "Up restores rendered selection");
    press(disc, probe, BD_VK_DOWN);
    press(disc, probe, BD_VK_ENTER);
    drain_events(disc, probe);
    require(probe, probe->title == 2 && probe->playlist == 2 && probe->menu == 0,
            "authored button starts title 2 and playlist 2");
    if (probe->captures) {
        for (unsigned i = 0; i < READ_BUDGET && !probe->failed && probe->selected_blocks < 40; i++) {
            read_packet(disc, probe);
        }
        require(probe, probe->selected_blocks == 40, "selected playlist yields 40 captured transport blocks");
    }
    require(probe, bd_menu_call(disc, -1) == 1, "top menu call succeeds");
    for (unsigned i = 0; i < READ_BUDGET && !probe->failed; i++) {
        read_packet(disc, probe);
        if (probe->title == 0 && probe->playlist == 0 && probe->menu == 1 && probe->visible_pixels) {
            break;
        }
    }
    require(probe, probe->title == 0 && probe->playlist == 0 && probe->menu == 1
            && probe->visible_pixels && probe->hash == initial, "top menu restores original graphics");
}

static void qualify_popup(BLURAY *disc, Probe *probe)
{
    for (unsigned i = 0; i < READ_BUDGET && !probe->failed && !probe->popup_available; i++) {
        read_packet(disc, probe);
    }
    if (!require(probe, probe->popup_available && probe->playlist == 5 && probe->bytes > 0,
                 "first-play reads feature playlist 5 with pop-up available")) {
        return;
    }
    unsigned stops = probe->playlist_stops;
    unsigned titles = probe->title_events, playlists = probe->playlist_events;
    uint32_t title = probe->title;
    press(disc, probe, BD_VK_POPUP);
    drain_events(disc, probe);
    require(probe, probe->menu == 1 && probe->draws > 0 && probe->flushes > 0
            && probe->visible_pixels > 0, "POPUP displays authored bitmap and flush");
    uint64_t initial = probe->hash;
    press(disc, probe, BD_VK_RIGHT);
    require(probe, probe->hash != initial, "Right changes pop-up selection");
    press(disc, probe, BD_VK_ENTER);
    drain_events(disc, probe);
    require(probe, probe->visible_pixels > 0 && probe->hash != initial,
            "authored chapter picker displays graphics");
    uint32_t chapter = bd_get_current_chapter(disc);
    uint64_t picker = probe->hash;
    press(disc, probe, BD_VK_RIGHT);
    require(probe, probe->hash != picker, "Right changes chapter selection");
    press(disc, probe, BD_VK_ENTER);
    drain_events(disc, probe);
    require(probe, chapter == 0 && bd_get_current_chapter(disc) == 1 && probe->menu == 0,
            "chapter command selects second chapter and closes pop-up");
    press(disc, probe, BD_VK_POPUP);
    drain_events(disc, probe);
    require(probe, probe->menu == 1 && probe->hash == initial && probe->visible_pixels,
            "POPUP restores initial graphics during feature");
    press(disc, probe, BD_VK_POPUP);
    drain_events(disc, probe);
    require(probe, probe->menu == 0, "POPUP hides menu");
    uint64_t time = bd_tell_time(disc), bytes = probe->bytes;
    for (unsigned i = 0; i < READ_BUDGET && !probe->failed && bd_tell_time(disc) <= time; i++) {
        read_packet(disc, probe);
    }
    printf("CONTINUED ticks_before=%" PRIu64 " ticks_after=%" PRIu64 "\n", time, bd_tell_time(disc));
    require(probe, bd_tell_time(disc) > time && probe->bytes > bytes,
            "feature packets and logical playback time advance after pop-up closes");
    require(probe, probe->playlist == 5 && probe->title == title && probe->playlist_stops == stops
            && probe->title_events == titles && probe->playlist_events == playlists,
            "pop-up chapter command retains feature title and playlist without stop");
}

int main(int argc, char **argv)
{
    if (argc < 3 || argc > 4 || (strcmp(argv[1], "hdmv") && strcmp(argv[1], "popup"))) {
        fprintf(stderr, "Usage: %s hdmv|popup FIXTURE_PATH [CAPTURE_DIRECTORY]\n", argv[0]);
        return 2;
    }
    setbuf(stdout, NULL);
    Probe probe = {.captures = argc == 4 ? argv[3] : NULL, .playlist = UINT32_MAX,
                   .title = UINT32_MAX, .menu = -1, .capture_selected = !strcmp(argv[1], "hdmv")};
    int major, minor, micro;
    bd_get_version(&major, &minor, &micro);
    printf("LIBBLURAY %d.%d.%d mode=%s source=%s\n", major, minor, micro, argv[1], argv[2]);
    BLURAY *disc = bd_open(argv[2], NULL);
    if (!require(&probe, disc != NULL, "fixture opens")) {
        return 1;
    }
    const BLURAY_DISC_INFO *info = bd_get_disc_info(disc);
    if (require(&probe, info && info->bluray_detected && info->first_play_supported
                && info->num_hdmv_titles > 0, "fixture supports HDMV first-play")) {
        bd_register_overlay_proc(disc, &probe, overlay_callback);
        if (require(&probe, bd_play(disc) == 1, "logical playback starts")) {
            if (!strcmp(argv[1], "hdmv")) {
                qualify_hdmv(disc, &probe);
            } else {
                qualify_popup(disc, &probe);
            }
        }
    }
    if (probe.selected) {
        require(&probe, fclose(probe.selected) == 0, "selected stream capture closes");
    }
    bd_close(disc);
    for (unsigned i = 0; i < 3; i++) {
        free(probe.planes[i].pixels);
    }
    printf("RESULT %s\n", probe.failed ? "FAIL" : "PASS");
    return probe.failed ? 1 : 0;
}
