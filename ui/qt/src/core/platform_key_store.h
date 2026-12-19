#pragma once

#include "core/key_store.h"

#include <memory>

namespace baander::core {

/**
 * Creates the platform-native DPoP key store: macOS Keychain on Apple platforms,
 * Windows Credential Manager on Windows, and null elsewhere (Linux uses TPM 2.0 or files).
 */
std::unique_ptr<KeyStore> createPlatformKeyStore();

} // namespace baander::core
