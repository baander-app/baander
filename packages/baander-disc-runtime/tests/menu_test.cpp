#include "../src/menu_protocol.h"
#include "../src/overlay.h"
#include "../src/spu.h"

#include <zlib.h>

#include <cstdint>
#include <cstdio>
#include <cstdlib>
#include <set>
#include <string>
#include <utility>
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

/* A 4x2 subpicture at (10, 20). The top field holds runs of two code-1 and two
 * code-2 pixels; the bottom field fills its line with code 3. */
static std::vector<std::uint8_t> sampleUnit()
{
    std::vector<std::uint8_t> unit = {
        0x00, 0x00, 0x00, 0x07,       // unit size, control sequence offset
        0x9a,                         // top field: run 2 of code 1, run 2 of code 2
        0x00, 0x03,                   // bottom field: fill the line with code 3
        0x00, 0x00, 0x00, 0x07,       // delay, next sequence is this one
        0x01,                         // start display
        0x03, 0x32, 0x10,             // colour indices 3, 2, 1, 0 for codes 3, 2, 1, 0
        0x04, 0x8f, 0xf0,             // contrasts 8, 15, 15, 0 for codes 3, 2, 1, 0
        0x05, 0x00, 0xa0, 0x0d, 0x01, 0x40, 0x15, // area x 10-13, y 20-21
        0x06, 0x00, 0x04, 0x00, 0x05, // field offsets
        0xff,
    };
    unit[1] = static_cast<std::uint8_t>(unit.size());
    return unit;
}

static void decodesRunLengthFieldsAndControls()
{
    const auto picture = decodeSubpicture(sampleUnit());
    EXPECT(picture.has_value());
    if (!picture) return;
    EXPECT(picture->x == 10 && picture->y == 20 && picture->width == 4 && picture->height == 2);
    const std::vector<std::uint8_t> codes = {1, 1, 2, 2, 3, 3, 3, 3};
    EXPECT(picture->codes == codes);
    EXPECT(picture->colour[0] == 0 && picture->colour[1] == 1 && picture->colour[2] == 2 && picture->colour[3] == 3);
    EXPECT(picture->contrast[0] == 0 && picture->contrast[1] == 15 && picture->contrast[2] == 15
           && picture->contrast[3] == 8);
}

static void rejectsTruncatedUnits()
{
    auto unit = sampleUnit();
    unit.resize(unit.size() - 3);
    EXPECT(!decodeSubpicture(unit).has_value());
}

static void assemblesUnitsAcrossPackets()
{
    const auto unit = sampleUnit();
    SubpictureAssembler assembler;
    EXPECT(!assembler.append(unit.data(), 10).has_value());
    const auto complete = assembler.append(unit.data() + 10, unit.size() - 10);
    EXPECT(complete.has_value() && *complete == unit);
}

static void findsPrivateStreamPayloads()
{
    std::vector<std::uint8_t> pack = {0x00, 0x00, 0x01, 0xba, 0x44, 0, 0, 0, 0, 0, 0, 0, 0, 0xf8};
    const std::vector<std::uint8_t> pes = {0x00, 0x00, 0x01, 0xbd, 0x00, 0x08, 0x81, 0x80, 0x00, 0x21, 0xaa, 0xbb, 0xcc, 0xdd};
    pack.insert(pack.end(), pes.begin(), pes.end());
    int substream = -1;
    std::vector<std::uint8_t> payload;
    forEachPrivateStream(pack.data(), pack.size(), [&](std::uint8_t id, const std::uint8_t *data, std::size_t size) {
        substream = id;
        payload.assign(data, data + size);
    });
    EXPECT(substream == 0x21);
    EXPECT((payload == std::vector<std::uint8_t>{0xaa, 0xbb, 0xcc, 0xdd}));
}

static void convertsLimitedRangeColours()
{
    const Rgba white = lookupColour(0x00eb8080, 15);
    const Rgba black = lookupColour(0x00108080, 0);
    EXPECT(white.r == 255 && white.g == 255 && white.b == 255 && white.a == 255);
    EXPECT(black.r == 0 && black.g == 0 && black.b == 0 && black.a == 0);
}

/* Code 1 is white outside the button and black inside it, where the button colour
 * entry maps code 1 to colour index 2 at full contrast. */
static void recoloursPixelsInsideTheSelectedButton()
{
    const auto picture = decodeSubpicture(sampleUnit());
    if (!picture) return;
    std::array<std::uint32_t, 16> lookup{};
    lookup[1] = 0x00eb8080;
    lookup[2] = 0x00108080;
    const Highlight highlight{1, 10, 20, 10, 21, (2U << 20) | (15U << 4)};
    const auto frame = composeOverlay(16, 24, &*picture, lookup, highlight);
    const Rgba inside = frame[20 * 16 + 10];
    const Rgba outside = frame[20 * 16 + 11];
    EXPECT(inside.r == 0 && inside.a == 255);
    EXPECT(outside.r == 255 && outside.a == 255);
    EXPECT(frame[0].a == 0);
    const auto unselected = composeOverlay(16, 24, &*picture, lookup, Highlight{});
    EXPECT(unselected[20 * 16 + 10].r == 255);
}

static std::uint32_t bigEndian(const std::string &data, std::size_t offset)
{
    return (static_cast<std::uint32_t>(static_cast<unsigned char>(data[offset])) << 24)
        | (static_cast<std::uint32_t>(static_cast<unsigned char>(data[offset + 1])) << 16)
        | (static_cast<std::uint32_t>(static_cast<unsigned char>(data[offset + 2])) << 8)
        | static_cast<unsigned char>(data[offset + 3]);
}

static void encodesRgbaPng()
{
    const std::vector<Rgba> pixels = {{1, 2, 3, 4}, {5, 6, 7, 8}};
    const std::string png = encodePng(2, 1, pixels);
    EXPECT(png.compare(0, 8, std::string("\x89PNG\r\n\x1a\n", 8)) == 0);
    EXPECT(png.compare(12, 4, "IHDR") == 0 && bigEndian(png, 16) == 2 && bigEndian(png, 20) == 1);
    EXPECT(png[24] == 8 && png[25] == 6);
    const std::uint32_t headerCrc = bigEndian(png, 29);
    EXPECT(headerCrc == crc32(0L, reinterpret_cast<const Bytef *>(png.data() + 12), 17));
    const std::uint32_t dataLength = bigEndian(png, 33);
    EXPECT(png.compare(37, 4, "IDAT") == 0);
    std::vector<unsigned char> raw(9);
    uLongf rawLength = static_cast<uLongf>(raw.size());
    EXPECT(uncompress(raw.data(), &rawLength, reinterpret_cast<const Bytef *>(png.data() + 41), dataLength) == Z_OK);
    EXPECT(rawLength == 9);
    EXPECT((raw == std::vector<unsigned char>{0, 1, 2, 3, 4, 5, 6, 7, 8}));
    EXPECT(png.compare(png.size() - 8, 4, "IEND") == 0);
}

/* Decodes a PNG written by encodePng: one IDAT chunk of unfiltered RGBA rows. */
static std::vector<Rgba> decodeOwnPng(const std::string &png, int width, int height)
{
    const std::size_t stride = 1 + 4 * static_cast<std::size_t>(width);
    std::vector<unsigned char> raw(static_cast<std::size_t>(height) * stride);
    uLongf rawLength = static_cast<uLongf>(raw.size());
    if (png.size() < 41 || png.size() < 41 + bigEndian(png, 33)
        || uncompress(raw.data(), &rawLength, reinterpret_cast<const Bytef *>(png.data() + 41), bigEndian(png, 33))
               != Z_OK
        || rawLength != raw.size()) {
        return {};
    }
    std::vector<Rgba> pixels;
    for (int y = 0; y < height; ++y) {
        const unsigned char *row = raw.data() + static_cast<std::size_t>(y) * stride + 1;
        for (int x = 0; x < width; ++x) pixels.push_back({row[4 * x], row[4 * x + 1], row[4 * x + 2], row[4 * x + 3]});
    }
    return pixels;
}

/* Inside the selected button, code 1 takes colour index 2 (black) in the select
 * colours and colour index 3 (red) in the action colours. */
static void encodesTheActionColoursAsASecondImage()
{
    const auto picture = decodeSubpicture(sampleUnit());
    if (!picture) return;
    std::array<std::uint32_t, 16> lookup{};
    lookup[1] = 0x00eb8080;
    lookup[2] = 0x00108080;
    lookup[3] = 0x0051f05a;
    const std::uint32_t select = (2U << 20) | (15U << 4);
    const std::uint32_t action = (3U << 20) | (15U << 4);
    const Highlight highlight{1, 10, 20, 10, 21, select};
    const auto images = encodeOverlayStates(16, 24, &*picture, lookup, highlight, action);
    EXPECT(!images.select.empty() && !images.action.empty() && images.action != images.select);
    const auto selected = decodeOwnPng(images.select, 16, 24);
    const auto activated = decodeOwnPng(images.action, 16, 24);
    EXPECT(selected.size() == 16 * 24 && activated.size() == 16 * 24);
    if (selected.size() != 16 * 24 || activated.size() != 16 * 24) return;
    const Rgba black = selected[20 * 16 + 10], red = activated[20 * 16 + 10];
    EXPECT(black.r == 0 && black.g == 0 && black.b == 0 && black.a == 255);
    EXPECT(red.r > 200 && red.g < 40 && red.b < 40 && red.a == 255);
    EXPECT(selected[20 * 16 + 11] == activated[20 * 16 + 11] && selected[20 * 16 + 11].r == 255);

    const auto same = encodeOverlayStates(16, 24, &*picture, lookup, highlight, select);
    EXPECT(!same.select.empty() && same.action.empty());
    const auto unselected = encodeOverlayStates(16, 24, &*picture, lookup, Highlight{}, action);
    EXPECT(!unselected.select.empty() && unselected.action.empty());
}

/* Colour group 2 of the highlight information holds the button's select colours in
 * its first entry and its action colours in its second. */
static void readsTheSelectAndActionColoursOfAButton()
{
    pci_t pci{};
    pci.hli.hl_gi.hli_ss = 1;
    pci.hli.hl_gi.btn_ns = 2;
    pci.hli.btnit[0].btn_coln = 2;
    pci.hli.btnit[1].btn_coln = 0;
    pci.hli.btn_colit.btn_coli[0][0] = 0x11111111;
    pci.hli.btn_colit.btn_coli[0][1] = 0x22222222;
    pci.hli.btn_colit.btn_coli[1][0] = 0x33333333;
    pci.hli.btn_colit.btn_coli[1][1] = 0x44444444;
    const ButtonColours colours = buttonColours(pci, 1);
    EXPECT(colours.select == 0x33333333 && colours.action == 0x44444444);
    const ButtonColours uncoloured = buttonColours(pci, 2);
    EXPECT(uncoloured.select == 0 && uncoloured.action == 0);
    EXPECT(buttonColours(pci, 3).select == 0 && buttonColours(pci, 0).select == 0);
    pci.hli.hl_gi.btn_ns = 63;
    EXPECT(buttonCount(pci) == 36);
    pci.hli.hl_gi.hli_ss = 0;
    EXPECT(buttonCount(pci) == 0 && buttonColours(pci, 1).select == 0);
}

static void parsesMenuCommandsWithAndWithoutAPosition()
{
    const Command plain = parseCommand("menu title");
    EXPECT(plain.kind == Command::Kind::Menu && plain.word == "title" && !plain.ticks);
    const Command placed = parseCommand("menu root 1 3825.2");
    EXPECT(placed.kind == Command::Kind::Menu && placed.word == "root" && placed.title == 1);
    EXPECT(placed.ticks == 344268000);
    EXPECT(parseCommand("menu chapter 99 0").ticks == 0);
    EXPECT(parseCommand("menu root 12 3819.673333333").ticks == 343770600);
    EXPECT(parseCommand("menu root 1 0.000005556").ticks == 1);
    EXPECT(parseCommand("menu audio 1 999999.999999999").ticks == 90000000000);
    for (const char *line : {"menu root 1", "menu root 0 5", "menu root 01 5", "menu root 100 5", "menu root 1 -5",
                             "menu root 1 nan", "menu root 1 inf", "menu root 1 0x10", "menu root 1 1e3",
                             "menu root 1 5.", "menu root 1 .5", "menu root 1 1.0000000001", "menu root 1 1234567",
                             "menu root 1 5 6", "menu root  1 5", "menu angle 1 5", "menu root 1 5 "}) {
        EXPECT(parseCommand(line).kind == Command::Kind::Invalid);
    }
}

static void parsesInputCommands()
{
    EXPECT(parseCommand("stop").kind == Command::Kind::Stop);
    const Command key = parseCommand("key enter");
    EXPECT(key.kind == Command::Kind::Key && key.word == "enter");
    const Command pointer = parseCommand("pointer 719 575");
    EXPECT(pointer.kind == Command::Kind::Pointer && pointer.x == 719 && pointer.y == 575);
    const Command activate = parseCommand("activate 0 1919");
    EXPECT(activate.kind == Command::Kind::Activate && activate.x == 0 && activate.y == 1919);
    for (const char *line : {"", "stop ", "key", "key escape", "key up down", "pointer 1", "pointer -1 2",
                             "pointer 12345 1", "activate 1 2 3", "ended", "ended 0", "ended 100", "ended 1 2"}) {
        EXPECT(parseCommand(line).kind == Command::Kind::Invalid);
    }
}

/* An "ended" command names the title the runtime reported; any other title, or no
 * playing title at all, is refused. */
static void endsOnlyThePlayingTitle()
{
    const Command ended = parseCommand("ended 2");
    EXPECT(ended.kind == Command::Kind::Ended && ended.title == 2);
    EXPECT(endsReportedTitle(ended, 2));
    EXPECT(!endsReportedTitle(ended, 1));
    EXPECT(!endsReportedTitle(ended, std::nullopt));
    EXPECT(!endsReportedTitle(parseCommand("menu root 2 1"), 2));
}

static void reportsTheTimeOfAFiniteStill()
{
    EXPECT(stillSeconds(10) == 10);
    EXPECT(stillSeconds(254) == 254);
    EXPECT(!stillSeconds(0xff).has_value());
    EXPECT(!stillSeconds(0xff + 10).has_value());
    EXPECT(stillSeconds(0) == 0);
    const PresentationFields still{4, "still", false, 720, 576, false, {7, 8}, 10};
    EXPECT(presentationMessage(still)
           == "{\"type\":\"presentation\",\"sequence\":4,\"mode\":\"still\",\"domain\":\"menu\",\"width\":720,"
              "\"height\":576,\"aspect\":\"4:3\",\"cells\":[7,8],\"stillSeconds\":10}");
    const PresentationFields loop{5, "loop", true, 720, 480, true, {9}, std::nullopt};
    EXPECT(presentationMessage(loop)
           == "{\"type\":\"presentation\",\"sequence\":5,\"mode\":\"loop\",\"domain\":\"title\",\"width\":720,"
              "\"height\":480,\"aspect\":\"16:9\",\"cells\":[9],\"stillSeconds\":null}");
}

/* Harry Potter Disc 1 chapter 17 starts at 3,819.666667 s of navigation time, which
 * is 3,823.486333 s of presentation time: 343,770,000 and 344,113,770 ticks. */
static void convertsNtscNavigationTimeToPresentationTime()
{
    EXPECT(presentationTicks(343770000, true) == 344113770);
    EXPECT(navigationTicks(344113770, true) == 343770000);
    EXPECT(navigationTicks(*parseCommand("menu root 1 3903.9").ticks, true) == 3900 * TicksPerSecond);
    EXPECT(presentationTicks(3003, true) == 3006 && navigationTicks(3003, true) == 3000);
    EXPECT(presentationTicks(343770000, false) == 343770000 && navigationTicks(343770000, false) == 343770000);
    for (std::int64_t ticks : {0LL, 1LL, 1499LL, 90000LL, 821880000LL}) {
        EXPECT(navigationTicks(presentationTicks(ticks, true), true) == ticks);
    }
}

/* Keys are program chain and cell. Cell 1 of chain 1 is the loop that waited. */
static void joinsCellsIntoPresentations()
{
    using Key = std::pair<int, int>;
    const auto sameChain = [](const Key &left, const Key &right) { return left.first == right.first; };
    const std::set<Key> settled = {{1, 1}};
    EXPECT(joinCell(settled, {}, Key{1, 1}, sameChain).join == CellJoin::Settle);
    EXPECT(joinCell(settled, {{2, 1}, {2, 2}}, Key{1, 1}, sameChain).join == CellJoin::Replay);
    const auto loop = joinCell({}, {{3, 1}, {3, 2}, {3, 3}}, Key{3, 2}, sameChain);
    EXPECT(loop.join == CellJoin::Loop && loop.repeat == 1);
    EXPECT(joinCell({}, {{3, 1}}, Key{4, 1}, sameChain).join == CellJoin::Close);
    EXPECT(joinCell({}, {{3, 1}}, Key{3, 2}, sameChain).join == CellJoin::Append);
    EXPECT(joinCell({}, {}, Key{3, 1}, sameChain).join == CellJoin::Append);
}

/* The loop's second cell has the buttons; its first is a lead-in without any. */
static void searchesALoopForItsButtonsOneRoundLong()
{
    using Key = std::pair<int, int>;
    const std::set<Key> loop = {{1, 1}, {1, 2}, {1, 3}};
    EXPECT(searchButtons(loop, Key{1, 1}, Key{1, 2}) == ButtonSearch::Continue);
    EXPECT(searchButtons(loop, Key{1, 1}, Key{1, 3}) == ButtonSearch::Continue);
    EXPECT(searchButtons(loop, Key{1, 1}, Key{1, 1}) == ButtonSearch::RoundEnded);
    EXPECT(searchButtons(loop, Key{1, 1}, Key{2, 1}) == ButtonSearch::LoopLeft);
}

/* Feeds a cell of distinct bytes to appendCellUnit unit by unit and returns the
 * sizes of the chunks it sends; the chunks joined must equal the cell. */
static std::vector<std::size_t> chunkSizes(std::size_t unitBytes, std::size_t units)
{
    std::string cell;
    std::uint32_t state = 1;
    for (std::size_t i = 0; i < unitBytes * units; ++i) {
        state = state * 1103515245U + 12345U;
        cell += static_cast<char>(state >> 24);
    }
    std::string chunk, joined;
    std::vector<std::size_t> sizes;
    const auto flush = [&] {
        sizes.push_back(chunk.size());
        joined += chunk;
        chunk.clear();
    };
    for (std::size_t offset = 0; offset < cell.size(); offset += unitBytes) {
        appendCellUnit(chunk, cell.data() + offset, unitBytes, flush);
    }
    if (!chunk.empty()) flush();
    EXPECT(joined == cell);
    return sizes;
}

static void splitsCellsIntoChunksOfWholeUnits()
{
    /* 170 Blu-ray aligned units of 6,144 bytes fit the limit; 171 do not. */
    EXPECT((chunkSizes(6144, 429) == std::vector<std::size_t>{170 * 6144, 170 * 6144, 89 * 6144}));
    /* 512 DVD packs of 2,048 bytes fill it exactly. */
    EXPECT((chunkSizes(2048, 1100) == std::vector<std::size_t>{CellChunkLimit, CellChunkLimit, 76 * 2048}));
}

static void findsAutoActionButtons()
{
    pci_t pci{};
    pci.hli.hl_gi.hli_ss = 1;
    pci.hli.hl_gi.btn_ns = 2;
    pci.hli.btnit[1].auto_action_mode = 1;
    EXPECT(!autoActivates(pci, 1));
    EXPECT(autoActivates(pci, 2));
    EXPECT(!autoActivates(pci, 3) && !autoActivates(pci, 0));
    pci.hli.hl_gi.hli_ss = 0;
    EXPECT(!autoActivates(pci, 2));
}

int main()
{
    decodesRunLengthFieldsAndControls();
    rejectsTruncatedUnits();
    assemblesUnitsAcrossPackets();
    findsPrivateStreamPayloads();
    convertsLimitedRangeColours();
    recoloursPixelsInsideTheSelectedButton();
    encodesRgbaPng();
    encodesTheActionColoursAsASecondImage();
    readsTheSelectAndActionColoursOfAButton();
    parsesMenuCommandsWithAndWithoutAPosition();
    parsesInputCommands();
    endsOnlyThePlayingTitle();
    reportsTheTimeOfAFiniteStill();
    convertsNtscNavigationTimeToPresentationTime();
    joinsCellsIntoPresentations();
    searchesALoopForItsButtonsOneRoundLong();
    splitsCellsIntoChunksOfWholeUnits();
    findsAutoActionButtons();
    if (failures) return EXIT_FAILURE;
    std::puts("menu checks passed");
    return EXIT_SUCCESS;
}
