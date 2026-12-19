#include "core/key_store.h"

#include <QStringView>

namespace baander::core {

QString keyBackendName(KeyBackend backend)
{
    switch (backend) {
    case KeyBackend::Tpm:
        return QStringLiteral("tpm2");
    case KeyBackend::File:
        return QStringLiteral("file");
    case KeyBackend::Keychain:
        return QStringLiteral("macos-keychain");
    case KeyBackend::WinCred:
        return QStringLiteral("windows-credential-manager");
    }
    return QStringLiteral("file");
}

std::optional<KeyBackend> keyBackendFromName(const QString &name)
{
    const QString value = name.trimmed().toLower();
    if (value.isEmpty()) return std::nullopt;
    if (value == QStringLiteral("tpm") || value == QStringLiteral("tpm2")
        || value == QStringLiteral("tpm2-tss")) {
        return KeyBackend::Tpm;
    }
    if (value == QStringLiteral("file") || value == QStringLiteral("files")) {
        return KeyBackend::File;
    }
    if (value == QStringLiteral("keychain") || value == QStringLiteral("macos-keychain")
        || value == QStringLiteral("keychain-key-storage")) {
        return KeyBackend::Keychain;
    }
    if (value == QStringLiteral("wincred") || value == QStringLiteral("windows-credential-manager")
        || value == QStringLiteral("credential-manager")) {
        return KeyBackend::WinCred;
    }
    return std::nullopt;
}

} // namespace baander::core
