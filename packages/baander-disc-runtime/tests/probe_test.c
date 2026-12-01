#define main disc_probe_main
#include "../src/probe.c"
#undef main

#include <assert.h>

static void dvd_chapters_include_every_program_cell(void)
{
    uint8_t program_map[] = {1, 2, 4};
    cell_playback_t cells[5] = {0};
    for (unsigned i = 0; i < 5; i++) {
        cells[i].playback_time.second = 1;
    }
    pgc_t chain = {.nr_of_programs = 3, .nr_of_cells = 5,
                   .program_map = program_map, .cell_playback = cells};
    pgci_srp_t pointer = {.pgc = &chain};
    pgcit_t table = {.nr_of_pgci_srp = 1, .pgci_srp = &pointer};
    ifo_handle_t ifo = {.vts_pgcit = &table};
    ptt_info_t entries[] = {{.pgcn = 1, .pgn = 1}, {.pgcn = 1, .pgn = 3}};
    ttu_t parts = {.nr_of_ptts = 2, .ptt = entries};
    Chapter first = {.start = 0};
    assert(dvd_chapter(&ifo, &parts, 0, &first));
    assert(first.end == 3 * CLOCK_RATE);
    Chapter last = {.start = first.end};
    assert(dvd_chapter(&ifo, &parts, 1, &last));
    assert(last.end == 5 * CLOCK_RATE);

    cells[3].block_type = BLOCK_TYPE_ANGLE_BLOCK;
    cells[3].block_mode = BLOCK_MODE_FIRST_CELL;
    cells[4].block_type = BLOCK_TYPE_ANGLE_BLOCK;
    cells[4].block_mode = BLOCK_MODE_LAST_CELL;
    assert(dvd_chapter(&ifo, &parts, 1, &last));
    assert(last.end == 4 * CLOCK_RATE);

    entries[1].pgn = 4;
    assert(!dvd_chapter(&ifo, &parts, 0, &first));
}

static void dvd_frame_time_uses_the_authored_rate(void)
{
    uint64_t ticks = 0;
    dvd_time_t pal = {.hour = 0x01, .minute = 0x02, .second = 0x03, .frame_u = 0x64};
    assert(dvd_time(&pal, &ticks));
    assert(ticks == UINT64_C(3723) * CLOCK_RATE + 24 * 3600);
    dvd_time_t ntsc = {.frame_u = 0xe9};
    assert(dvd_time(&ntsc, &ticks));
    assert(ticks == 29 * 3003);
    dvd_time_t invalid = {.frame_u = 0x65};
    assert(!dvd_time(&invalid, &ticks));
    invalid = (dvd_time_t){.minute = 0x6a};
    assert(!dvd_time(&invalid, &ticks));
}

int main(void)
{
    dvd_chapters_include_every_program_cell();
    dvd_frame_time_uses_the_authored_rate();
    puts("Disc metadata arithmetic checks passed");
    return 0;
}
