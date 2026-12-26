#pragma once

#include "baander_client.h"

#include <jni.h>

#include <cstdint>

namespace baander::jni {

/** The table whose functions call the client's `Callbacks`. The context is a global reference to it, which the core releases. */
baander_platform platformOf(jobject context);
baander_player playerOf(std::int32_t abilities);
baander_pin_hasher pinHasher();

} // namespace baander::jni
