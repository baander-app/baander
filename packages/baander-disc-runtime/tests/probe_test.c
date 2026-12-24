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
    ntsc = (dvd_time_t){.hour = 0x01, .minute = 0x02, .second = 0x03, .frame_u = 0xe9};
    assert(dvd_time(&ntsc, &ticks));
    assert(ticks == (UINT64_C(3723) * 30 + 29) * 3003);
    dvd_time_t ntsc_second = {.second = 0x01, .frame_u = 0xc0};
    assert(dvd_time(&ntsc_second, &ticks));
    assert(ticks == CLOCK_RATE + 90);
    dvd_time_t invalid = {.frame_u = 0x65};
    assert(!dvd_time(&invalid, &ticks));
    invalid = (dvd_time_t){.minute = 0x6a};
    assert(!dvd_time(&invalid, &ticks));
}

static void dvd_search_time_counts_as_libdvdnav_does(void)
{
    dvd_time_t ntsc = {.hour = 0x01, .minute = 0x02, .second = 0x03, .frame_u = 0xe9};
    assert(dvd_search_time(&ntsc) == UINT64_C(3723) * CLOCK_RATE + 29 * 3000);
    dvd_time_t pal = {.second = 0x59, .frame_u = 0x64};
    assert(dvd_search_time(&pal) == UINT64_C(59) * CLOCK_RATE + 24 * 3600);
    assert(dvd_cell_is_padding(&(dvd_time_t){.frame_u = 0xe9}));
    assert(!dvd_cell_is_padding(&pal));
}

static void dvd_search_offset_lands_on_the_block(void)
{
    uint64_t offset = 0;
    const uint64_t sectors = 62398, length = 168 * CLOCK_RATE + 5 * 3000;
    for (uint64_t block = 0; block < sectors; block += 997) {
        assert(dvd_search_offset(block, sectors, length, &offset));
        assert(offset * sectors / length == block);
        assert(!offset || (offset - 1) * sectors / length < block);
    }
    assert(dvd_search_offset(0, sectors, length, &offset) && offset == 0);
    assert(!dvd_search_offset(sectors, sectors, length, &offset));
    assert(!dvd_search_offset(3, 10, 5, &offset));
}

static void pts_delta_crosses_the_wrap(void)
{
    assert(pts_delta(7507, 0) == 7507);
    assert(pts_delta(100, PTS_MODULO - 200) == 300);
    assert(pts_delta(PTS_MODULO - 200, 100) == -300);
}

static void pack_video_pts_reads_the_first_video_picture(void)
{
    unsigned char block[DVD_VIDEO_LB_LEN] = {0, 0, 1, 0xba, 0x44};
    unsigned char audio[] = {0, 0, 1, 0xbd, 0, 4, 0x81, 0x80, 0x05};
    unsigned char video[] = {0, 0, 1, 0xe0, 0, 8, 0x81, 0x80, 0x05, 0x21, 0x00, 0x01, 0x3a, 0xa7};
    memcpy(block + 14, audio, sizeof(audio) - 3);
    block[14 + 5] = 3;
    memcpy(block + 14 + 9, video, sizeof(video));
    uint64_t pts = 0;
    assert(pack_video_pts(block, &pts));
    assert(pts == 7507);
    block[14 + 9 + 3] = 0xc0;
    assert(!pack_video_pts(block, &pts));
    assert(!is_nav_pack(block));
    unsigned char nav[DVD_VIDEO_LB_LEN] = {0, 0, 1, 0xba, 0x44};
    memcpy(nav + 38, (unsigned char[]){0, 0, 1, 0xbf, 0x03, 0xd4, 0x00}, 7);
    assert(is_nav_pack(nav));
}

static int continues(uint8_t b0, uint8_t b1, uint8_t b7, unsigned cell)
{
    vm_cmd_t command = {.bytes = {b0, b1, 0, 0, 0, 0, 0, b7}};
    return dvd_command_continues(&command, cell);
}

static void dvd_cell_commands_continue_only_to_the_next_cell(void)
{
    assert(continues(0x00, 0x00, 0x00, 1));
    assert(continues(0x00, 0x01, 0x05, 1));
    assert(continues(0x20, 0x07, 0x02, 1));
    assert(!continues(0x20, 0x07, 0x02, 2));
    assert(!continues(0x20, 0x07, 0x04, 2));
    assert(continues(0x20, 0x01, 0x02, 1));
    assert(continues(0x20, 0x01, 0x00, 1));
    assert(!continues(0x20, 0x01, 0x01, 1));
    assert(!continues(0x20, 0x01, 0x0d, 1));
    assert(!continues(0x30, 0x02, 0x00, 1));
    assert(continues(0x71, 0x00, 0x00, 1));
    assert(continues(0x71, 0x07, 0x0a, 9));
    assert(!continues(0x71, 0x04, 0x00, 1));
    assert(!continues(0x80, 0x00, 0x03, 1));
    assert(continues(0x80, 0x00, 0x00, 1));
}

/* A chain of `count` cells of ten blocks each, one program per cell, whose commands[i] runs after cell i + 1. */
static pgc_t chain_of(unsigned count, vm_cmd_t *commands, cell_playback_t *cells, pgc_command_tbl_t *table)
{
    static uint8_t program_map[] = {1, 2, 3, 4};
    for (unsigned i = 0; i < count; i++) {
        cells[i] = (cell_playback_t){.cell_cmd_nr = (uint8_t)(i + 1), .first_sector = 10 * i, .last_sector = 10 * i + 9};
    }
    *table = (pgc_command_tbl_t){.nr_of_cell = (uint16_t)count, .cell_cmds = commands};
    return (pgc_t){.nr_of_programs = (uint8_t)count, .nr_of_cells = (uint8_t)count, .program_map = program_map,
                   .cell_playback = cells, .command_tbl = table};
}

static void dvd_chain_is_interactive_when_it_loops_or_branches(void)
{
    const vm_cmd_t next = {.bytes = {0x20, 0x01, 0, 0, 0, 0, 0, 0x02}};
    const vm_cmd_t tail = {.bytes = {0x20, 0x01, 0, 0, 0, 0, 0, 0x0d}};
    const vm_cmd_t same_cell = {.bytes = {0x20, 0x07, 0, 0, 0, 0, 0, 0x03}};
    const vm_cmd_t second_program = {.bytes = {0x20, 0x06, 0, 0, 0, 0, 0, 0x02}};
    const vm_cmd_t fourth_program = {.bytes = {0x20, 0x06, 0, 0, 0, 0, 0, 0x04}};
    const vm_cmd_t top_of_chain = {.bytes = {0x71, 0x01, 0, 0, 0, 0, 0, 0x09}};
    const vm_cmd_t call_menu = {.bytes = {0x30, 0x08, 0, 0, 0, 0, 0, 0x03}};
    vm_cmd_t commands[4] = {next, next, next, tail};
    cell_playback_t cells[4];
    pgc_command_tbl_t table;
    pgc_t chain = chain_of(4, commands, cells, &table);

    /* The last cell hands on to what follows the chain. */
    assert(!dvd_chain_is_interactive(&chain));
    commands[3] = call_menu;
    assert(!dvd_chain_is_interactive(&chain));
    /* The last cell goes back into the chain. */
    commands[3] = second_program;
    assert(dvd_chain_is_interactive(&chain));
    commands[3] = top_of_chain;
    assert(dvd_chain_is_interactive(&chain));
    commands[3] = tail;
    /* A cell before the last loops on itself, or skips one. */
    commands[2] = same_cell;
    assert(dvd_chain_is_interactive(&chain));
    commands[2] = next;
    commands[1] = fourth_program;
    assert(dvd_chain_is_interactive(&chain));
    commands[1] = next;
    /* A still before the last cell passes by itself unless it waits for the viewer. */
    cells[1].still_time = 5;
    assert(!dvd_chain_is_interactive(&chain));
    cells[1].still_time = DVD_STILL_UNTIL_INPUT;
    assert(dvd_chain_is_interactive(&chain));
}

static void dvd_chain_stretch_ends_at_stills_and_links_elsewhere(void)
{
    const vm_cmd_t next = {.bytes = {0x20, 0x01, 0, 0, 0, 0, 0, 0x02}};
    const vm_cmd_t third_program = {.bytes = {0x20, 0x06, 0, 0, 0, 0, 0, 0x03}};
    vm_cmd_t commands[4] = {next, next, next, next};
    cell_playback_t cells[4];
    pgc_command_tbl_t table;
    pgc_t chain = chain_of(4, commands, cells, &table);

    assert(dvd_chain_longest_stretch(&chain) == 40);
    commands[2] = third_program;
    assert(dvd_chain_longest_stretch(&chain) == 30);
    cells[0].still_time = 1;
    assert(dvd_chain_longest_stretch(&chain) == 20);
}

static void dvd_title_linearity_follows_its_program_chains_and_cell_commands(void)
{
    uint8_t program_map[] = {1, 2};
    cell_playback_t cells[2] = {0};
    vm_cmd_t commands[1] = {{.bytes = {0x20, 0x01, 0, 0, 0, 0, 0, 0x01}}};
    pgc_command_tbl_t table = {.nr_of_cell = 1, .cell_cmds = commands};
    pgc_t chain = {.nr_of_programs = 2, .nr_of_cells = 2, .program_map = program_map, .cell_playback = cells,
                   .command_tbl = &table};
    pgci_srp_t pointers[] = {{.pgc = &chain}, {.pgc = &chain}};
    pgcit_t chains = {.nr_of_pgci_srp = 2, .pgci_srp = pointers};
    ifo_handle_t ifo = {.vts_pgcit = &chains};
    ptt_info_t entries[] = {{.pgcn = 1, .pgn = 1}, {.pgcn = 1, .pgn = 2}};
    ttu_t parts = {.nr_of_ptts = 2, .ptt = entries};
    title_info_t source = {0};

    assert(dvd_title_is_linear(&ifo, &source, &parts));
    cells[1].cell_cmd_nr = 1;
    assert(dvd_title_is_linear(&ifo, &source, &parts));
    cells[0].cell_cmd_nr = 1;
    assert(!dvd_title_is_linear(&ifo, &source, &parts));
    commands[0].bytes[7] = 0x02;
    assert(dvd_title_is_linear(&ifo, &source, &parts));
    entries[1].pgcn = 2;
    assert(!dvd_title_is_linear(&ifo, &source, &parts));
    entries[1] = (ptt_info_t){.pgcn = 1, .pgn = 1};
    assert(!dvd_title_is_linear(&ifo, &source, &parts));
    entries[1].pgn = 2;
    source.pb_ty.multi_or_random_pgc_title = 1;
    assert(!dvd_title_is_linear(&ifo, &source, &parts));
}

static void ep_map_times_drop_the_low_bits(void)
{
    /* 600 s at 90 kHz is 54,000,000 ticks; the map keeps PTS[32:19] in the coarse entry and PTS[19:9] in the fine one. */
    uint64_t pts = UINT64_C(54000000);
    CLPI_EP_COARSE coarse = {.pts_ep = (int)(pts >> 19)};
    CLPI_EP_FINE fine = {.pts_ep = (int)((pts >> 9) & 0x7ff)};
    assert(ep_time(&coarse, &fine) == pts - pts % EP_MAP_PRECISION);
    assert(pts - ep_time(&coarse, &fine) < EP_MAP_PRECISION);
}

static void bluray_playlists_on_one_clock_continue_the_title_timeline(void)
{
    BLURAY_CLIP_INFO clips[2] = {
        {.start_time = 0, .in_time = 600U * CLOCK_RATE, .out_time = 661U * CLOCK_RATE},
        {.start_time = 61U * CLOCK_RATE, .in_time = 661U * CLOCK_RATE, .out_time = 720U * CLOCK_RATE},
    };
    BLURAY_TITLE_INFO info = {.clip_count = 2, .clips = clips};
    assert(bluray_one_clock(&info));
    /* A clip muxed on its own restarts its clock. */
    clips[1].in_time = 600U * CLOCK_RATE;
    clips[1].out_time = 659U * CLOCK_RATE;
    assert(!bluray_one_clock(&info));
    clips[1] = (BLURAY_CLIP_INFO){.start_time = 61U * CLOCK_RATE, .in_time = 661U * CLOCK_RATE, .out_time = PTS_MODULO};
    assert(!bluray_one_clock(&info));
    info.clip_count = 0;
    assert(!bluray_one_clock(&info));
}

/* An EP map with a keyframe every `step` ticks from `first`, listed by `fine_count` fine entries. */
static CLPI_CPI ep_map(CLPI_EP_MAP_ENTRY *map, CLPI_EP_COARSE *coarse, CLPI_EP_FINE *fine, int fine_count, uint64_t first,
                       uint64_t step)
{
    for (int i = 0; i < fine_count; i++) {
        uint64_t pts = first + (uint64_t)i * step;
        coarse[i] = (CLPI_EP_COARSE){.ref_ep_fine_id = i, .pts_ep = (int)(pts >> 19)};
        fine[i] = (CLPI_EP_FINE){.pts_ep = (int)((pts >> 9) & 0x7ff)};
    }
    *map = (CLPI_EP_MAP_ENTRY){.num_ep_coarse = fine_count, .num_ep_fine = fine_count, .coarse = coarse, .fine = fine};
    return (CLPI_CPI){.num_stream_pid = 1, .entry = map};
}

static void bluray_keyframe_gap_spans_the_ep_maps_of_all_clips(void)
{
    /* A unit the EP map stores exactly, about 0.57 s. */
    const uint64_t unit = EP_MAP_PRECISION * 100U;
    CLPI_EP_MAP_ENTRY map;
    CLPI_EP_COARSE coarse[4];
    CLPI_EP_FINE fine[4];
    /* Keyframes at 1000, 1002, 1004 and 1006 units; the play item runs from 1000 to 1007. */
    CLPI_CPI cpi = ep_map(&map, coarse, fine, 4, 1000U * unit, 2U * unit);
    BLURAY_CLIP_INFO clip = {.start_time = 0, .in_time = 1000U * unit, .out_time = 1007U * unit};
    uint64_t previous = 0, widest = 0;
    int listed = 0;
    assert(bluray_clip_keyframes(&cpi, &clip, &previous, &listed, &widest));
    assert(listed && previous == 6U * unit && widest == 2U * unit + EP_MAP_PRECISION);

    /* A second clip continues the title at 7 units with keyframes 1007.5 and 1011.5 on the same clock. */
    cpi = ep_map(&map, coarse, fine, 2, 1007U * unit + unit / 2, 4U * unit);
    clip = (BLURAY_CLIP_INFO){.start_time = 7U * unit, .in_time = 1007U * unit, .out_time = 1015U * unit};
    assert(bluray_clip_keyframes(&cpi, &clip, &previous, &listed, &widest));
    assert(previous == 11U * unit + unit / 2 && widest == 4U * unit + EP_MAP_PRECISION);

    /* A keyframe less than the map's precision before the in time starts the title. */
    cpi = ep_map(&map, coarse, fine, 4, 1000U * unit, 2U * unit);
    clip = (BLURAY_CLIP_INFO){.start_time = 0, .in_time = 1000U * unit + EP_MAP_PRECISION - 1, .out_time = 1007U * unit};
    listed = 0;
    widest = 0;
    assert(bluray_clip_keyframes(&cpi, &clip, &previous, &listed, &widest));
    assert(previous == 6U * unit - (EP_MAP_PRECISION - 1) && widest == 2U * unit + EP_MAP_PRECISION);

    /* A play item that starts between keyframes does not start the title on one. */
    clip.in_time = 1001U * unit;
    listed = 0;
    assert(!bluray_clip_keyframes(&cpi, &clip, &previous, &listed, &widest));

    /* A fine entry index past the table is refused rather than read. */
    clip.in_time = 1000U * unit;
    coarse[1].ref_ep_fine_id = 9;
    listed = 0;
    assert(!bluray_clip_keyframes(&cpi, &clip, &previous, &listed, &widest));
}

int main(void)
{
    ep_map_times_drop_the_low_bits();
    bluray_playlists_on_one_clock_continue_the_title_timeline();
    bluray_keyframe_gap_spans_the_ep_maps_of_all_clips();
    dvd_cell_commands_continue_only_to_the_next_cell();
    dvd_chain_is_interactive_when_it_loops_or_branches();
    dvd_chain_stretch_ends_at_stills_and_links_elsewhere();
    dvd_title_linearity_follows_its_program_chains_and_cell_commands();
    dvd_chapters_include_every_program_cell();
    dvd_frame_time_uses_the_authored_rate();
    dvd_search_time_counts_as_libdvdnav_does();
    dvd_search_offset_lands_on_the_block();
    pts_delta_crosses_the_wrap();
    pack_video_pts_reads_the_first_video_picture();
    puts("Disc metadata arithmetic checks passed");
    return 0;
}
