#include "core/wincred_key_storage.h"

#include "core/ed25519_key.h"

#include <QByteArray>
#include <QString>
#include <QUuid>

#if defined(Q_OS_WIN)

#ifndef NOMINMAX
#define NOMINMAX
#endif
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>
#include <wincred.h>

#include <string>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

QString winError(DWORD code)
{
    wchar_t *buffer = nullptr;
    const DWORD length = FormatMessageW(
        FORMAT_MESSAGE_ALLOCATE_BUFFER | FORMAT_MESSAGE_FROM_SYSTEM | FORMAT_MESSAGE_IGNORE_INSERTS,
        nullptr, code, MAKELANGID(LANG_NEUTRAL, SUBLANG_DEFAULT),
        reinterpret_cast<LPWSTR>(&buffer), 0, nullptr);
    QString message;
    if (length > 0 && buffer != nullptr) {
        message = QString::fromWCharArray(buffer, static_cast<qsizetype>(length)).trimmed();
    }
    if (buffer != nullptr) LocalFree(buffer);
    if (!message.isEmpty()) return message;
    return QStringLiteral("Win32 error %1").arg(code);
}

} // namespace

WinCredKeyStorage::WinCredKeyStorage(QString targetPrefix)
    : targetPrefix_(targetPrefix.isEmpty()
                        ? qEnvironmentVariable("BAANDER_WINCRED_PREFIX",
                                               QStringLiteral("app.baander.dpop"))
                        : std::move(targetPrefix))
{
    if (targetPrefix_.isEmpty()) targetPrefix_ = QStringLiteral("app.baander.dpop");
    while (targetPrefix_.endsWith(QLatin1Char('/'))) targetPrefix_.chop(1);
}

KeyBackend WinCredKeyStorage::backend() const
{
    return KeyBackend::WinCred;
}

QString WinCredKeyStorage::targetName(const QString &keyId) const
{
    return targetPrefix_ + QLatin1Char('/') + keyId;
}

bool WinCredKeyStorage::isAvailable(QString *detail) const
{
    const std::wstring target = targetName(
        QStringLiteral("__probe__") + QUuid::createUuid().toString(QUuid::WithoutBraces)).toStdWString();
    std::wstring userName = L"baander";
    QByteArray probeBlob(1, '\0');
    CREDENTIALW credential{};
    credential.Type = CRED_TYPE_GENERIC;
    credential.TargetName = const_cast<wchar_t *>(target.c_str());
    credential.UserName = const_cast<wchar_t *>(userName.c_str());
    credential.CredentialBlobSize = static_cast<DWORD>(probeBlob.size());
    credential.CredentialBlob = reinterpret_cast<LPBYTE>(probeBlob.data());
    credential.Persist = CRED_PERSIST_LOCAL_MACHINE;
    if (!CredWriteW(&credential, 0)) {
        const DWORD code = GetLastError();
        if (detail != nullptr) {
            *detail = QStringLiteral("Windows Credential Manager unavailable: %1").arg(winError(code));
        }
        return false;
    }
    CredDeleteW(target.c_str(), CRED_TYPE_GENERIC, 0);
    return true;
}

std::shared_ptr<DpopKey> WinCredKeyStorage::create(const QString &keyId, QString *error)
{
    if (keyId.isEmpty()) {
        setError(error, QStringLiteral("A key id is required."));
        return nullptr;
    }
    const auto key = Ed25519DpopKey::generate(KeyBackend::WinCred, error);
    if (!key) return nullptr;
    const QByteArray der = key->pkcs8Der(error);
    if (der.isEmpty()) return nullptr;
    if (der.size() > CRED_MAX_CREDENTIAL_BLOB_SIZE) {
        setError(error, QStringLiteral("The encoded DPoP key is too large for Windows Credential Manager."));
        return nullptr;
    }

    std::wstring target = targetName(keyId).toStdWString();
    std::wstring userName = L"baander";
    QByteArray blob = der;
    CREDENTIALW credential{};
    credential.Type = CRED_TYPE_GENERIC;
    credential.TargetName = target.data();
    credential.UserName = userName.data();
    credential.CredentialBlobSize = static_cast<DWORD>(blob.size());
    credential.CredentialBlob = reinterpret_cast<LPBYTE>(blob.data());
    credential.Persist = CRED_PERSIST_LOCAL_MACHINE;
    if (!CredWriteW(&credential, 0)) {
        setError(error, QStringLiteral("Could not store the key in Windows Credential Manager: %1")
                            .arg(winError(GetLastError())));
        return nullptr;
    }
    return key;
}

std::shared_ptr<DpopKey> WinCredKeyStorage::load(const QString &keyId, QString *error)
{
    if (keyId.isEmpty()) {
        setError(error, QStringLiteral("A key id is required."));
        return nullptr;
    }
    std::wstring target = targetName(keyId).toStdWString();
    PCREDENTIALW credential = nullptr;
    if (!CredReadW(target.c_str(), CRED_TYPE_GENERIC, 0, &credential) || credential == nullptr) {
        const DWORD code = GetLastError();
        if (code == ERROR_NOT_FOUND) {
            setError(error, QStringLiteral("No Credential Manager key exists for this id."));
        } else {
            setError(error, QStringLiteral("Could not load the key from Windows Credential Manager: %1")
                                .arg(winError(code)));
        }
        return nullptr;
    }
    QByteArray der;
    if (credential->CredentialBlob != nullptr && credential->CredentialBlobSize > 0) {
        der = QByteArray(reinterpret_cast<const char *>(credential->CredentialBlob),
                         static_cast<qsizetype>(credential->CredentialBlobSize));
    }
    CredFree(credential);
    if (der.isEmpty()) {
        setError(error, QStringLiteral("The Windows Credential Manager item did not hold key data."));
        return nullptr;
    }
    return Ed25519DpopKey::fromPkcs8Der(der, KeyBackend::WinCred, error);
}

bool WinCredKeyStorage::remove(const QString &keyId, QString *error)
{
    if (keyId.isEmpty()) {
        setError(error, QStringLiteral("A key id is required."));
        return false;
    }
    std::wstring target = targetName(keyId).toStdWString();
    if (CredDeleteW(target.c_str(), CRED_TYPE_GENERIC, 0)) return true;
    const DWORD code = GetLastError();
    if (code == ERROR_NOT_FOUND) return true;
    setError(error, QStringLiteral("Could not remove the key from Windows Credential Manager: %1")
                        .arg(winError(code)));
    return false;
}

bool WinCredKeyStorage::contains(const QString &keyId) const
{
    if (keyId.isEmpty()) return false;
    std::wstring target = targetName(keyId).toStdWString();
    PCREDENTIALW credential = nullptr;
    if (!CredReadW(target.c_str(), CRED_TYPE_GENERIC, 0, &credential)) return false;
    if (credential != nullptr) CredFree(credential);
    return true;
}

} // namespace baander::core

#endif // Q_OS_WIN
