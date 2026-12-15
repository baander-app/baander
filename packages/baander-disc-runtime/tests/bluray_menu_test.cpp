#include "../src/bluray_confinement.h"
#include "../src/bluray_menu.h"
#include "../src/bluray_overlay.h"
#include "../src/bluray_read_budget.h"
#include "filter_probes.h"

#include <pthread.h>
#include <sys/socket.h>
#include <sys/wait.h>
#include <zlib.h>

#include <atomic>
#include <chrono>
#include <cstdio>
#include <cstdlib>
#include <map>
#include <string>
#include <thread>
#include <vector>

using namespace baander::disc;

static int failures = 0;

#define EXPECT(condition)                                                              \
    do {                                                                               \
        if (!(condition)) {                                                            \
            std::fprintf(stderr, "%s:%d: expected %s\n", __FILE__, __LINE__, #condition); \
            ++failures;                                                                \
        }                                                                              \
    } while (0)

static std::uint32_t bigEndian(const std::string &data, std::size_t offset)
{
    return (static_cast<std::uint32_t>(static_cast<unsigned char>(data[offset])) << 24)
        | (static_cast<std::uint32_t>(static_cast<unsigned char>(data[offset + 1])) << 16)
        | (static_cast<std::uint32_t>(static_cast<unsigned char>(data[offset + 2])) << 8)
        | static_cast<unsigned char>(data[offset + 3]);
}

/* The chunks of a PNG with verified checksums, and its filtered rows inflated. */
struct DecodedPng {
    std::map<std::string, std::string> chunks;
    std::string rows;
};

static DecodedPng decodePng(const std::string &png)
{
    DecodedPng decoded;
    EXPECT(png.compare(0, 8, std::string("\x89PNG\r\n\x1a\n", 8)) == 0);
    std::string data;
    for (std::size_t offset = 8; offset + 12 <= png.size();) {
        const std::uint32_t length = bigEndian(png, offset);
        const std::string type = png.substr(offset + 4, 4);
        const std::string body = png.substr(offset + 8, length);
        EXPECT(bigEndian(png, offset + 8 + length)
               == crc32(0L, reinterpret_cast<const Bytef *>(png.data() + offset + 4), length + 4));
        decoded.chunks[type] += body;
        offset += 12 + length;
    }
    const std::string &compressed = decoded.chunks["IDAT"];
    const std::uint32_t width = bigEndian(decoded.chunks["IHDR"], 0), height = bigEndian(decoded.chunks["IHDR"], 4);
    const std::size_t bytesPerPixel = decoded.chunks["IHDR"][9] == 3 ? 1 : 4;
    uLongf length = static_cast<uLongf>(height * (1 + width * bytesPerPixel));
    decoded.rows.assign(length, '\0');
    EXPECT(uncompress(reinterpret_cast<Bytef *>(decoded.rows.data()), &length,
                      reinterpret_cast<const Bytef *>(compressed.data()), static_cast<uLong>(compressed.size()))
           == Z_OK);
    EXPECT(length == decoded.rows.size());
    return decoded;
}

static unsigned char rowByte(const DecodedPng &png, int width, int bytesPerPixel, int x, int y, int channel = 0)
{
    const std::size_t stride = 1 + static_cast<std::size_t>(width) * bytesPerPixel;
    return static_cast<unsigned char>(png.rows[y * stride + 1 + x * bytesPerPixel + channel]);
}

static std::array<BD_PG_PALETTE_ENTRY, 256> testPalette()
{
    std::array<BD_PG_PALETTE_ENTRY, 256> palette{};
    palette[1] = {235, 128, 128, 255};
    palette[2] = {235, 128, 128, 0};
    palette[3] = {63, 240, 102, 128};
    return palette;
}

static void convertsPaletteEntriesPerDefinition()
{
    const Rgba white = paletteColour({235, 128, 128, 255}, true);
    const Rgba black = paletteColour({16, 128, 128, 0}, false);
    EXPECT(white.r == 255 && white.g == 255 && white.b == 255 && white.a == 255);
    EXPECT(black.r == 0 && black.g == 0 && black.b == 0 && black.a == 0);
    /* BT.709 red is Y 63, Cr 240, Cb 102; BT.601 reads the same entry as a darker red. */
    const Rgba hd = paletteColour({63, 240, 102, 200}, true);
    const Rgba sd = paletteColour({63, 240, 102, 200}, false);
    EXPECT(hd.r == 255 && hd.g <= 1 && hd.b <= 1 && hd.a == 200);
    EXPECT(sd.r == 233 && sd.g == 0 && sd.b == 2);
}

/* Rows end with a zero-length run. The plane starts transparent at index 0xff, and
 * a plane taller than 576 lines is high definition. */
static void drawsRunLengthRowsAndMarksVisibleButtons()
{
    const auto palette = testPalette();
    IndexedPlane plane;
    EXPECT(plane.initialize(8, 720));
    plane.setPalette(palette.data());
    const std::vector<BD_PG_RLE_ELEM> runs = {{2, 1}, {1, 0xff}, {0, 0}, {3, 3}, {0, 0}};
    EXPECT(plane.draw(2, 1, 3, 2, runs.data()));
    EXPECT(plane.visible());
    EXPECT(plane.buttons().size() == 1 && (plane.buttons()[0] == Area{2, 1, 4, 2}));
    const DecodedPng png = decodePng(plane.png());
    EXPECT(png.chunks.at("IHDR")[9] == 3);
    EXPECT(rowByte(png, 8, 1, 2, 1) == 1 && rowByte(png, 8, 1, 3, 1) == 1 && rowByte(png, 8, 1, 4, 1) == 0xff);
    EXPECT(rowByte(png, 8, 1, 2, 2) == 3 && rowByte(png, 8, 1, 0, 0) == 0xff);
    const std::string &colours = png.chunks.at("PLTE");
    const std::string &alpha = png.chunks.at("tRNS");
    EXPECT(colours.size() == 768 && alpha.size() == 256);
    EXPECT(static_cast<unsigned char>(colours[3]) == 255 && static_cast<unsigned char>(alpha[1]) == 255);
    EXPECT(static_cast<unsigned char>(colours[9]) == 255 && static_cast<unsigned char>(colours[10]) <= 1);
    EXPECT(static_cast<unsigned char>(alpha[3]) == 128 && static_cast<unsigned char>(alpha[0xff]) == 0);
    IndexedPlane standard;
    standard.initialize(2, 576);
    standard.setPalette(palette.data());
    EXPECT(static_cast<unsigned char>(decodePng(standard.png()).chunks.at("PLTE")[9]) == 233);
}

static void ignoresInvisibleObjectsAsButtons()
{
    const auto palette = testPalette();
    IndexedPlane plane;
    plane.initialize(8, 4);
    plane.setPalette(palette.data());
    const std::vector<BD_PG_RLE_ELEM> runs = {{4, 2}, {0, 0}};
    EXPECT(plane.draw(0, 0, 4, 1, runs.data()));
    EXPECT(!plane.visible() && plane.buttons().empty());
}

static void refusesRunsOutsideTheirRectangle()
{
    IndexedPlane plane;
    plane.initialize(8, 4);
    const std::vector<BD_PG_RLE_ELEM> overrun = {{4, 1}, {0, 0}};
    const std::vector<BD_PG_RLE_ELEM> shortRow = {{2, 1}, {0, 0}};
    const std::vector<BD_PG_RLE_ELEM> wideIndex = {{3, 256}, {0, 0}};
    EXPECT(!plane.draw(0, 0, 3, 1, overrun.data()));
    EXPECT(!plane.draw(0, 0, 3, 1, shortRow.data()));
    EXPECT(!plane.draw(0, 0, 3, 1, wideIndex.data()));
    EXPECT(!plane.draw(6, 0, 3, 1, shortRow.data()));
    EXPECT(!plane.wipe(0, 3, 1, 2));
    IndexedPlane closed;
    EXPECT(!closed.draw(0, 0, 3, 1, shortRow.data()));
}

static void refusesObjectsWithoutWidth()
{
    const auto palette = testPalette();
    IndexedPlane plane;
    plane.initialize(8, 4);
    plane.setPalette(palette.data());
    const std::vector<BD_PG_RLE_ELEM> rowEnds = {{0, 0}, {0, 0}, {0, 0}};
    EXPECT(!plane.draw(0, 0, 0, 3, rowEnds.data()));
    const std::vector<BD_PG_RLE_ELEM> pixel = {{1, 1}, {0, 0}};
    EXPECT(plane.draw(5, 2, 1, 1, pixel.data()));
    EXPECT(plane.buttons().size() == 1 && (plane.buttons()[0] == Area{5, 2, 5, 2}));
}

static void mergesStatesAndWipesButtons()
{
    const auto palette = testPalette();
    IndexedPlane plane;
    plane.initialize(16, 8);
    plane.setPalette(palette.data());
    const std::vector<BD_PG_RLE_ELEM> normal = {{2, 1}, {0, 0}};
    const std::vector<BD_PG_RLE_ELEM> selected = {{4, 1}, {0, 0}, {4, 1}, {0, 0}};
    plane.draw(1, 1, 2, 1, normal.data());
    plane.draw(1, 1, 4, 2, selected.data());
    plane.draw(8, 4, 2, 1, normal.data());
    EXPECT(plane.buttons().size() == 2 && (plane.buttons()[0] == Area{1, 1, 4, 2}));
    EXPECT(plane.wipe(0, 0, 6, 3));
    EXPECT(plane.buttons().size() == 1 && plane.buttons()[0].x1 == 8);
    plane.clear();
    EXPECT(plane.buttons().empty() && !plane.visible());
}

static void limitsButtonsToTheProtocolTable()
{
    const auto palette = testPalette();
    IndexedPlane plane;
    plane.initialize(128, 2);
    plane.setPalette(palette.data());
    const std::vector<BD_PG_RLE_ELEM> dot = {{1, 1}, {0, 0}};
    for (int x = 0; x < 100; ++x) plane.draw(x, 0, 1, 1, dot.data());
    EXPECT(plane.buttons().size() == ButtonLimit);
}

static void composesStraightAlphaArgb()
{
    ArgbPlane plane;
    EXPECT(plane.initialize(4, 2));
    EXPECT(!plane.visible());
    const std::vector<std::uint32_t> pixels = {0x80ff0000, 0xff00ff00, 0xdeadbeef, 0x00000000, 0xff0000ff, 0xdeadbeef};
    EXPECT(plane.draw(1, 0, 2, 2, 3, pixels.data()));
    EXPECT(!plane.draw(3, 0, 2, 1, 2, pixels.data()));
    EXPECT(!plane.draw(0, 0, 3, 1, 2, pixels.data()));
    EXPECT(plane.visible());
    const DecodedPng png = decodePng(plane.png());
    EXPECT(png.chunks.at("IHDR")[9] == 6);
    EXPECT(rowByte(png, 4, 4, 1, 0, 0) == 255 && rowByte(png, 4, 4, 1, 0, 1) == 0 && rowByte(png, 4, 4, 1, 0, 3) == 128);
    EXPECT(rowByte(png, 4, 4, 2, 0, 1) == 255 && rowByte(png, 4, 4, 2, 1, 2) == 255);
    EXPECT(rowByte(png, 4, 4, 1, 1, 3) == 0 && rowByte(png, 4, 4, 0, 0, 3) == 0);
}

static bool readable(const std::string &path)
{
    const int fd = open(path.c_str(), O_RDONLY | O_CLOEXEC);
    if (fd >= 0) close(fd);
    return fd >= 0;
}

static bool creatable(const std::string &path)
{
    const int fd = open(path.c_str(), O_WRONLY | O_CREAT | O_EXCL | O_CLOEXEC, 0600);
    if (fd >= 0) close(fd);
    return fd >= 0;
}

static void touch(const std::string &path)
{
    FILE *file = std::fopen(path.c_str(), "w");
    if (file) std::fclose(file);
}

/* Runs one confined scenario in a child; the child's status is its failure count. */
template <typename Scenario>
static void inChild(Scenario scenario)
{
    const pid_t child = fork();
    if (child == 0) {
        failures = 0;
        scenario();
        _exit(failures > 255 ? 255 : failures);
    }
    int status = 0;
    EXPECT(child > 0 && waitpid(child, &status, 0) == child && WIFEXITED(status) && WEXITSTATUS(status) == 0);
}

static std::atomic<int> threadSignals{0};

static void countThreadSignal(int)
{
    ++threadSignals;
}

/* Signal 0 checks permission without delivering anything to the test's parent. */
static bool parentSignalRefused()
{
    errno = 0;
    return kill(getppid(), 0) == -1 && errno == EPERM;
}

/* The JVM signals its own threads; the confined runtime must still reach them. */
static bool ownThreadSignalled()
{
    std::signal(SIGUSR1, countThreadSignal);
    threadSignals = 0;
    std::atomic<bool> release{false};
    std::thread thread([&] {
        while (!release) std::this_thread::sleep_for(std::chrono::milliseconds(1));
    });
    const bool sent = pthread_kill(thread.native_handle(), SIGUSR1) == 0;
    for (int wait = 0; wait < 1000 && threadSignals == 0; ++wait) {
        std::this_thread::sleep_for(std::chrono::milliseconds(1));
    }
    release = true;
    thread.join();
    return sent && threadSignals == 1;
}

static void layersReadsScratchAndNarrowing()
{
    char base[] = "/tmp/baander-bluray-confinement-XXXXXX";
    if (!mkdtemp(base)) {
        EXPECT(false);
        return;
    }
    const std::string root = base;
    for (const char *name : {"/disc", "/sibling", "/runtime", "/scratch"}) mkdir((root + name).c_str(), 0700);
    touch(root + "/disc/index.bdmv");
    touch(root + "/sibling/secret");
    touch(root + "/runtime/libjvm.so");
    touch(root + "/runtime-file.jar");
    const pid_t sibling = probe_start_sibling();
    probe_state before{}, after{};
    EXPECT(sibling > 0 && probe_read_state(sibling, &before));
    inChild([&] {
        /* The runtime sets its death signal before it confines itself; the
         * probes re-set the value it holds. */
        EXPECT(prctl(PR_SET_PDEATHSIG, SIGKILL) == 0);
        const int source = open((root + "/disc").c_str(), O_PATH | O_CLOEXEC);
        const int scratch = open((root + "/scratch").c_str(), O_PATH | O_DIRECTORY | O_CLOEXEC);
        const int file = open((root + "/scratch/preallocated").c_str(), O_RDWR | O_CREAT | O_EXCL | O_CLOEXEC, 0600);
        const int watch = inotify_init1(IN_CLOEXEC);
        EXPECT(file >= 0 && watch >= 0);
        EXPECT(probe_sibling_calls(sibling, &before, 0) == 0 && probe_memory_and_watches(0) == 0);
        EXPECT(probe_descendants(0) == 0);
        EXPECT(confineBluray(source, scratch, {root + "/runtime", root + "/runtime-file.jar", root + "/missing"}));
        EXPECT(probe_confined(sibling, &before, watch, root.c_str(), file) == 0);
        EXPECT(readable(root + "/disc/index.bdmv"));
        EXPECT(readable(root + "/runtime/libjvm.so") && readable(root + "/runtime-file.jar"));
        EXPECT(!readable(root + "/sibling/secret") && errno == EACCES);
        EXPECT(creatable(root + "/scratch/cache.jar") && mkdir((root + "/scratch/tmp").c_str(), 0700) == 0);
        EXPECT(!creatable(root + "/disc/written") && !creatable(root + "/runtime/written"));
        EXPECT(socket(AF_INET, SOCK_STREAM, 0) < 0 && errno == EPERM);
        EXPECT(parentSignalRefused());
        EXPECT(ownThreadSignalled());
        EXPECT(narrowToSource(source));
        EXPECT(readable(root + "/disc/index.bdmv"));
        EXPECT(!readable(root + "/runtime/libjvm.so") && !readable(root + "/scratch/cache.jar"));
        EXPECT(!creatable(root + "/scratch/later"));
        EXPECT(parentSignalRefused());
        EXPECT(probe_confined(sibling, &before, watch, root.c_str(), file) == 0);
        EXPECT(ownThreadSignalled());
    });
    EXPECT(probe_read_state(sibling, &after) && probe_same_state(&before, &after));
    probe_stop_sibling(sibling);
    /* The narrowing layer requests signal scoping itself, without the syscall filter. */
    inChild([&] {
        const int source = open((root + "/disc").c_str(), O_PATH | O_CLOEXEC);
        EXPECT(kill(getppid(), 0) == 0);
        EXPECT(prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0) == 0 && narrowToSource(source));
        EXPECT(landlock_abi() < 6 ? kill(getppid(), 0) == 0 : parentSignalRefused());
        EXPECT(ownThreadSignalled());
    });
    for (const char *name : {"/disc/index.bdmv", "/sibling/secret", "/runtime/libjvm.so", "/runtime-file.jar",
                             "/scratch/cache.jar", "/scratch/preallocated"}) {
        unlink((root + name).c_str());
    }
    for (const char *name : {"/disc", "/sibling", "/runtime", "/scratch/tmp", "/scratch", ""}) rmdir((root + name).c_str());
}

static void limitsEachWrittenFile()
{
    char base[] = "/tmp/baander-bluray-file-size-XXXXXX";
    if (!mkdtemp(base)) {
        EXPECT(false);
        return;
    }
    const std::string path = std::string(base) + "/persistent";
    inChild([&] {
        EXPECT(limitFileSize());
        rlimit limit{};
        EXPECT(getrlimit(RLIMIT_FSIZE, &limit) == 0 && limit.rlim_cur == FileSizeLimit
               && limit.rlim_max == FileSizeLimit);
        const int fd = open(path.c_str(), O_WRONLY | O_CREAT | O_EXCL | O_CLOEXEC, 0600);
        EXPECT(fd >= 0);
        EXPECT(pwrite(fd, "x", 1, FileSizeLimit - 1) == 1);
        errno = 0;
        EXPECT(pwrite(fd, "x", 1, FileSizeLimit) == -1 && errno == EFBIG);
        close(fd);
    });
    unlink(path.c_str());
    rmdir(base);
}

/* The JVM options the runtime hands to libbluray: the security-manager
 * allowance that restores libbluray's own manager on Java 21, the heap that
 * matches libbluray's, and the scratch's temporary and home directories. */
static void buildsJavaToolOptions()
{
    const std::string options = javaToolOptions("/session/scratch/tmp");
    EXPECT(options.find("-Djava.security.manager=allow") != std::string::npos);
    EXPECT(options.find("-Xmx256m") != std::string::npos && options.find("-Xmx512m") == std::string::npos);
    EXPECT(options.find("-Djava.io.tmpdir=/session/scratch/tmp") != std::string::npos);
    EXPECT(options.find("-Duser.home=/session/scratch/tmp") != std::string::npos);
}

/* The runtime bounds its own data size and niceness before it confines itself:
 * a mapping past the limit fails with ENOMEM, the value holds for threads the
 * runtime creates afterwards, and the filter refuses to set the niceness back. */
static void limitsDataSizeAndNiceness()
{
    char base[] = "/tmp/baander-bluray-data-size-XXXXXX";
    if (!mkdtemp(base)) {
        EXPECT(false);
        return;
    }
    inChild([&] {
        EXPECT(limitDataSize());
        rlimit limit{};
        EXPECT(getrlimit(RLIMIT_DATA, &limit) == 0 && limit.rlim_cur == DataSizeLimit
               && limit.rlim_max == DataSizeLimit);
        errno = 0;
        EXPECT(mmap(NULL, DataSizeLimit + (256ULL << 20), PROT_READ | PROT_WRITE,
                    MAP_PRIVATE | MAP_ANONYMOUS, -1, 0) == MAP_FAILED && errno == ENOMEM);
        void *small = mmap(NULL, 4096, PROT_READ | PROT_WRITE, MAP_PRIVATE | MAP_ANONYMOUS, -1, 0);
        EXPECT(small != MAP_FAILED);
        if (small != MAP_FAILED) munmap(small, 4096);
        EXPECT(raiseNiceness());
        errno = 0;
        EXPECT(getpriority(PRIO_PROCESS, 0) == CommandNiceness && errno == 0);
        int threadNice = -1, threadErrno = -1;
        std::thread thread([&] {
            errno = 0;
            threadNice = getpriority(PRIO_PROCESS, 0);
            threadErrno = errno;
        });
        thread.join();
        EXPECT(threadErrno == 0 && threadNice == CommandNiceness);
        EXPECT(filter_syscalls());
        errno = 0;
        EXPECT(setpriority(PRIO_PROCESS, 0, 0) == -1 && errno == EPERM);
    });
    rmdir(base);
}

/* Far more calls than any budget here allows, so a meter that stops charging
 * fails these checks instead of hanging them. */
constexpr long CallCap = 1000000;

struct MeterRun {
    ReadVerdict verdict = ReadVerdict::Continue;
    long calls = 0;
    bool summed = true;
};

/* Charges calls until the meter is exhausted, as the pop-up read-ahead does, or
 * with UNTIL_VERDICT until its verdict leaves Continue, as a navigation does.
 * Calls at even positions return DATA bytes and the others none; every call
 * returns an event when EVENT is set. Each call must charge the running sum. */
static MeterRun chargeUntil(ReadMeter &meter, int data, bool event, bool untilVerdict)
{
    MeterRun run;
    std::uint64_t sum = 0;
    while (run.calls < CallCap && !meter.exhausted() && (!untilVerdict || run.verdict == ReadVerdict::Continue)) {
        const int length = run.calls % 2 == 0 ? data : 0;
        sum += length > 0 ? static_cast<std::uint64_t>(length) : AlignedUnit;
        run.verdict = meter.charge(length, event);
        run.summed = run.summed && meter.charged() == sum;
        ++run.calls;
    }
    return run;
}

/* The pop-up read-ahead charges every libbluray call: one with data its length,
 * one without an aligned unit, so an infinite still that answers each call with
 * no data ends the read-ahead after 64 MiB / 6,144 bytes, rounded up. */
static void boundsThePopUpReadAhead()
{
    ReadMeter popUp(PopUpBytes);
    EXPECT(popUp.charge(0, true) == ReadVerdict::Continue && popUp.charged() == AlignedUnit);
    EXPECT(popUp.charge(1000, false) == ReadVerdict::Continue && popUp.charged() == AlignedUnit + 1000U);
    popUp.reset();
    EXPECT(popUp.charged() == 0 && !popUp.exhausted());
    for (const bool event : {true, false}) {
        popUp.reset();
        const MeterRun still = chargeUntil(popUp, 0, event, false);
        EXPECT(still.summed && popUp.exhausted() && still.calls == 10923);
    }
    popUp.reset();
    const MeterRun mixed = chargeUntil(popUp, 4096, true, false);
    EXPECT(mixed.summed && popUp.exhausted() && mixed.calls == 13108);
}

/* A navigation charges calls that return only events as the pop-up does, so a
 * disc program that jumps between titles without playing fails the navigation
 * after 1 GiB / 6,144 bytes, rounded up, instead of running on. Calls with neither
 * data nor an event still stop the navigation after the empty-read limit. */
static void boundsANavigationThatReturnsOnlyEvents()
{
    ReadMeter navigation(ReadBudget);
    const MeterRun events = chargeUntil(navigation, 0, true, true);
    EXPECT(events.summed && events.verdict == ReadVerdict::OverBudget && events.calls == 174763);
    navigation.reset();
    EXPECT(navigation.charged() == 0 && !navigation.exhausted());
    const MeterRun mixed = chargeUntil(navigation, 1920, true, true);
    EXPECT(mixed.summed && mixed.verdict == ReadVerdict::OverBudget && mixed.calls == 266306);
    navigation.reset();
    const MeterRun empty = chargeUntil(navigation, 0, false, true);
    EXPECT(empty.verdict == ReadVerdict::Stop && empty.calls == EmptyReadLimit + 1);
}

int main()
{
    convertsPaletteEntriesPerDefinition();
    drawsRunLengthRowsAndMarksVisibleButtons();
    ignoresInvisibleObjectsAsButtons();
    refusesRunsOutsideTheirRectangle();
    refusesObjectsWithoutWidth();
    mergesStatesAndWipesButtons();
    limitsButtonsToTheProtocolTable();
    composesStraightAlphaArgb();
    buildsJavaToolOptions();
    layersReadsScratchAndNarrowing();
    limitsEachWrittenFile();
    limitsDataSizeAndNiceness();
    boundsThePopUpReadAhead();
    boundsANavigationThatReturnsOnlyEvents();
    if (failures) return EXIT_FAILURE;
    std::puts("Blu-ray menu checks passed");
    return EXIT_SUCCESS;
}
