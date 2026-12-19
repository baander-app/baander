#include "core/platform_key_store.h"

#if defined(Q_OS_MACOS)
#include "core/keychain_key_storage.h"
#elif defined(Q_OS_WIN)
#include "core/wincred_key_storage.h"
#endif

namespace baander::core {

std::unique_ptr<KeyStore> createPlatformKeyStore()
{
#if defined(Q_OS_MACOS)
    return std::make_unique<KeychainKeyStorage>();
#elif defined(Q_OS_WIN)
    return std::make_unique<WinCredKeyStorage>();
#else
    return nullptr;
#endif
}

} // namespace baander::core
