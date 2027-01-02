#include "baander/client/library/book_view.h"

#include "app/signed_in_member.h"
#include "support/fake_storage.h"
#include "support/live_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

struct Fixture : test::LiveFixture
{
    test::SignedInMember member{api};
    test::FakeStorage storage;
    test::FakeLog log;
    BookViews views{storage, log, member};
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "each account keeps its own view, which outlives the app")
{
    int told = 0;
    const Connection watch = views.changed.connect([&told] { ++told; });
    CHECK(views.choose(*Json::parse(R"({"pages": "scroll", "size": 150, "margins": "wide", "lines": "wider", "simple": true, "typeface": "serif", "paper": "warm"})")));
    CHECK(views.choose(*Json::parse(R"({"size": 150})")));
    CHECK(told == 1);

    member.become("user_ove");
    CHECK(views.chosen() == BookView());
    member.become("user_anna");
    BookViews again(storage, log, member);
    CHECK(toJson(again.chosen()) == *Json::parse(
        R"({"pages": "scroll", "size": 150, "margins": "wide", "lines": "wider", "simple": true, "typeface": "serif", "paper": "warm", "panel": "contents"})"));
}

TEST_CASE_FIXTURE(Fixture, "the text begins in the size of the device, until the member has chosen a view")
{
    const auto sizeOn = [&](int percent) {
        views.setSystemSize(percent);
        return views.chosen().size;
    };
    CHECK(sizeOn(130) == 125);
    CHECK(sizeOn(85) == 80);
    CHECK(sizeOn(500) == 300);
    CHECK(sizeOn(100) == 100);
    CHECK(sizeOn(180) == 175);
    CHECK(bookSizeSteps(views.chosen()).at(2)["size"] == Json(100));

    // Any choice keeps the view as it was on the screen then.
    CHECK(views.choose(*Json::parse(R"({"paper": "warm"})")));
    CHECK(sizeOn(300) == 175);
    member.become("user_ove");
    CHECK(sizeOn(300) == 300);
    BookViews again(storage, log, member);
    member.become("user_anna");
    again.setSystemSize(300);
    CHECK(again.chosen().size == 175);
}

TEST_CASE_FIXTURE(Fixture, "a value that is no choice changes nothing")
{
    for (const char *given : {R"({"size": 115})", R"({"size": 110, "pages": "three"})", R"({"simple": "yes"})", R"({"paper": "blue"})", R"({"typeface": "gothic"})", R"({"lines": 2})"}) {
        CAPTURE(given);
        CHECK_FALSE(views.choose(*Json::parse(given)));
        CHECK(views.chosen() == BookView());
    }
}

TEST_CASE_FIXTURE(Fixture, "a typeface makes simple text, and the one as printed leads back and is not kept in its place")
{
    CHECK(views.choose(*Json::parse(R"({"typeface": "serif"})")));
    CHECK(views.chosen().isSimple);
    CHECK(views.choose(*Json::parse(R"({"typeface": "printed"})")));
    CHECK_FALSE(views.chosen().isSimple);
    CHECK(views.chosen().typeface == BookTypeface::Serif);

    // What the device has kept is no choice of a typeface.
    BookViews again(storage, log, member);
    CHECK_FALSE(again.chosen().isSimple);
    CHECK(again.chosen().typeface == BookTypeface::Serif);
}

TEST_CASE("the engine gets the view in its own words")
{
    BookView view;
    CHECK(engineLook(view, {}) == *Json::parse(
        R"({"flow": "pages", "pages": "fitting", "size": 18, "margins": "normal", "lines": "printed", "paper": "printed", "simple": false})"));
    view.pages = BookPages::Scroll;
    view.size = 150;
    const Json look = engineLook(view, {.simpleFont = "Geist, sans-serif", .still = true, .roomBelow = 72});
    CHECK(look["flow"] == Json("scroll"));
    CHECK(look["size"] == Json(27));
    CHECK(look["simpleFont"] == Json("Geist, sans-serif"));
    CHECK(look["still"] == Json(true));
    CHECK(look["roomBelow"] == Json(72));
}

TEST_CASE("simple text has the typefaces that the app brings, and the fonts of the interface for what they lack")
{
    const BookStage both{.simpleFont = "Geist, sans-serif", .typefaces = *Json::parse(R"({"serif": "\"Literata\"", "readable": "\"Atkinson Hyperlegible Next\""})")};
    BookView view;
    CHECK(bookViewChoices(both)["typeface"] == *Json::parse(R"([{"value": "printed", "label": "As printed"}, {"value": "sans", "label": "Sans-serif"},
        {"value": "serif", "label": "Serif"}, {"value": "readable", "label": "Easy to read"}])"));
    CHECK(shownBookView(view, both)["typeface"] == Json("printed"));
    view.isSimple = true;
    CHECK(shownBookView(view, both)["typeface"] == Json("sans"));
    CHECK(engineLook(view, both)["simpleFont"] == Json("Geist, sans-serif"));
    view.typeface = BookTypeface::Serif;
    CHECK(engineLook(view, both)["simpleFont"] == Json("\"Literata\", Geist, sans-serif"));
    CHECK(engineLook(view, both)["simpleSpacing"].isNull());
    view.typeface = BookTypeface::Readable;
    CHECK(engineLook(view, both)["simpleFont"] == Json("\"Atkinson Hyperlegible Next\", Geist, sans-serif"));
    CHECK(engineLook(view, both)["simpleSpacing"] == *Json::parse(R"({"letters": 0.05, "words": 0.18})"));

    CHECK(shownBookView(view, both)["typeface"] == Json("readable"));

    // An app without them has its own font for what was chosen elsewhere.
    const BookStage plain{.simpleFont = "Geist, sans-serif"};
    CHECK(bookViewChoices(plain)["typeface"].size() == 2);
    CHECK(shownBookView(view, plain)["typeface"] == Json("sans"));
    CHECK(engineLook(view, plain)["simpleFont"] == Json("Geist, sans-serif"));
    CHECK(engineLook(view, plain)["simpleSpacing"].isNull());
}

TEST_CASE("the size goes from step to step and ends at both sides")
{
    BookView view;
    CHECK(nextBookSize(view, 1) == 110);
    CHECK(nextBookSize(view, -1) == 90);
    view.size = 300;
    CHECK(nextBookSize(view, 1) == 300);
    CHECK(bookSizeSteps(view).at(0)["possible"] == Json(false));
    CHECK(bookSizeSteps(view).at(1)["size"] == Json(250));
    CHECK(bookSizeSteps(view).at(2)["size"] == Json(100));
    view.size = 70;
    CHECK(nextBookSize(view, -1) == 70);
}
