#include "baander/client/app/reader_names.h"

#include "baander/client/library/gestures.h"
#include "baander/client/library/pointer_way.h"

#include <string>
#include <vector>

namespace baander::client {

std::shared_ptr<ReaderHabits> addReaderNames(Registry &names, Loop &loop, SignedInAccount &account, Storage &storage, Log &log)
{
    const auto habits = std::make_shared<ReaderHabits>(storage, log, account);
    names.addState("reader.lastSearches", loop, [habits] {
        Json words = Json::array();
        for (const std::string &one : habits->searches.words()) words.append(one);
        return Json::object({{"title", "Last searches"}, {"words", std::move(words)}, {"forgetText", "Forget these searches"}});
    }, habits->searches.changed);
    names.addAction("reader.forgetSearches", [habits](const NamedCall &) {
        habits->searches.forget();
        return NamedReply{};
    });
    names.addAction("reader.gestures", [](const NamedCall &call) {
        return NamedReply{.value = gesturesOn(call.parameters["kind"].string(), call.parameters["twoPages"].boolean())};
    });
    const auto way = std::make_shared<PointerWay>();
    names.addAction("reader.pointer", [way](const NamedCall &call) {
        const Json &given = call.parameters;
        const StagePoint at{.x = given["x"].number(), .y = given["y"].number()};
        const StageSize area{.width = given["width"].number(), .height = given["height"].number()};
        std::vector<PageCorner> corners;
        for (const Json &corner : given["corners"].items()) {
            corners.push_back({.page = static_cast<int>(corner["page"].integer()), .at = {.x = corner["x"].number(), .y = corner["y"].number()}});
        }
        const auto side = sideNear(at, area);
        const auto page = cornerNear(at, corners);
        return NamedReply{.value = Json::object({
            {"wakes", way->move(at, area, milliseconds(static_cast<std::int64_t>(given["time"].number())))},
            {"near", !side ? "" : *side == PageSide::Left ? "left" : "right"},
            {"corner", page ? Json(*page) : Json()},
        })};
    });
    names.addAction("reader.pointerLeft", [way](const NamedCall &) {
        way->leave();
        return NamedReply{};
    });
    return habits;
}

} // namespace baander::client
