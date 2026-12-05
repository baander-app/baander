/*
 * Hostile-input driver for the libbluray rebuild check.
 *
 * Two modes:
 *
 *   driver disc <bdmv-tree>
 *       Walks a Blu-ray backup the way the metadata reader, FFmpeg and the
 *       menu runtime do: bd_open, bd_get_disc_info, bd_get_titles, then for
 *       every title bd_get_title_info, bd_select_playlist, bd_seek and
 *       bd_read.
 *
 *   driver graphics <stream-file>
 *       Feeds 6144-byte aligned transport-stream units to the graphics
 *       controller one per call, the way the menu runtime's player thread
 *       does, then starts the menu so page effects are rendered.
 *
 * The graphics mode calls the controller's internal entry points. They are
 * hidden symbols, not exported from the shared library, so the driver is
 * linked against the library's own compiled objects.
 */

#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>

#include "libbluray/bluray.h"

#include "libbluray/register.h"
#include "libbluray/decoders/graphics_controller.h"
#include "libbluray/decoders/overlay.h"

#define IG_PID     0x1400
#define UNIT_SIZE  (32u * 192u)

static int run_disc(const char *root)
{
    unsigned char buf[UNIT_SIZE];
    BLURAY *bd;
    const BLURAY_DISC_INFO *info;
    uint32_t titles;
    uint32_t i;

    bd = bd_open(root, NULL);
    if (!bd) {
        fprintf(stderr, "bd_open(%s) failed\n", root);
        return 1;
    }

    info = bd_get_disc_info(bd);
    if (!info) {
        fprintf(stderr, "bd_get_disc_info failed\n");
        bd_close(bd);
        return 1;
    }

    titles = bd_get_titles(bd, TITLES_ALL, 0);
    printf("titles: %u\n", titles);

    for (i = 0; i < titles; i++) {
        BLURAY_TITLE_INFO *ti = bd_get_title_info(bd, i, 0);
        if (ti) {
            printf("title %u: playlist %u, %u clips, %u marks\n",
                   i, ti->playlist, ti->clip_count, ti->mark_count);
            bd_free_title_info(ti);
        }
    }

    /*
     * Playlist selection, then seek and read, per playlist. Seek and read
     * run only after the playlist opened, the way a player does: a failed
     * open has nothing to seek in, and the entry-point lookup by packet
     * behind a successful open is not part of what these inputs test.
     */
    for (i = 0; i < titles; i++) {
        BLURAY_TITLE_INFO *ti = bd_get_title_info(bd, i, 0);
        uint32_t playlist = ti ? ti->playlist : i;
        if (ti) {
            bd_free_title_info(ti);
        }
        if (!bd_select_playlist(bd, playlist)) {
            printf("playlist %u: not opened\n", playlist);
            continue;
        }
        printf("playlist %u: opened, seek %lld, read %d\n",
               playlist,
               (long long)bd_seek(bd, 0),
               bd_read(bd, buf, sizeof(buf)));
    }

    bd_close(bd);
    return 0;
}

static void overlay_proc(void *handle, const struct bd_overlay_s *const ov)
{
    (void)handle;
    (void)ov;
}

static int run_graphics(const char *path)
{
    FILE *f;
    BD_REGISTERS *regs;
    GRAPHICS_CONTROLLER *gc;
    GC_NAV_CMDS cmds;
    uint8_t unit[UNIT_SIZE];

    f = fopen(path, "rb");
    if (!f) {
        perror(path);
        return 1;
    }

    regs = bd_registers_init();
    gc = gc_init(regs, NULL, overlay_proc);
    if (!gc) {
        fprintf(stderr, "gc_init failed\n");
        fclose(f);
        return 1;
    }

    while (fread(unit, 1, sizeof(unit), f) == sizeof(unit)) {
        gc_decode_ts(gc, IG_PID, unit, 1, -1);
    }

    memset(&cmds, 0, sizeof(cmds));
    gc_run(gc, GC_CTRL_INIT_MENU, 0, &cmds);
    memset(&cmds, 0, sizeof(cmds));
    gc_run(gc, GC_CTRL_NOP, 0, &cmds);
    gc_run(gc, GC_CTRL_RESET, 0, NULL);

    gc_free(&gc);
    bd_registers_free(regs);
    fclose(f);
    return 0;
}

int main(int argc, char **argv)
{
    if (argc != 3) {
        fprintf(stderr, "usage: %s disc <bdmv-tree>\n"
                        "       %s graphics <stream-file>\n",
                argv[0], argv[0]);
        return 1;
    }
    if (!strcmp(argv[1], "disc")) {
        return run_disc(argv[2]);
    }
    if (!strcmp(argv[1], "graphics")) {
        return run_graphics(argv[2]);
    }
    fprintf(stderr, "unknown mode %s\n", argv[1]);
    return 1;
}
