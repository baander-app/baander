#pragma once

#include "core/bridge/convert.h"

#include "baander/client/members/member_done.h"

#include <QString>

#include <functional>
#include <memory>
#include <utility>

namespace baander::core {

/** Gets a text for the listener after a failure. */
using MemberDone = std::function<void(bool ok, const QString &error)>;

/** The callback as the core calls it. Only the first call counts, so that an adapter may answer before the core does. */
inline client::MemberDone memberDoneToCore(MemberDone done)
{
    return [waiting = std::make_shared<MemberDone>(std::move(done))](const std::optional<client::Failure> &failure) {
        if (const MemberDone done = std::exchange(*waiting, nullptr)) done(!failure, failure ? toQt(failure->message) : QString());
    };
}

} // namespace baander::core
