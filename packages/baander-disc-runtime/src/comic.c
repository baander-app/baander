/* Reads a comic, which is an archive with a picture for each page, for a caller that
 * confines it. It knows the entries of an archive by their number alone: a name from the
 * archive is only ever printed, in hexadecimal digits, so no name can choose a path, an
 * argument or a line of the output. */

#include <archive.h>
#include <archive_entry.h>
#include <errno.h>
#include <fcntl.h>
#include <inttypes.h>
#include <limits.h>
#include <locale.h>
#include <stdint.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <unistd.h>

enum {
    COMIC_DONE = 0,
    COMIC_DAMAGED = 1,
    COMIC_USAGE = 2,
    COMIC_ENCRYPTED = 3,
    COMIC_LIMIT = 4,
    COMIC_WRITE_FAILED = 5,
};

/* An archive of empty entries is cheap to make and long to walk. */
#define COMIC_ENTRIES_MAX 100000
/* Longer than any name of a page, and short enough to sort ten thousand of them quickly. */
#define COMIC_NAME_MAX 1024
#define COMIC_BLOCK 65536

static int usage(const char *name)
{
    fprintf(stderr,
            "Usage: %s list ARCHIVE FILE\n"
            "       %s extract ARCHIVE DIRECTORY BYTES RANGES\n", name, name);
    return COMIC_USAGE;
}

/* The filters stay off: a comic is not compressed as a whole, and a filter runs a program
 * where libarchive has no library for it. */
static struct archive *comic_open(const char *path)
{
    struct archive *comic = archive_read_new();
    if (!comic) return NULL;
    if (archive_read_support_format_zip(comic) != ARCHIVE_OK || archive_read_support_format_rar(comic) != ARCHIVE_OK
        || archive_read_support_format_rar5(comic) != ARCHIVE_OK || archive_read_support_format_7zip(comic) != ARCHIVE_OK
        || archive_read_support_format_tar(comic) != ARCHIVE_OK
        || archive_read_open_filename(comic, path, COMIC_BLOCK) != ARCHIVE_OK) {
        fprintf(stderr, "%s\n", archive_error_string(comic) ? archive_error_string(comic) : "The archive cannot be opened");
        archive_read_free(comic);
        return NULL;
    }
    return comic;
}

/* ARCHIVE_OK, ARCHIVE_EOF or ARCHIVE_FATAL; a warning leaves the entry usable. */
static int comic_next(struct archive *comic, struct archive_entry **entry)
{
    int result;
    do {
        result = archive_read_next_header(comic, entry);
    } while (result == ARCHIVE_RETRY);
    if (result == ARCHIVE_EOF || result == ARCHIVE_OK || result == ARCHIVE_WARN) return result == ARCHIVE_EOF ? result : ARCHIVE_OK;
    fprintf(stderr, "%s\n", archive_error_string(comic) ? archive_error_string(comic) : "The archive cannot be read on");
    return ARCHIVE_FATAL;
}

static int is_encrypted(struct archive *comic, struct archive_entry *entry)
{
    return (entry && archive_entry_is_encrypted(entry)) || archive_read_has_encrypted_entries(comic) > 0;
}

/* Archives without a file type for an entry are read as if it were a file. A hard link has the
 * type of a file and no contents of its own. */
static int is_file(struct archive_entry *entry)
{
    const mode_t type = archive_entry_filetype(entry);
    return (type == AE_IFREG || type == 0) && !archive_entry_hardlink(entry);
}

/* A name in a known encoding comes as UTF-8, any other one as its bytes. */
static const char *name_of(struct archive_entry *entry)
{
    const char *name = archive_entry_pathname_utf8(entry);
    if (!name) name = archive_entry_pathname(entry);
    return name ? name : "";
}

/* A line for each file: its number in the archive, its size or -1 where the archive does
 * not say it, and its name. */
static int list(const char *path, const char *output)
{
    struct archive *comic = comic_open(path);
    if (!comic) return COMIC_DAMAGED;
    FILE *file = fopen(output, "wxe");
    if (!file) {
        fprintf(stderr, "Output file write error: %s\n", strerror(errno));
        archive_read_free(comic);
        return COMIC_WRITE_FAILED;
    }
    int status = COMIC_DONE;
    struct archive_entry *entry;
    long files = 0;
    for (long index = 0;; ++index) {
        int result = comic_next(comic, &entry);
        if (result == ARCHIVE_EOF) break;
        if (result != ARCHIVE_OK) {
            /* A cut archive still has the pages before the cut. */
            status = is_encrypted(comic, NULL) ? COMIC_ENCRYPTED : files > 0 ? COMIC_DONE : COMIC_DAMAGED;
            break;
        }
        if (is_encrypted(comic, entry)) {
            status = COMIC_ENCRYPTED;
            break;
        }
        if (index == COMIC_ENTRIES_MAX) {
            status = COMIC_LIMIT;
            break;
        }
        if (!is_file(entry)) continue;
        ++files;
        fprintf(file, "%ld %lld ", index, archive_entry_size_is_set(entry) ? (long long)archive_entry_size(entry) : -1LL);
        const char *name = name_of(entry);
        for (size_t at = 0; name[at] != '\0' && at < COMIC_NAME_MAX; ++at) fprintf(file, "%02x", (unsigned char)name[at]);
        fputc('\n', file);
    }
    if (ferror(file) | fclose(file)) {
        fprintf(stderr, "Output file write error\n");
        status = COMIC_WRITE_FAILED;
    }
    archive_read_free(comic);
    return status;
}

/* Copies an entry, or its first `bytes` where that is not 0. What a damaged entry gives
 * before its fault is kept: a picture can be shown as far as it goes. */
static int copy_entry(struct archive *comic, int directory, long index, uintmax_t bytes)
{
    char name[32];
    snprintf(name, sizeof(name), "%ld", index);
    int output = openat(directory, name, O_WRONLY | O_CREAT | O_EXCL | O_NOFOLLOW | O_CLOEXEC, 0600);
    if (output < 0) {
        fprintf(stderr, "Output file write error: %s\n", strerror(errno));
        return COMIC_WRITE_FAILED;
    }
    static char block[COMIC_BLOCK];
    uintmax_t left = bytes ? bytes : UINTMAX_MAX;
    int status = COMIC_DONE;
    while (left > 0) {
        const la_ssize_t length = archive_read_data(comic, block, left < sizeof(block) ? (size_t)left : sizeof(block));
        if (length == ARCHIVE_RETRY) continue;
        if (length <= 0) {
            if (length < 0) fprintf(stderr, "Entry %ld: %s\n", index, archive_error_string(comic) ? archive_error_string(comic) : "damaged");
            if (length == ARCHIVE_FATAL) status = is_encrypted(comic, NULL) ? COMIC_ENCRYPTED : COMIC_DAMAGED;
            break;
        }
        for (la_ssize_t written = 0; written < length;) {
            const ssize_t part = write(output, block + written, (size_t)(length - written));
            if (part < 0 && errno == EINTR) continue;
            if (part <= 0) {
                fprintf(stderr, "Output file write error: %s\n", strerror(errno));
                close(output);
                return COMIC_WRITE_FAILED;
            }
            written += part;
        }
        left -= (uintmax_t)length;
    }
    if (close(output) != 0) {
        fprintf(stderr, "Output file write error: %s\n", strerror(errno));
        return COMIC_WRITE_FAILED;
    }
    return status;
}

/* Reads `FIRST-LAST` or `ONE` of a list that commas separate and that ascends. Returns the
 * rest of the list, or NULL for anything else. */
static const char *next_range(const char *ranges, long after, long *first, long *last)
{
    char *end;
    errno = 0;
    if (*ranges < '0' || *ranges > '9') return NULL;
    *first = *last = strtol(ranges, &end, 10);
    if (*end == '-') {
        if (end[1] < '0' || end[1] > '9') return NULL;
        *last = strtol(end + 1, &end, 10);
    }
    if (errno != 0 || *first <= after || *last < *first || *last > COMIC_ENTRIES_MAX || (*end != ',' && *end != '\0')
        || (*end == ',' && end[1] == '\0')) {
        return NULL;
    }
    return *end == ',' ? end + 1 : end;
}

/* Writes the entries of the given numbers as files that are named by their number, and ends
 * after the last of them. Behind a damaged entry it goes on where libarchive can: in a ZIP, whose
 * entries stand by themselves, and not in a 7-Zip archive, where the caller begins anew behind
 * the last file that it got. */
static int extract(const char *path, const char *folder, uintmax_t bytes, const char *ranges)
{
    long first = -1, last = -1;
    const char *rest = ranges;
    do {
        rest = next_range(rest, last, &first, &last);
    } while (rest && *rest != '\0');
    if (!rest) return COMIC_USAGE;
    ranges = next_range(ranges, -1, &first, &last);
    int directory = open(folder, O_RDONLY | O_DIRECTORY | O_CLOEXEC);
    if (directory < 0) {
        fprintf(stderr, "Output file write error: %s\n", strerror(errno));
        return COMIC_WRITE_FAILED;
    }
    struct archive *comic = comic_open(path);
    int status = comic ? COMIC_DONE : COMIC_DAMAGED;
    int damaged = 0;
    struct archive_entry *entry;
    for (long index = 0; status == COMIC_DONE; ++index) {
        const int result = comic_next(comic, &entry);
        if (result != ARCHIVE_OK) {
            status = is_encrypted(comic, NULL) ? COMIC_ENCRYPTED : COMIC_DAMAGED;
            break;
        }
        if (index < first) continue;
        if (is_encrypted(comic, entry)) {
            status = COMIC_ENCRYPTED;
            break;
        }
        if (is_file(entry)) status = copy_entry(comic, directory, index, bytes);
        if (status == COMIC_DAMAGED) {
            damaged = 1;
            status = COMIC_DONE;
        }
        if (index < last) continue;
        if (*ranges == '\0') break;
        ranges = next_range(ranges, last, &first, &last);
    }
    if (comic) archive_read_free(comic);
    close(directory);
    return status == COMIC_DONE && damaged ? COMIC_DAMAGED : status;
}

int main(int argc, char **argv)
{
    /* The names in 7-Zip and RAR archives are Unicode, which only a UTF-8 locale can hold. */
    if (!setlocale(LC_CTYPE, "C.UTF-8")) {
        fprintf(stderr, "Output file write error: this system has no C.UTF-8 locale\n");
        return COMIC_WRITE_FAILED;
    }
    if (argc == 4 && strcmp(argv[1], "list") == 0) return list(argv[2], argv[3]);
    if (argc == 6 && strcmp(argv[1], "extract") == 0 && argv[4][0] >= '0' && argv[4][0] <= '9') {
        char *end;
        errno = 0;
        const uintmax_t bytes = strtoumax(argv[4], &end, 10);
        const int status = errno != 0 || *end != '\0' ? COMIC_USAGE : extract(argv[2], argv[3], bytes, argv[5]);
        return status == COMIC_USAGE ? usage(argv[0]) : status;
    }
    return usage(argv[0]);
}
