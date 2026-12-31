/* Runs the comic reader, whose path is the first argument, on archives that this program
 * writes. RAR archives, which libarchive cannot write, are in the tests of the server. */

#include <archive.h>
#include <archive_entry.h>
#include <assert.h>
#include <dirent.h>
#include <fcntl.h>
#include <limits.h>
#include <locale.h>
#include <stdarg.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/stat.h>
#include <sys/wait.h>
#include <unistd.h>

static const char *reader;
static char root[] = "/tmp/baander-comic-XXXXXX";

/* `HARD_LINK` in place of a type makes a hard link to `content`. */
#define HARD_LINK ((mode_t)1)

struct page {
    const char *name;
    const char *content;
    mode_t type;
};

/* The paths live as long as the program. */
static char *in_root(const char *pattern, ...)
{
    char *path = malloc(PATH_MAX);
    assert(path);
    const int length = snprintf(path, PATH_MAX, "%s/", root);
    va_list arguments;
    va_start(arguments, pattern);
    vsnprintf(path + length, (size_t)(PATH_MAX - length), pattern, arguments);
    va_end(arguments);
    return path;
}

static void write_archive(const char *path, int (*format)(struct archive *), const char *options, const struct page *pages, size_t count)
{
    struct archive *archive = archive_write_new();
    assert(archive && format(archive) == ARCHIVE_OK);
    if (options) assert(archive_write_set_options(archive, options) == ARCHIVE_OK && archive_write_set_passphrase(archive, "secret") == ARCHIVE_OK);
    assert(archive_write_open_filename(archive, path) == ARCHIVE_OK);
    for (size_t index = 0; index < count; ++index) {
        struct archive_entry *entry = archive_entry_new();
        archive_entry_set_pathname(entry, pages[index].name);
        archive_entry_set_filetype(entry, pages[index].type == HARD_LINK ? AE_IFREG : pages[index].type);
        if (pages[index].type == HARD_LINK) archive_entry_set_hardlink(entry, pages[index].content);
        archive_entry_set_perm(entry, 0644);
        const size_t size = pages[index].type == AE_IFREG ? strlen(pages[index].content) : 0;
        if (pages[index].type == AE_IFLNK) archive_entry_set_symlink(entry, pages[index].content);
        archive_entry_set_size(entry, (la_int64_t)size);
        assert(archive_write_header(archive, entry) >= ARCHIVE_WARN);
        if (size) assert(archive_write_data(archive, pages[index].content, size) == (la_ssize_t)size);
        archive_entry_free(entry);
    }
    assert(archive_write_close(archive) == ARCHIVE_OK && archive_write_free(archive) == ARCHIVE_OK);
}

static int run(const char *const *arguments)
{
    pid_t child = fork();
    if (child == 0) {
        char *argv[16] = {(char *)reader};
        for (int index = 0; arguments[index]; ++index) argv[index + 1] = (char *)arguments[index];
        const int null = open("/dev/null", O_WRONLY);
        if (null < 0 || dup2(null, STDERR_FILENO) < 0) _exit(120);
        execv(reader, argv);
        _exit(121);
    }
    int status;
    assert(child > 0 && waitpid(child, &status, 0) == child && WIFEXITED(status));
    return WEXITSTATUS(status);
}

static int list(const char *archive, char *output, size_t size)
{
    char *file = in_root("list");
    unlink(file);
    const int status = run((const char *const[]){"list", archive, file, NULL});
    output[0] = '\0';
    FILE *lines = fopen(file, "r");
    if (lines) {
        output[fread(output, 1, size - 1, lines)] = '\0';
        fclose(lines);
    }
    return status;
}

static char *pages_folder(void)
{
    char *folder = in_root("pages");
    DIR *directory = opendir(folder);
    if (!directory) {
        assert(mkdir(folder, 0700) == 0);
        return folder;
    }
    for (struct dirent *entry; (entry = readdir(directory));) {
        if (entry->d_name[0] != '.') assert(unlinkat(dirfd(directory), entry->d_name, 0) == 0);
    }
    closedir(directory);
    return folder;
}

static int extract(const char *archive, const char *bytes, const char *ranges)
{
    return run((const char *const[]){"extract", archive, pages_folder(), bytes, ranges, NULL});
}

static int holds(int page, const char *content)
{
    char text[256] = {0};
    const int file = open(in_root("pages/%d", page), O_RDONLY);
    if (file < 0) return content == NULL;
    const ssize_t length = read(file, text, sizeof(text) - 1);
    close(file);
    return content && length >= 0 && strcmp(text, content) == 0;
}

static void check_formats(void)
{
    int (*const formats[])(struct archive *) = {archive_write_set_format_zip, archive_write_set_format_7zip, archive_write_set_format_pax};
    const struct page pages[] = {
        {"Bind 1", "", AE_IFDIR}, {"Bind 1/1.jpg", "one", AE_IFREG}, {"Bind 1/blå.jpg", "blue", AE_IFREG}, {"Bind 1/10.jpg", "ten pages", AE_IFREG},
    };
    for (size_t index = 0; index < sizeof(formats) / sizeof(formats[0]); ++index) {
        const char *archive = in_root("comic-%zu", index);
        write_archive(archive, formats[index], NULL, pages, 4);
        char lines[1024];
        assert(list(archive, lines, sizeof(lines)) == 0);
        /* 7-Zip puts folders behind the files, so the numbers are read from the list. */
        int one = -1, blue = -1, ten = -1;
        for (char *line = strtok(lines, "\n"); line; line = strtok(NULL, "\n")) {
            char name[256];
            int number;
            long long size;
            assert(sscanf(line, "%d %lld %255s", &number, &size, name) == 3);
            if (strcmp(name, "42696e6420312f312e6a7067") == 0 && size == 3) one = number;
            if (strcmp(name, "42696e6420312f626cc3a52e6a7067") == 0 && size == 4) blue = number;
            if (strcmp(name, "42696e6420312f31302e6a7067") == 0 && size == 9) ten = number;
        }
        assert(one >= 0 && blue == one + 1 && ten == one + 2);
        char ranges[32];
        snprintf(ranges, sizeof(ranges), "%d,%d", one, ten);
        assert(extract(archive, "0", ranges) == 0 && holds(one, "one") && holds(blue, NULL) && holds(ten, "ten pages"));
        snprintf(ranges, sizeof(ranges), "%d-%d", one, ten);
        assert(extract(archive, "2", ranges) == 0 && holds(one, "on") && holds(blue, "bl") && holds(ten, "te"));
    }
}

/* No name reaches a path or breaks a line, and a link brings nothing in from outside. */
static void check_names(void)
{
    const struct page pages[] = {
        {"../../outside", "up", AE_IFREG}, {"/tmp/outside", "root", AE_IFREG}, {"line\n9 9 39", "break", AE_IFREG},
        {"\xff\xfe.jpg", "bytes", AE_IFREG}, {"link.jpg", "/etc/passwd", AE_IFLNK}, {"hard.jpg", "/etc/passwd", HARD_LINK},
    };
    const char *archive = in_root("names");
    write_archive(archive, archive_write_set_format_ustar, NULL, pages, 6);
    char lines[1024];
    assert(list(archive, lines, sizeof(lines)) == 0);
    assert(strcmp(lines, "0 2 2e2e2f2e2e2f6f757473696465\n1 4 2f746d702f6f757473696465\n2 5 6c696e650a392039203339\n3 5 fffe2e6a7067\n") == 0);
    assert(extract(archive, "0", "0-5") == 0);
    assert(holds(0, "up") && holds(1, "root") && holds(2, "break") && holds(3, "bytes") && holds(4, NULL) && holds(5, NULL));
}

/* The entries of a ZIP stand by themselves, so the one behind a damaged one is read. */
static void check_damage(void)
{
    const struct page pages[] = {
        {"1.jpg", "one", AE_IFREG}, {"2.jpg", "two two two two two two two two", AE_IFREG}, {"3.jpg", "three", AE_IFREG},
    };
    const char *archive = in_root("damaged");
    write_archive(archive, archive_write_set_format_zip, NULL, pages, 3);
    unsigned char bytes[4096];
    const int file = open(archive, O_RDWR);
    const ssize_t size = read(file, bytes, sizeof(bytes));
    assert(file >= 0 && size > 0 && size < (ssize_t)sizeof(bytes));
    ssize_t header = 1;
    while (header + 30 < size && memcmp(bytes + header, "PK\3\4", 4) != 0) ++header;
    const ssize_t data = header + 30 + bytes[header + 26] + 256 * bytes[header + 27] + bytes[header + 28] + 256 * bytes[header + 29];
    /* A block of the reserved type, which no deflate stream has. */
    assert(data < size && pwrite(file, "\xff\xff\xff\xff", 4, data) == 4 && close(file) == 0);
    assert(extract(archive, "0", "0-2") == 1 && holds(0, "one") && holds(2, "three"));
}

static void check_refusals(void)
{
    const struct page pages[] = {{"1.jpg", "one", AE_IFREG}, {"2.jpg", "two", AE_IFREG}};
    char lines[1024];
    const char *archive = in_root("plain");
    write_archive(archive, archive_write_set_format_zip, NULL, pages, 2);
    const char *const ranges[] = {"", "-1", "a", "1,1", "1-0", "1,0", "0-", "0,,1", "0,", "0-100001", "99999999999999999999"};
    for (size_t index = 0; index < sizeof(ranges) / sizeof(ranges[0]); ++index) assert(extract(archive, "0", ranges[index]) == 2);
    assert(extract(archive, "x", "0") == 2 && extract(archive, "-1", "0") == 2);
    assert(run((const char *const[]){"list", archive, NULL}) == 2 && run((const char *const[]){"print", archive, "0", NULL}) == 2);
    /* A number past the end, a file that is there already and a missing folder. */
    assert(extract(archive, "0", "0-2") == 1 && holds(0, "one") && holds(1, "two"));
    assert(run((const char *const[]){"extract", archive, in_root("pages"), "0", "0", NULL}) == 5);
    assert(run((const char *const[]){"extract", archive, in_root("nowhere"), "0", "0", NULL}) == 5);

    const char *secret = in_root("secret");
    write_archive(secret, archive_write_set_format_zip, "zip:encryption=aes256", pages, 2);
    assert(list(secret, lines, sizeof(lines)) == 3 && extract(secret, "0", "0") == 3 && holds(0, NULL));

    const char *noise = in_root("noise");
    const int file = open(noise, O_WRONLY | O_CREAT | O_EXCL, 0600);
    assert(file >= 0 && write(file, "no archive at all", 17) == 17 && close(file) == 0);
    assert(list(noise, lines, sizeof(lines)) == 1 && extract(noise, "0", "0") == 1);

    /* What stands before the cut stays readable. */
    const char *cut = in_root("cut");
    write_archive(cut, archive_write_set_format_ustar, NULL, pages, 2);
    assert(truncate(cut, 1300) == 0);
    assert(list(cut, lines, sizeof(lines)) == 0 && strcmp(lines, "0 3 312e6a7067\n") == 0);
    assert(extract(cut, "0", "0") == 0 && holds(0, "one"));
}

int main(int argc, char **argv)
{
    assert(argc == 2 && setlocale(LC_CTYPE, "C.UTF-8") && mkdtemp(root));
    reader = argv[1];
    check_formats();
    check_names();
    check_damage();
    check_refusals();
    pages_folder();
    assert(rmdir(in_root("pages")) == 0);
    const char *const files[] = {"list", "comic-0", "comic-1", "comic-2", "names", "damaged", "plain", "secret", "noise", "cut"};
    for (size_t index = 0; index < sizeof(files) / sizeof(files[0]); ++index) assert(unlink(in_root("%s", files[index])) == 0);
    assert(rmdir(root) == 0);
    puts("Comic reader checks passed");
    return 0;
}
