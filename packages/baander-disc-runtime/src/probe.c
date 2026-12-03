#define _GNU_SOURCE

#include <dvdread/dvd_reader.h>
#include <dvdread/ifo_read.h>
#include <dvdread/nav_read.h>
#include <libbluray/bluray.h>
#include <libbluray/clpi_data.h>

#include <inttypes.h>
#include <stdarg.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <unistd.h>

#include "confinement.h"

#define MAX_TITLES 100000U
#define MAX_CHAPTERS 65535U
#define MAX_ENTRY_POINTS 65535U
#define CLOCK_RATE 90000U
/* Nominal time between entry points inside one cell. */
#define ENTRY_POINT_STEP (30U * CLOCK_RATE)
/* Blocks after a NAV pack searched for the VOBU's first video picture. */
#define VOBU_SCAN_BLOCKS 8U
#define PTS_MODULO (UINT64_C(1) << 33)
/* Nominal time between the Blu-ray entry points the reader lists. */
#define BLURAY_ENTRY_STEP (5U * CLOCK_RATE)
/* Blu-ray entry points listed for one disc in all; the longest playlists are listed first, and a
 * playlist that does not fit gets none. It keeps the JSON well inside the caller's output bound. A
 * build can lower it to exercise the budget on a small disc. */
#ifndef MAX_DISC_ENTRY_POINTS
#define MAX_DISC_ENTRY_POINTS 10000U
#endif
/* An EP map stores a presentation time without its low 9 bits. */
#define EP_MAP_PRECISION 512U

typedef struct {
    uint64_t start;
    uint64_t end;
} Chapter;

/* Where playback can enter a title, and where the keyframe it reads there plays in the title. The
 * address is a DVD time search in clock ticks, or a byte offset into a Blu-ray playlist's stream. */
typedef struct {
    uint64_t address;
    uint64_t start;
} EntryPoint;

typedef struct {
    uint32_t number;
    uint32_t index;
    uint64_t duration;
    uint32_t chapter_count;
    Chapter *chapters;
    uint32_t entry_count;
    EntryPoint *entries;
    /* The longest stretch of a Blu-ray title between keyframes its EP map lists, or 0 when unknown. */
    uint64_t keyframe_gap;
    int linear;
} Title;

typedef struct {
    const char *format;
    uint32_t title_count;
    Title *titles;
} Disc;

static int fail(const char *message)
{
    fprintf(stderr, "Disc metadata probe failed: %s\n", message);
    return 0;
}

static void clear_disc(Disc *disc)
{
    for (uint32_t i = 0; i < disc->title_count; i++) {
        free(disc->titles[i].chapters);
        free(disc->titles[i].entries);
    }
    free(disc->titles);
}

static int allocate_titles(Disc *disc, uint32_t count)
{
    if (count > MAX_TITLES) {
        return fail("title count exceeds the format limit");
    }
    disc->titles = calloc(count ? count : 1, sizeof(*disc->titles));
    if (!disc->titles) {
        return fail("cannot allocate titles");
    }
    disc->title_count = count;
    return 1;
}

static int allocate_chapters(Title *title, uint32_t count)
{
    if (count > MAX_CHAPTERS) {
        return fail("chapter count exceeds the format limit");
    }
    title->chapters = calloc(count ? count : 1, sizeof(*title->chapters));
    if (!title->chapters) {
        return fail("cannot allocate chapters");
    }
    title->chapter_count = count;
    return 1;
}

static int bcd(uint8_t value, unsigned limit, unsigned *decoded)
{
    if ((value & 15) > 9 || (value >> 4) > 9) {
        return 0;
    }
    *decoded = (value >> 4) * 10U + (value & 15);
    return *decoded <= limit;
}

static int dvd_time(const dvd_time_t *time, uint64_t *ticks)
{
    unsigned hours, minutes, seconds, frames;
    unsigned rate = time->frame_u & 0xc0;
    if (!bcd(time->hour, 99, &hours) || !bcd(time->minute, 59, &minutes)
        || !bcd(time->second, 59, &seconds) || !bcd(time->frame_u & 0x3f, 29, &frames)
        || (frames && rate != 0x40 && rate != 0xc0) || (rate == 0x40 && frames >= 25)) {
        return fail("DVD cell has an invalid playback time");
    }
    uint64_t whole = (uint64_t)hours * 3600 + minutes * 60U + seconds;
    /* An NTSC time code counts 30 frames to the second, and each frame lasts 1001/30000 s. */
    *ticks = rate == 0xc0 ? (whole * 30U + frames) * 3003U : whole * CLOCK_RATE + frames * 3600U;
    return 1;
}

/* The cell length libdvdnav's time search counts, digit for digit as dvdnav_convert_time() reads
 * the time code: whole seconds at the clock rate and frames at 3000 ticks under a 30 fps time
 * code, 3600 otherwise. */
static uint64_t dvd_search_time(const dvd_time_t *time)
{
    uint64_t seconds = ((time->hour >> 4) * 10U + (time->hour & 15U)) * 3600U
        + ((time->minute >> 4) * 10U + (time->minute & 15U)) * 60U + (time->second >> 4) * 10U + (time->second & 15U);
    uint64_t frames = ((time->frame_u & 0x30U) >> 4) * 10U + (time->frame_u & 15U);
    return seconds * CLOCK_RATE + frames * ((time->frame_u & 0x80) ? 3000U : 3600U);
}

/* FFmpeg's DVD demuxer skips a cell shorter than a whole second as padding when it starts reading. */
static int dvd_cell_is_padding(const dvd_time_t *time)
{
    return !time->hour && !time->minute && !time->second;
}

/* The offset into a cell that a time search names so that libdvdnav's interpolation, which floors
 * offset * sectors / length, picks exactly `sector` blocks into the cell. The smallest such offset
 * exists while the cell has no more blocks than ticks. */
static int dvd_search_offset(uint64_t sector, uint64_t sectors, uint64_t length, uint64_t *offset)
{
    if (!sectors || !length || sector >= sectors) {
        return 0;
    }
    *offset = (sector * length + sectors - 1) / sectors;
    return *offset * sectors / length == sector;
}

/* The difference of two 33-bit presentation timestamps across a wrap. */
static int64_t pts_delta(uint64_t later, uint64_t earlier)
{
    uint64_t delta = (later - earlier) & (PTS_MODULO - 1);
    return delta >= PTS_MODULO / 2 ? (int64_t)delta - (int64_t)PTS_MODULO : (int64_t)delta;
}

/* The PTS of the first video picture that starts in a program stream pack. */
static int pack_video_pts(const unsigned char *block, uint64_t *pts)
{
    if (block[0] || block[1] || block[2] != 1 || block[3] != 0xba || (block[4] & 0xc0) != 0x40) {
        return 0;
    }
    size_t at = 14U + (block[13] & 7U);
    while (at + 14 <= DVD_VIDEO_LB_LEN && !block[at] && !block[at + 1] && block[at + 2] == 1) {
        unsigned id = block[at + 3];
        size_t length = ((size_t)block[at + 4] << 8) | block[at + 5];
        if (id == 0xe0 && (block[at + 7] & 0x80)) {
            const unsigned char *field = block + at + 9;
            *pts = ((uint64_t)(field[0] & 0x0e) << 29) | ((uint64_t)field[1] << 22)
                | ((uint64_t)(field[2] & 0xfe) << 14) | ((uint64_t)field[3] << 7) | (field[4] >> 1);
            return 1;
        }
        at += 6 + length;
    }
    return 0;
}

/* A VOBU's start presentation time from its NAV pack, and the PTS of its first video picture, the
 * keyframe FFmpeg's DVD demuxer starts on after a time search. */
/* A NAV pack: a pack whose PCI packet sits after the system header. */
static int is_nav_pack(const unsigned char *block)
{
    return !block[0] && !block[1] && block[2] == 1 && block[3] == 0xba
        && !block[38] && !block[39] && block[40] == 1 && block[41] == 0xbf && !block[44];
}

static int vobu_times(dvd_file_t *file, uint32_t sector, uint32_t *vobu_start, uint64_t *keyframe)
{
    unsigned char block[DVD_VIDEO_LB_LEN];
    if (DVDReadBlocks(file, (int)sector, 1, block) != 1 || !is_nav_pack(block)) {
        return 0;
    }
    pci_t pci;
    navRead_PCI(&pci, block + 45);
    *vobu_start = pci.pci_gi.vobu_s_ptm;
    for (uint32_t i = 1; i <= VOBU_SCAN_BLOCKS; i++) {
        /* A VOBU without video ends at the next NAV pack. */
        if (DVDReadBlocks(file, (int)(sector + i), 1, block) != 1 || is_nav_pack(block)) {
            return 0;
        }
        if (pack_video_pts(block, keyframe)) {
            return 1;
        }
    }
    return 0;
}

/* The last VOBU that starts at or before a block, as the address map lists it. */
static uint32_t vobu_at(const vobu_admap_t *map, uint32_t entries, uint32_t block)
{
    uint32_t low = 0, high = entries;
    while (low < high) {
        uint32_t middle = low + (high - low) / 2;
        if (map->vobu_start_sectors[middle] <= block) {
            low = middle + 1;
        } else {
            high = middle;
        }
    }
    return low ? map->vobu_start_sectors[low - 1] : 0;
}

static int append_entry(Title *title, uint64_t address, uint64_t start)
{
    if (title->entry_count) {
        const EntryPoint *last = &title->entries[title->entry_count - 1];
        if (address <= last->address || start <= last->start) {
            return 1;
        }
    }
    if (title->entry_count == MAX_ENTRY_POINTS) {
        return 0;
    }
    if (!(title->entry_count & (title->entry_count - 1))) {
        size_t capacity = title->entry_count ? (size_t)title->entry_count * 2 : 16;
        EntryPoint *grown = realloc(title->entries, capacity * sizeof(*grown));
        if (!grown) {
            return 0;
        }
        title->entries = grown;
    }
    title->entries[title->entry_count++] = (EntryPoint){.address = address, .start = start};
    return 1;
}

/*
 * The points a DVD time search reaches exactly, in the program chain the title starts in: each cell
 * start and a VOBU about every ENTRY_POINT_STEP inside a cell. libdvdnav finds the cell by summing
 * cell lengths, interpolates a block from the cell's block range, and lands on the VOBU at or before
 * that block; FFmpeg stamps the first keyframe it then reads with the requested time. A search time
 * whose interpolation hits a VOBU's first block lands there, and that VOBU's keyframe PTS places it
 * on the title timeline. A title with angles, one that forbids time play, or one whose chapters
 * leave and re-enter that program chain gets no entry points; playback then enters at chapters.
 */
static void dvd_entry_points(dvd_reader_t *reader, const ifo_handle_t *ifo, const title_info_t *source,
                             const ttu_t *parts, Title *title)
{
    if (!parts->nr_of_ptts || source->nr_of_angles > 1 || source->pb_ty.title_or_time_play
        || !ifo->vts_vobu_admap || !ifo->vts_vobu_admap->vobu_start_sectors) {
        return;
    }
    uint16_t pgcn = parts->ptt[0].pgcn;
    const pgc_t *pgc = ifo->vts_pgcit->pgci_srp[pgcn - 1].pgc;
    if (pgc->prohibited_ops.title_or_time_play) {
        return;
    }
    int left = 0;
    for (uint32_t i = 1; i < parts->nr_of_ptts; i++) {
        if (parts->ptt[i].pgcn != pgcn) {
            left = 1;
        } else if (left || parts->ptt[i].pgn <= parts->ptt[i - 1].pgn) {
            return;
        }
    }
    const vobu_admap_t *map = ifo->vts_vobu_admap;
    uint32_t vobus = (map->last_byte + 1U - VOBU_ADMAP_SIZE) / VOBU_ADMAP_SIZE;
    dvd_file_t *file = DVDOpenFile(reader, source->title_set_nr, DVD_READ_TITLE_VOBS);
    if (!file) {
        return;
    }
    unsigned entry_cell = pgc->program_map[parts->ptt[0].pgn - 1];
    uint64_t search = 0, start = 0;
    int valid = 1;
    for (unsigned number = 1; valid && number <= pgc->nr_of_cells; number++) {
        const cell_playback_t *cell = &pgc->cell_playback[number - 1];
        if (cell->block_type == BLOCK_TYPE_ANGLE_BLOCK && cell->block_mode != BLOCK_MODE_FIRST_CELL) {
            continue;
        }
        uint64_t length = dvd_search_time(&cell->playback_time);
        uint64_t duration = 0, keyframe;
        uint32_t cell_start_ptm, last_vobu = 0;
        /* The chapters validated every cell from the entry cell on. */
        int have_cell_start = number >= entry_cell && dvd_time(&cell->playback_time, &duration)
            && !dvd_cell_is_padding(&cell->playback_time) && cell->last_sector >= cell->first_sector
            && vobu_times(file, cell->first_sector, &cell_start_ptm, &keyframe);
        uint64_t sectors = (uint64_t)cell->last_sector - cell->first_sector + 1;
        /* Interleaved cells share their block range, so only the cell's first VOBU is its own. */
        uint64_t step = cell->interleaved ? length : ENTRY_POINT_STEP;
        for (uint64_t offset = 0; have_cell_start && valid && offset < length; offset += step) {
            uint32_t vobu = vobu_at(map, vobus, (uint32_t)(offset * sectors / length + cell->first_sector));
            uint64_t landing;
            uint32_t vobu_start;
            if (vobu < cell->first_sector || (offset && vobu == last_vobu)
                || !dvd_search_offset(vobu - cell->first_sector, sectors, length, &landing)
                || !vobu_times(file, vobu, &vobu_start, &keyframe)) {
                continue;
            }
            last_vobu = vobu;
            int64_t into = pts_delta(keyframe, cell_start_ptm);
            if (into < 0 && (uint64_t)-into > start) {
                continue;
            }
            valid = append_entry(title, search + landing, (uint64_t)((int64_t)start + into));
        }
        search += length;
        if (number >= entry_cell) {
            start += duration;
        }
    }
    DVDCloseFile(file);
    if (!valid) {
        title->entry_count = 0;
    }
}

/*
 * Whether playback still continues with the next cell after a cell's command runs. A command of
 * type 0 only branches within the command list or sets the parental level. A jump or call leaves
 * the title. A link continues only when it links nowhere, to the next cell (LinkNextC), or by cell
 * number to the next cell (LinkCN); any other link loops, skips or leaves.
 */
static int dvd_command_continues(const vm_cmd_t *command, unsigned cell)
{
    const uint8_t *bytes = command->bytes;
    unsigned type = bytes[0] >> 5, link = bytes[1] & 0x0fU, target = bytes[7];
    int link_subset_continues = target == 0 || target == 2;
    if (type == 0) {
        return 1;
    }
    if (type == 1 && (bytes[0] & 0x10)) {
        return 0;
    }
    if (type <= 3) {
        return link == 0 || (link == 1 && link_subset_continues) || (link == 7 && target == cell + 1);
    }
    return type <= 6 && link_subset_continues;
}

/*
 * Whether FFmpeg's DVD demuxer plays the title as its chapter table lays it out: every chapter in
 * the program chain the title starts in, in program order, with every cell before the last
 * continuing to the next. The demuxer reads one program chain in cell order and ends at a cell
 * change that goes back, so a title the disc marks as multi-PGC or random, one spread over several
 * program chains, or one whose cells loop or branch before the end plays only a part of its chapter
 * table. The last cell's command runs after all of the title has played.
 */
static int dvd_title_is_linear(const ifo_handle_t *ifo, const title_info_t *source, const ttu_t *parts)
{
    if (source->pb_ty.multi_or_random_pgc_title) {
        return 0;
    }
    if (!parts->nr_of_ptts) {
        return 1;
    }
    for (uint32_t i = 1; i < parts->nr_of_ptts; i++) {
        if (parts->ptt[i].pgcn != parts->ptt[0].pgcn || parts->ptt[i].pgn <= parts->ptt[i - 1].pgn) {
            return 0;
        }
    }
    const pgc_t *pgc = ifo->vts_pgcit->pgci_srp[parts->ptt[0].pgcn - 1].pgc;
    const pgc_command_tbl_t *commands = pgc->command_tbl;
    for (unsigned number = pgc->program_map[parts->ptt[0].pgn - 1]; number < pgc->nr_of_cells; number++) {
        unsigned index = pgc->cell_playback[number - 1].cell_cmd_nr;
        if (index && (!commands || !commands->cell_cmds || index > commands->nr_of_cell
                      || !dvd_command_continues(&commands->cell_cmds[index - 1], number))) {
            return 0;
        }
    }
    return 1;
}

static void dvd_log(void *opaque, dvd_logger_level_t level, const char *format, va_list args)
{
    (void)opaque;
    if (level == DVD_LOGGER_LEVEL_ERROR || level == DVD_LOGGER_LEVEL_WARN) {
        vfprintf(stderr, format, args);
        fputc('\n', stderr);
    }
}

static int dvd_chapter(const ifo_handle_t *ifo, const ttu_t *parts, uint32_t index, Chapter *chapter)
{
    const ptt_info_t *part = &parts->ptt[index];
    if (!part->pgcn || part->pgcn > ifo->vts_pgcit->nr_of_pgci_srp) {
        return fail("DVD chapter references an invalid program chain");
    }
    const pgc_t *pgc = ifo->vts_pgcit->pgci_srp[part->pgcn - 1].pgc;
    if (!pgc || !pgc->program_map || !pgc->cell_playback || !part->pgn
        || part->pgn > pgc->nr_of_programs) {
        return fail("DVD chapter references an invalid program");
    }
    unsigned start = pgc->program_map[part->pgn - 1];
    unsigned end = pgc->nr_of_cells + 1U;
    if (index + 1 < parts->nr_of_ptts) {
        const ptt_info_t *next = &parts->ptt[index + 1];
        if (next->pgcn == part->pgcn && next->pgn > part->pgn) {
            if (next->pgn > pgc->nr_of_programs) {
                return fail("DVD next chapter references an invalid program");
            }
            end = pgc->program_map[next->pgn - 1];
        }
    }
    if (!start || start >= end || end > pgc->nr_of_cells + 1U) {
        return fail("DVD chapter has an invalid cell range");
    }
    chapter->end = chapter->start;
    for (unsigned number = start; number < end; number++) {
        const cell_playback_t *cell = &pgc->cell_playback[number - 1];
        if (cell->block_type == BLOCK_TYPE_ANGLE_BLOCK && cell->block_mode != BLOCK_MODE_FIRST_CELL) {
            continue;
        }
        uint64_t duration;
        if (!dvd_time(&cell->playback_time, &duration) || UINT64_MAX - chapter->end < duration) {
            return fail("DVD chapter duration cannot be represented");
        }
        chapter->end += duration;
    }
    return 1;
}

static int dvd_title(dvd_reader_t *reader, const title_info_t *source, Title *title)
{
    ifo_handle_t *ifo = ifoOpen(reader, source->title_set_nr);
    if (!ifo || !ifo->vts_ptt_srpt || !ifo->vts_pgcit || !ifo->vts_pgcit->pgci_srp
        || !ifo->vts_ptt_srpt->title
        || !source->vts_ttn || source->vts_ttn > ifo->vts_ptt_srpt->nr_of_srpts) {
        if (ifo) ifoClose(ifo);
        return fail("DVD title tables are missing or invalid");
    }
    const ttu_t *parts = &ifo->vts_ptt_srpt->title[source->vts_ttn - 1];
    int valid = !parts->nr_of_ptts || parts->ptt;
    if (!valid) fail("DVD chapter table is missing");
    if (valid) valid = allocate_chapters(title, parts->nr_of_ptts);
    for (uint32_t i = 0; valid && i < title->chapter_count; i++) {
        title->chapters[i].start = title->duration;
        valid = dvd_chapter(ifo, parts, i, &title->chapters[i]);
        title->duration = title->chapters[i].end;
    }
    if (valid) {
        title->linear = dvd_title_is_linear(ifo, source, parts);
        dvd_entry_points(reader, ifo, source, parts, title);
    }
    ifoClose(ifo);
    return valid;
}

static int probe_dvd(const char *path, Disc *disc)
{
    const dvd_logger_cb logger = {.pf_log = dvd_log};
    dvd_reader_t *reader = DVDOpen2(NULL, &logger, path);
    if (!reader) return fail("cannot open DVD source");
    ifo_handle_t *manager = ifoOpen(reader, 0);
    int valid = manager && manager->tt_srpt && manager->tt_srpt->title
        && allocate_titles(disc, manager->tt_srpt->nr_of_srpts);
    if (!valid) fail("DVD video manager is missing or invalid");
    for (uint32_t i = 0; valid && i < disc->title_count; i++) {
        disc->titles[i].number = i + 1;
        const title_info_t *source = &manager->tt_srpt->title[i];
        valid = source->title_set_nr && dvd_title(reader, source, &disc->titles[i]);
    }
    if (manager) ifoClose(manager);
    DVDClose(reader);
    return valid;
}

static int title_order(const void *first, const void *second)
{
    const Title *a = first, *b = second;
    return a->number < b->number ? -1 : a->number > b->number;
}

/* The longest title first, then by playlist number. */
static int duration_order(const void *first, const void *second)
{
    const Title *a = *(Title *const *)first, *b = *(Title *const *)second;
    if (a->duration != b->duration) {
        return a->duration > b->duration ? -1 : 1;
    }
    return a->number < b->number ? -1 : a->number > b->number;
}

/* An EP map entry's presentation time at the clock rate, as the map stores it: without its low 9 bits. */
static uint64_t ep_time(const CLPI_EP_COARSE *coarse, const CLPI_EP_FINE *fine)
{
    return ((uint64_t)((unsigned)coarse->pts_ep & ~1U) << 19) + ((uint64_t)(unsigned)fine->pts_ep << 9);
}

/*
 * Whether every clip of a playlist plays on one clock: each clip's presentation timestamps run at the
 * same offset from the title timeline, as across a seamless connection that keeps its system time
 * clock, and none of them wraps. FFmpeg passes a playlist's timestamps through unchanged when it
 * copies timestamps, so only on such a playlist does a title time name one stream time.
 */
static int bluray_one_clock(const BLURAY_TITLE_INFO *info)
{
    if (!info->clip_count || !info->clips) {
        return 0;
    }
    const BLURAY_CLIP_INFO *first = &info->clips[0];
    for (uint32_t i = 0; i < info->clip_count; i++) {
        const BLURAY_CLIP_INFO *clip = &info->clips[i];
        if (clip->in_time < clip->start_time || clip->out_time < clip->in_time || clip->out_time >= PTS_MODULO
            || clip->in_time - clip->start_time != first->in_time - first->start_time) {
            return 0;
        }
    }
    return 1;
}

/*
 * Adds one clip's EP map to the longest stretch between keyframes so far. `previous` holds the title
 * time of the last keyframe listed, once `listed` is set. A keyframe less than the map's precision
 * before the clip's in time plays at the clip's start; earlier ones and those from the out time on
 * lie outside the play item. The title must start on a keyframe: FFmpeg's clock for the title then
 * starts where the title timeline does, which places an entry point's time on that clock.
 */
static int bluray_clip_keyframes(const CLPI_CPI *cpi, const BLURAY_CLIP_INFO *clip, uint64_t *previous, int *listed,
                                 uint64_t *widest)
{
    if (!cpi->num_stream_pid || !cpi->entry) {
        return 0;
    }
    const CLPI_EP_MAP_ENTRY *map = &cpi->entry[0];
    if (map->num_ep_coarse < 0 || map->num_ep_fine < 0 || (map->num_ep_coarse && !map->coarse)
        || (map->num_ep_fine && !map->fine)) {
        return 0;
    }
    for (int k = 0; k < map->num_ep_coarse; k++) {
        int first = map->coarse[k].ref_ep_fine_id;
        int end = k + 1 < map->num_ep_coarse ? map->coarse[k + 1].ref_ep_fine_id : map->num_ep_fine;
        if (first < 0 || first > end || end > map->num_ep_fine) {
            return 0;
        }
        for (int f = first; f < end; f++) {
            uint64_t pts = ep_time(&map->coarse[k], &map->fine[f]);
            if (pts + EP_MAP_PRECISION <= clip->in_time || pts >= clip->out_time) {
                continue;
            }
            uint64_t at = clip->start_time + (pts > clip->in_time ? pts - clip->in_time : 0);
            if (!*listed && at) {
                return 0;
            }
            if (*listed) {
                if (at < *previous) {
                    return 0;
                }
                /* Each time lies up to the map's precision before its keyframe. */
                if (at - *previous + EP_MAP_PRECISION > *widest) {
                    *widest = at - *previous + EP_MAP_PRECISION;
                }
            }
            *previous = at;
            *listed = 1;
        }
    }
    return 1;
}

/*
 * The longest stretch of a selected playlist between the keyframes its clips' EP maps list, and from
 * the last of them to the playlist's end: a bound on the time between two random access points.
 */
static int bluray_keyframe_gap(BLURAY *reader, const BLURAY_TITLE_INFO *info, uint64_t *gap)
{
    uint64_t previous = 0, widest = 0;
    int listed = 0;
    for (uint32_t i = 0; i < info->clip_count; i++) {
        struct clpi_cl *clip = bd_get_clpi(reader, i);
        int valid = clip && bluray_clip_keyframes(&clip->cpi, &info->clips[i], &previous, &listed, &widest);
        if (clip) {
            bd_free_clpi(clip);
        }
        if (!valid) {
            return 0;
        }
    }
    if (!listed || previous > info->duration) {
        return 0;
    }
    *gap = info->duration - previous > widest ? info->duration - previous : widest;
    return 1;
}

/*
 * Entry points of a selected one-clock playlist: for every BLURAY_ENTRY_STEP of the title, the access
 * unit libbluray's time seek lands on, as the byte offset into the playlist's stream and the title
 * time the EP map gives it. FFmpeg's bluray protocol hands a byte seek to bd_seek(), which moves to the
 * access unit at or before the offset, so a seek to one of these offsets starts exactly on its
 * keyframe. The title time is a lower bound: the map drops the low bits, and libbluray reports a
 * keyframe just before a clip's in time at the clip's start.
 */
static int bluray_entry_points(BLURAY *reader, Title *title)
{
    uint64_t size = bd_get_title_size(reader);
    for (uint64_t time = 0; time < title->duration; time += BLURAY_ENTRY_STEP) {
        if (bd_seek_time(reader, time) < 0) {
            return 0;
        }
        uint64_t offset = bd_tell(reader), start = bd_tell_time(reader);
        if (offset >= size || offset % 192 || start > time || !append_entry(title, offset, start)) {
            return 0;
        }
    }
    return title->entry_count > 0;
}

/*
 * Lists entry points and the keyframe gap of the longest one-clock playlists while the disc's budget
 * of entry points lasts. A playlist gets both or neither.
 */
static int bluray_entry_tables(BLURAY *reader, Disc *disc)
{
    Title **order = malloc((disc->title_count ? disc->title_count : 1) * sizeof(*order));
    if (!order) {
        return fail("cannot allocate the playlist order");
    }
    for (uint32_t i = 0; i < disc->title_count; i++) {
        order[i] = &disc->titles[i];
    }
    qsort(order, disc->title_count, sizeof(*order), duration_order);
    uint32_t left = MAX_DISC_ENTRY_POINTS;
    for (uint32_t i = 0; i < disc->title_count; i++) {
        Title *title = order[i];
        if (!title->duration || title->duration / BLURAY_ENTRY_STEP >= left) {
            continue;
        }
        BLURAY_TITLE_INFO *info = bd_get_title_info(reader, title->index, 0);
        int listed = info && bluray_one_clock(info) && bd_select_title(reader, title->index)
            && bluray_keyframe_gap(reader, info, &title->keyframe_gap) && bluray_entry_points(reader, title);
        if (info) {
            bd_free_title_info(info);
        }
        if (listed) {
            left -= title->entry_count;
            continue;
        }
        free(title->entries);
        title->entries = NULL;
        title->entry_count = 0;
        title->keyframe_gap = 0;
    }
    free(order);
    return 1;
}

static int probe_bluray(const char *path, Disc *disc)
{
    BLURAY *reader = bd_open(path, NULL);
    if (!reader) return fail("cannot open Blu-ray source");
    const BLURAY_DISC_INFO *info = bd_get_disc_info(reader);
    int valid = info && info->bluray_detected;
    if (!valid) fail("source has no recognized Blu-ray structure");
    if (valid) valid = allocate_titles(disc, bd_get_titles(reader, TITLES_ALL, 0));
    for (uint32_t i = 0; valid && i < disc->title_count; i++) {
        BLURAY_TITLE_INFO *source = bd_get_title_info(reader, i, 0);
        if (!source) {
            valid = fail("Blu-ray playlist cannot be read");
            break;
        }
        Title *title = &disc->titles[i];
        title->number = source->playlist;
        title->index = i;
        title->duration = source->duration;
        valid = source->playlist <= 99999 && (!source->chapter_count || source->chapters);
        if (!valid) fail("Blu-ray playlist identity or chapter table is invalid");
        if (valid) valid = allocate_chapters(title, source->chapter_count);
        for (uint32_t j = 0; valid && j < title->chapter_count; j++) {
            uint64_t start = source->chapters[j].start;
            uint64_t end = j + 1 < title->chapter_count ? source->chapters[j + 1].start : source->duration;
            valid = start <= end && end <= title->duration;
            if (!valid) {
                fail("Blu-ray chapters are outside the playlist timeline");
                break;
            }
            title->chapters[j] = (Chapter){.start = start, .end = end};
        }
        bd_free_title_info(source);
    }
    if (valid) valid = bluray_entry_tables(reader, disc);
    bd_close(reader);
    if (valid) {
        qsort(disc->titles, disc->title_count, sizeof(*disc->titles), title_order);
        for (uint32_t i = 1; i < disc->title_count; i++) {
            if (disc->titles[i - 1].number == disc->titles[i].number) {
                return fail("Blu-ray playlist identity is duplicated");
            }
        }
    }
    return valid;
}

static void seconds(uint64_t ticks)
{
    printf("%.9f", (double)ticks / CLOCK_RATE);
}

static int emit(const Disc *disc)
{
    printf("{\"format\":\"%s\",\"titles\":[", disc->format);
    for (uint32_t i = 0; i < disc->title_count; i++) {
        const Title *title = &disc->titles[i];
        if (i) putchar(',');
        if (!strcmp(disc->format, "dvd")) {
            printf("{\"key\":\"dvd:title:%" PRIu32 "\",", title->number);
        } else {
            printf("{\"key\":\"bluray:playlist:%05" PRIu32 "\",", title->number);
        }
        printf("\"number\":%" PRIu32 ",\"duration\":", title->number);
        seconds(title->duration);
        printf(",\"chapters\":[");
        for (uint32_t j = 0; j < title->chapter_count; j++) {
            if (j) putchar(',');
            printf("{\"number\":%" PRIu32 ",\"start\":", j + 1);
            seconds(title->chapters[j].start);
            printf(",\"end\":");
            seconds(title->chapters[j].end);
            putchar('}');
        }
        putchar(']');
        if (!strcmp(disc->format, "dvd")) {
            printf(",\"linear\":%s,\"entryPoints\":[", title->linear ? "true" : "false");
            for (uint32_t j = 0; j < title->entry_count; j++) {
                printf("%s{\"search\":", j ? "," : "");
                seconds(title->entries[j].address);
                printf(",\"start\":");
                seconds(title->entries[j].start);
                putchar('}');
            }
            putchar(']');
        } else {
            printf(",\"entryPoints\":[");
            for (uint32_t j = 0; j < title->entry_count; j++) {
                printf("%s{\"offset\":%" PRIu64 ",\"start\":", j ? "," : "", title->entries[j].address);
                seconds(title->entries[j].start);
                putchar('}');
            }
            putchar(']');
            if (title->entry_count) {
                printf(",\"keyframeGap\":");
                seconds(title->keyframe_gap);
            }
        }
        putchar('}');
    }
    printf("]}\n");
    return fflush(stdout) == 0 && !ferror(stdout);
}

int main(int argc, char **argv)
{
    if ((argc != 3 && argc != 4) || (strcmp(argv[1], "dvd") && strcmp(argv[1], "bluray")) || argv[2][0] != '/') {
        fprintf(stderr, "Usage: %s dvd|bluray ABSOLUTE_PATH [RELATIVE_BACKUP]\n", argv[0]);
        return 2;
    }
    if (syscall(SYS_close_range, 3U, UINT_MAX, 0) != 0) {
        fail("cannot close inherited descriptors");
        return 1;
    }
    int source_fd = open_source(argv[2], argc == 4 ? argv[3] : NULL);
    struct stat status;
    if (source_fd < 0 || fstat(source_fd, &status)
        || (!S_ISREG(status.st_mode) && !S_ISDIR(status.st_mode))) {
        if (source_fd >= 0) close(source_fd);
        fail("source must be a readable regular file or directory");
        return 1;
    }
    if (!confine_source(source_fd, &status)) {
        close(source_fd);
        fail("cannot enforce disc source confinement");
        return 1;
    }
    char source_path[64];
    snprintf(source_path, sizeof(source_path), "/proc/self/fd/%d", source_fd);
    struct stat index;
    if (!strcmp(argv[1], "bluray") && S_ISDIR(status.st_mode)
        && fstatat(source_fd, "index.bdmv", &index, 0) == 0) {
        /* libbluray constructs BDMV paths from the disc parent. Landlock still
         * grants reads only under the pinned BDMV directory. */
        snprintf(source_path, sizeof(source_path), "/proc/self/fd/%d/..", source_fd);
    }
    int output = dup(STDOUT_FILENO);
    if (output < 0 || dup2(STDERR_FILENO, STDOUT_FILENO) < 0) {
        if (output >= 0) close(output);
        return 1;
    }
    Disc disc = {.format = argv[1]};
    int valid = !strcmp(argv[1], "dvd") ? probe_dvd(source_path, &disc) : probe_bluray(source_path, &disc);
    fflush(stdout);
    if (dup2(output, STDOUT_FILENO) < 0) valid = 0;
    close(output);
    int written = valid && emit(&disc);
    clear_disc(&disc);
    close(source_fd);
    return written ? 0 : 1;
}
