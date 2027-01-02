#include "baander/client/library/page_paragraphs.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <cstddef>
#include <initializer_list>
#include <map>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

using namespace baander::client;

namespace {

/** That of an upright page. */
constexpr double kAspect = 0.75;

std::vector<std::string> split(std::string_view text)
{
    std::vector<std::string> words(1);
    for (const char letter : text) {
        if (letter == ' ') words.emplace_back();
        else words.back() += letter;
    }
    return words;
}

struct Written
{
    std::string text;
    /** The height of its lines. */
    int height = 100;
    /** Which of its words a search found, with the number of the find. */
    std::map<std::string, int> finds{};
};

/** A page with one paragraph below the other, in lines of five words. A word that ends with `~` goes on in the next one. */
std::vector<Paragraph> written(const std::vector<Written> &paragraphs)
{
    std::vector<PageWord> words;
    int top = 2000;
    int line = 0;
    int block = 0;
    for (const Written &one : paragraphs) {
        int index = 0;
        for (std::string word : split(one.text)) {
            if (index % 5 == 0) {
                ++line;
                top += one.height;
            }
            const bool continues = word.ends_with('~');
            if (continues) word.pop_back();
            const auto find = one.finds.find(word);
            const int left = index % 5 * 1000;
            words.push_back({.text = word, .box = {left, top, left + 900, top + one.height}, .line = line, .block = block, .continues = continues,
                             .match = find == one.finds.end() ? 0 : find->second});
            ++index;
        }
        top += one.height;
        ++block;
    }
    return paragraphsOf(pageText(std::move(words)), kAspect);
}

std::vector<bool> headlines(const std::vector<Written> &paragraphs)
{
    std::vector<bool> found;
    for (const Paragraph &one : written(paragraphs)) found.push_back(one.isHeadline);
    return found;
}

const std::string kBody = "Ghita reads the first page aloud, and the hall is so still that one hears the rope at the quay.";

/** A line of words on the page: where it begins, and how high and wide it is. */
struct Placed
{
    std::string text;
    int left = 0;
    int top = 0;
    int height = 100;
    /** That of each word. Without one a letter has half the height of the line. */
    int width = 0;
    /** The paragraph that it belongs to. Without one it is its own. */
    int block = -1;
};

using Lines = std::vector<Placed>;

Lines operator+(Lines one, const Lines &other)
{
    one.insert(one.end(), other.begin(), other.end());
    return one;
}

/** The paragraphs of these lines as text, a headline with `# ` before it. */
std::vector<std::string> laidOut(const Lines &lines)
{
    std::vector<PageWord> words;
    for (std::size_t line = 0; line < lines.size(); ++line) {
        const Placed &one = lines[line];
        const auto ofLetters = [&one](std::size_t count) { return static_cast<int>(static_cast<double>(count) * one.height * 0.5 / kAspect); };
        int from = one.left;
        for (const std::string &word : split(one.text)) {
            words.push_back({.text = word, .box = {from, one.top, from + (one.width > 0 ? one.width : ofLetters(word.size())), one.top + one.height},
                             .line = static_cast<int>(line), .block = one.block >= 0 ? one.block : 100 + static_cast<int>(line)});
            if (one.width == 0) from += ofLetters(word.size() + 1);
        }
    }
    std::vector<std::string> texts;
    for (const Paragraph &one : paragraphsOf(pageText(std::move(words)), kAspect)) {
        texts.emplace_back(one.isHeadline ? "# " : "");
        for (const TextPiece &piece : one.pieces) texts.back() += piece.text;
    }
    return texts;
}

/** A paragraph of lines below each other. */
Lines paragraph(int left, int top, int block, const std::vector<std::string> &texts)
{
    Lines lines;
    for (const std::string &text : texts) {
        lines.push_back({.text = text, .left = left, .top = top, .block = block});
        top += 120;
    }
    return lines;
}

const Lines kLeft = paragraph(500, 2000, 1, {"Ghita reads the first page aloud.", "The hall is so still that one", "hears the rope at the quay."});
const Lines kRight = paragraph(5000, 2000, 2, {"Ove kept every letter to the", "paper in a box of tin, and now", "they lie open on the table."});

std::vector<std::string> beginnings(const Lines &lines)
{
    std::vector<std::string> begun;
    for (const std::string &text : laidOut(lines)) begun.push_back(text.substr(0, 6));
    return begun;
}

} // namespace

TEST_CASE("the headlines of a page are the short paragraphs in plainly larger letters")
{
    CHECK(headlines({{.text = "The harbour reads again", .height = 300}, {.text = kBody}, {.text = kBody}}) == std::vector{true, false, false});
    // An introduction or the words of a scan hardly differ.
    CHECK(headlines({{.text = "The harbour reads again", .height = 125}, {.text = kBody}, {.text = "A winter of repairs", .height = 80}}) == std::vector{false, false, false});
    // Large letters that run on are a quotation.
    const std::string twice = kBody + ' ' + kBody;
    CHECK(headlines({{.text = kBody}, {.text = kBody}, {.text = twice, .height = 180}, {.text = twice + ' ' + twice}}) == std::vector{false, false, false, false});
    // On a page whose words are all as large there are none.
    CHECK(headlines({{.text = "Rye bread", .height = 500}, {.text = "Every morning at the quay", .height = 500}}) == std::vector{false, false});
}

TEST_CASE("the words of a paragraph close the lines and the divided words, and keep the finds of a search apart")
{
    CHECK(written({{.text = "The harbour opens its libra~ ry again"}}).front().pieces == std::vector<TextPiece>{{.text = "The harbour opens its library again"}});
    const auto found = written({{.text = "The harbour library opens the har~ bour", .finds = {{"harbour", 1}, {"library", 1}, {"har", 2}, {"bour", 2}}}});
    CHECK(found.front().pieces == std::vector<TextPiece>{{.text = "The "}, {.text = "harbour library", .match = 1}, {.text = " opens the "}, {.text = "harbour", .match = 2}});
}

TEST_CASE("an initial over several lines begins the word beside it, wherever the file has it")
{
    const auto read = laidOut(paragraph(700, 2000, 1, {"ver the winter the library had", "been closed, and now it opens."}) + kRight + Lines{{.text = "O", .left = 500, .top = 1990, .height = 240}});
    REQUIRE(read.size() == 2);
    CHECK(read[0] == "Over the winter the library had been closed, and now it opens.");
    CHECK(read[1].starts_with("Ove kept"));
    // Far from every line it is a letter on its own, at the end.
    CHECK(laidOut(kLeft + kRight + Lines{{.text = "O", .left = 8000, .top = 6000, .height = 240}}).back() == "O");
}

TEST_CASE("an initial keeps its space where it is a word itself and a capital or a number follows")
{
    const auto begun = [](const std::string &text) {
        return laidOut(Lines{{.text = "I", .left = 500, .top = 1990, .height = 240}} + paragraph(700, 2000, 1, {text, "and the hall was full again."}) + kRight).front();
    };
    CHECK(begun("1926 the library opened").starts_with("I 1926 the library"));
    CHECK(begun("Aarhus the library opened").starts_with("I Aarhus the library"));
    CHECK(begun("NDEN the library opened").starts_with("INDEN the library"));
}

TEST_CASE("an initial is given back to its word in one line as well")
{
    std::vector<PageWord> words;
    const auto add = [&words](const char *text, int left, int top, int height, int line) {
        words.push_back({.text = text, .box = {left, top, left + 200, top + height}, .line = line, .block = 0});
    };
    add("T", 500, 1990, 240, 0);
    add("he", 720, 2000, 100, 0);
    int left = 500;
    for (const char *const word : {"old", "card", "still", "opens", "it."}) {
        add(word, left, 2120, 100, 1);
        left += 250;
    }
    CHECK(paragraphsOf(pageText(words), kAspect).front().pieces == std::vector<TextPiece>{{.text = "The old card still opens it."}});
}

TEST_CASE("the running head and the number of the page are left out of its text")
{
    const Placed head{.text = "Reading / January", .left = 500, .top = 400, .height = 70};
    const Placed foot{.text = "20 | SAMPLE WEEKLY 2027", .left = 500, .top = 9700, .height = 70};
    CHECK(laidOut(Lines{head} + kLeft + Lines{foot} + kRight) == std::vector<std::string>{
        "Ghita reads the first page aloud. The hall is so still that one hears the rope at the quay.",
        "Ove kept every letter to the paper in a box of tin, and now they lie open on the table.",
    });
    CHECK(laidOut({head, foot}).empty());

    // A headline at the top, a list, a caption at the foot and the end of a column stay.
    CHECK(laidOut(Lines{{.text = "The quay", .left = 500, .top = 400, .height = 300}} + kLeft + kRight).front() == "# The quay");
    Lines list;
    for (const char *const text : {"Maps", "Letters", "Plans", "Songs"}) list.push_back({.text = text, .left = 500 + 1500 * static_cast<int>(list.size()), .top = 400});
    CHECK(laidOut(list + kLeft + kRight).size() == 6);
    CHECK(std::ranges::contains(laidOut(kLeft + kRight + Lines{{.text = "The old reading room", .left = 500, .top = 9700}}), std::string("The old reading room")));
    CHECK(laidOut(kLeft + paragraph(5000, 9300, 2, {"and they lie open on the long", "table beside the maps."})).back().ends_with("table beside the maps."));
}

TEST_CASE("what reads up the page stands behind the text and is no headline, and letters that are strewn over it are gathered")
{
    CHECK(laidOut(Lines{{.text = "Photo: Ove Sprogøe", .left = 9700, .top = 2000, .height = 1500, .width = 80}} + kLeft + kRight).back() == "Photo: Ove Sprogøe");
    const auto letter = [](const char *text, int index) { return Lines{{.text = text, .left = 800 + index * 2000, .top = 1000 + index * 90, .height = 400}}; };
    CHECK(laidOut(letter("Q", 0) + letter("U", 1) + kLeft + letter("A", 2) + kRight + letter("Y", 3)).back() == "Q U A Y");
}

TEST_CASE("the paragraphs go down a column before the next one, also where the file has a part of it at its end")
{
    const Lines below = paragraph(500, 2450, 3, {"The old hall has rye bread and", "herring for everybody."});
    const Lines last = paragraph(500, 2750, 4, {"It stays open until nine."});
    CHECK(beginnings(kLeft + last + kRight + below) == std::vector<std::string>{"Ghita ", "The ol", "It sta", "Ove ke"});
    // Where nothing tells better, the order is that of the file.
    CHECK(beginnings(kRight + paragraph(500, 6000, 3, {"My old card still opens it."}) + kLeft) == std::vector<std::string>{"Ove ke", "My old", "Ghita "});
}

TEST_CASE("a sentence that goes on in the next column is one paragraph")
{
    CHECK(laidOut(paragraph(500, 2000, 1, {"Ghita has known the house", "since it was a"}) + paragraph(5000, 2000, 2, {"shed for nets, and she", "still has her old card."}))
          == std::vector<std::string>{"Ghita has known the house since it was a shed for nets, and she still has her old card."});
}
