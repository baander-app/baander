#include "../src/overlay.h"
#include "../src/spu.h"

#include <zlib.h>

#include <cstdio>
#include <cstdlib>
#include <string>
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

int main()
{
    decodesRunLengthFieldsAndControls();
    rejectsTruncatedUnits();
    assemblesUnitsAcrossPackets();
    findsPrivateStreamPayloads();
    convertsLimitedRangeColours();
    recoloursPixelsInsideTheSelectedButton();
    encodesRgbaPng();
    if (failures) return EXIT_FAILURE;
    std::puts("menu checks passed");
    return EXIT_SUCCESS;
}
