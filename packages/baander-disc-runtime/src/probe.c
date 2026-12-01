#define _GNU_SOURCE

#include <dvdread/dvd_reader.h>
#include <dvdread/ifo_read.h>
#include <libbluray/bluray.h>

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
#define CLOCK_RATE 90000U

typedef struct {
    uint64_t start;
    uint64_t end;
} Chapter;

typedef struct {
    uint32_t number;
    uint64_t duration;
    uint32_t chapter_count;
    Chapter *chapters;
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
    *ticks = ((uint64_t)hours * 3600 + minutes * 60U + seconds) * CLOCK_RATE;
    *ticks += frames * (rate == 0x40 ? 3600U : 3003U);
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
        printf("]}");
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
