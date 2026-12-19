#pragma once

#include "qualify.h"

#include <memory>

namespace baander::qualify {

std::shared_ptr<HdrProbe> makeSystemHdrProbe();
std::shared_ptr<DecodeProbe> makeSystemDecodeProbe();
std::shared_ptr<PassthroughProbe> makeSystemPassthroughProbe();
std::shared_ptr<BitPerfectProbe> makeSystemBitPerfectProbe();
std::shared_ptr<CecProbe> makeSystemCecProbe();
std::shared_ptr<GamepadProbe> makeSystemGamepadProbe();
std::shared_ptr<TpmProbe> makeSystemTpmProbe();
std::shared_ptr<KioskProbe> makeSystemKioskProbe();

} // namespace baander::qualify
