#pragma once

#include "baander/client/app/book_names.h"
#include "baander/client/app/favorite_names.h"

#include "app/names_fixture.h"
#include "app/signed_in_member.h"
#include "support/fake_files.h"
#include "support/fake_storage.h"
#include "support/print.h"

#include <memory>
#include <optional>
#include <string>
#include <utility>
#include <vector>

namespace baander::client::test {

/** The names of books, with a book of two chapters. A test plays the engine, which hears commands and tells events. */
struct BookFixture : NamesFixture
{
    BookFixture() : NamesFixture([](Registry &, Loop &, ApiClient &, LiveUpdates &) {}) { addBooks(); }

    /** The app has ended and begins again, with what the storage has kept. */
    void restart()
    {
        calls.clear();
        names = {};
        for (std::size_t i = 0; i < http.count(); ++i) http.at(i).cancelled = !http.at(i).finished;
        addBooks();
    }
    void addBooks()
    {
        const auto favorites = std::make_shared<Favorites>(clock.loop, api);
        addFavoriteNames(names, clock.loop, api, live, favorites);
        addBookNames(names, clock.loop, member, live, storage, log, favorites, addReaderNames(names, clock.loop, member, storage, log));
    }

    static Json json(const std::string &text)
    {
        const auto value = Json::parse(text);
        REQUIRE_MESSAGE(value, text);
        return *value;
    }

    /** Sections of 1000, 2000 and 1000 characters, with chapters at the second and in its middle. */
    std::string book() const
    {
        const auto length = [this](int characters) { return std::to_string(isOfPictures ? 1 : characters); };
        return R"({"publicId": "fyr", "title": "Fyrmesteren", "authors": ["Ghita Nørby"], "language": "da", "state": ")" + state + R"(", "coverUrl": "/api/images/c/file",
            "loved": false, "rightToLeft": )" + rightToLeft + R"(, "revision": ")" + revision + R"(", "canDownload": true,
            "sections": [{"length": )" + length(beginning) + R"(, "linear": true, "size": null, "side": null}, {"length": )" + length(2000) + R"(, "linear": true, "size": null, "side": null},
                         {"length": )" + length(1000) + R"(, "linear": )" + (isLastLinked ? "false" : "true") + R"(, "size": [600, 800], "side": "left"}],
            "chapters": [{"title": "Nordvejen", "depth": 0, "place": {"section": 2, "character": 0}},
                         {"title": "Broen", "depth": 1, "place": {"section": 2, "character": 1000}}],
            "backMatter": )" + backMatter + R"(, "series": )" + series + R"(, "libraryPublicId": "shelf",
            "reading": {"progress": 0.3, "readAt": null, "updatedAt": )" + updatedAt + R"(, "place": )" + place + "}}";
    }

    /** The reader with the book and its files, before the engine is there. */
    std::unique_ptr<Watch> load(const std::string &parameters = R"({"bookId": "fyr", "address": "baander-book://view/"})")
    {
        auto reader = watch("books.reader", parameters.c_str());
        CHECK(reader->value()["status"] == Json("opening"));
        answer("GET /api/books/fyr", book());
        answer(kMarks, marks);
        return reader;
    }
    void giveFiles(const std::string &folder = "first")
    {
        answer(kFiles, R"({"url": "/api/books/files/fyr/)" + folder + R"(/", "expiresAt": "2099-01-01T12:00:00+00:00", "revision": ")" + revision + R"("})");
    }
    /** The same with the pages of the first look in sight. */
    std::unique_ptr<Watch> open(const std::string &parameters = R"({"bookId": "fyr", "address": "baander-book://view/"})")
    {
        auto reader = load(parameters);
        giveFiles();
        CHECK(reader->value()["status"] == Json("reading"));
        hear(R"({"type": "ready"})");
        opened = command("open");
        see("open", 2, 200, 700);
        return reader;
    }

    /** Tells an event of the engine. */
    void hear(const std::string &event)
    {
        call("books.hear", (R"({"event": )" + event + "}").c_str());
        REQUIRE(answers.back());
    }
    /** What the core has asked of the engine since the last time. */
    std::vector<Json> commands()
    {
        call("books.takeCommands", "{}");
        REQUIRE(answers.back());
        return answers.back()->value.items();
    }
    /** The last command of a type, and null without one. */
    Json command(std::string_view type)
    {
        Json last;
        for (const Json &one : commands()) {
            if (one["type"].string() == type) last = one;
        }
        return last;
    }
    /** The engine shows one page with these characters of a section, and holds on to one of them, or does not say so. */
    void see(const char *by, int section, int start, int end, std::optional<int> held = std::nullopt)
    {
        const auto place = [&](int character) { return R"({"section": )" + std::to_string(section) + R"(, "character": )" + std::to_string(character) + "}"; };
        const int before = section == 1 ? 0 : section == 2 ? 1000 : 3000;
        const std::string chapter = section == 1 ? "null" : section == 2 && held.value_or(start) < 1000 ? "0" : "1";
        hear(R"({"type": "place", "by": ")" + std::string(by) + R"(", "start": )" + place(start) + R"(, "end": )" + place(end)
             + (held ? R"(, "held": )" + place(*held) : std::string()) + R"(, "share": {"start": )"
             + std::to_string((before + start) / 4000.0) + R"(, "end": )" + std::to_string((before + end) / 4000.0) + R"(}, "chapter": )" + chapter
             + R"(, "pages": [{"start": )" + place(start) + R"(, "end": )" + place(end)
             + R"(, "box": {"left": 100, "top": 0, "width": 600, "height": 800}, "text": "Det blæste."}], "around": {"before": "", "after": ""}})");
    }
    /** The same with two pages side by side, which meet at a character. */
    void seePair(const char *by, int section, int start, int middle, int end, std::optional<int> held = std::nullopt)
    {
        const auto place = [&](int character) { return R"({"section": )" + std::to_string(section) + R"(, "character": )" + std::to_string(character) + "}"; };
        hear(R"({"type": "place", "by": ")" + std::string(by) + R"(", "start": )" + place(start) + R"(, "end": )" + place(end) + R"(, "held": )" + place(held.value_or(start))
             + R"(, "share": {"start": 0.3, "end": 0.4}, "chapter": 0, "pages": [{"start": )" + place(start) + R"(, "end": )" + place(middle)
             + R"(, "box": {"left": 0, "top": 0, "width": 500, "height": 800}, "text": "Det blæste."}, {"start": )" + place(middle) + R"(, "end": )" + place(end)
             + R"(, "box": {"left": 500, "top": 0, "width": 500, "height": 800}, "text": "Ghita gik."}], "around": {"before": "", "after": ""}})");
    }
    void select(int start, int end, const char *text = "Det blæste", const char *more = R"("settled": true, "asked": false)")
    {
        hear(R"({"type": "selection", "selected": {"section": 2, "start": )" + std::to_string(start) + R"(, "end": )" + std::to_string(end) + R"(, "text": ")" + text
             + R"(", "box": {"left": 120, "top": 80, "width": 90, "height": 24}, "hand": "mouse", )" + more + "}}");
    }
    /** What the reader says when it asks for an operation. */
    const NamedReply &act(std::string_view name, const char *parameters = "{}")
    {
        call(name, parameters);
        REQUIRE_FALSE(answers.empty());
        REQUIRE(answers.back());
        return *answers.back();
    }
    Json position() { return asked("PUT /api/books/fyr/position").json(); }
    /** Whether a place is on its way to the server within the next seconds. */
    bool reports()
    {
        clock.advance(std::chrono::seconds(2));
        for (const std::string &request : asking()) {
            if (request == "PUT /api/books/fyr/position") return true;
        }
        return false;
    }

    static constexpr const char *kMarks = "GET /api/books/fyr/marks";
    static constexpr const char *kFiles = "GET /api/books/fyr/files";

    std::string state = "readable";
    std::string rightToLeft = "false";
    std::string revision = "5f0c";
    std::string place = R"({"section": 2, "character": 200})";
    /** When the server heard of that place. */
    std::string updatedAt = "null";
    std::string marks = "[]";
    std::string backMatter = "null";
    std::string series = "null";
    /** The characters of the first section, which is a picture with one. */
    int beginning = 1000;
    /** Whether only a link leads to the last section. */
    bool isLastLinked = false;
    /** Each section has one character, as one with a picture alone. */
    bool isOfPictures = false;
    /** The command that has opened the book. */
    Json opened;
    SignedInMember member{api};
    FakeStorage storage;
    FakeLog log;
};

} // namespace baander::client::test
