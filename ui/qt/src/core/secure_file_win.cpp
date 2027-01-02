#include "core/secure_file.h"

#include "core/win_error.h"

#include <QDir>
#include <QFileInfo>
#include <QScopeGuard>
#include <QUuid>

#ifndef NOMINMAX
#define NOMINMAX
#endif
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>

#include <aclapi.h>

#include <algorithm>
#include <limits>
#include <vector>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

const wchar_t *wide(const QString &text)
{
    return reinterpret_cast<const wchar_t *>(text.utf16());
}

/** The TOKEN_USER of this process, or nothing. */
std::vector<BYTE> currentUser()
{
    HANDLE token = nullptr;
    if (!OpenProcessToken(GetCurrentProcess(), TOKEN_QUERY, &token)) return {};
    const auto closeToken = qScopeGuard([token] { CloseHandle(token); });
    DWORD size = 0;
    GetTokenInformation(token, TokenUser, nullptr, 0, &size);
    std::vector<BYTE> user(size);
    if (size == 0 || !GetTokenInformation(token, TokenUser, user.data(), size, &size)) return {};
    return user;
}

PSID sidOf(std::vector<BYTE> &user)
{
    return reinterpret_cast<TOKEN_USER *>(user.data())->User.Sid;
}

/** Owned by one user, whose entry is the only one and who inherits none from the folder. */
class OwnerOnlyAccess
{
public:
    explicit OwnerOnlyAccess(PSID owner)
        : list_(sizeof(ACL) + sizeof(ACCESS_ALLOWED_ACE) + GetLengthSid(owner))
    {
        auto *acl = reinterpret_cast<ACL *>(list_.data());
        valid_ = InitializeAcl(acl, static_cast<DWORD>(list_.size()), ACL_REVISION)
            && AddAccessAllowedAce(acl, ACL_REVISION, FILE_ALL_ACCESS, owner)
            && InitializeSecurityDescriptor(&descriptor_, SECURITY_DESCRIPTOR_REVISION)
            && SetSecurityDescriptorOwner(&descriptor_, owner, FALSE)
            && SetSecurityDescriptorDacl(&descriptor_, TRUE, acl, FALSE)
            && SetSecurityDescriptorControl(&descriptor_, SE_DACL_PROTECTED, SE_DACL_PROTECTED);
    }

    bool isValid() const { return valid_; }

    SECURITY_ATTRIBUTES attributes() { return {sizeof(SECURITY_ATTRIBUTES), &descriptor_, FALSE}; }

private:
    // Entries are aligned to a DWORD, which the allocation of a vector is.
    std::vector<BYTE> list_;
    SECURITY_DESCRIPTOR descriptor_{};
    bool valid_ = false;
};

/** Says why the open file is not one that only this user can read, or nothing. */
QString refusal(HANDLE file, const QString &path)
{
    BY_HANDLE_FILE_INFORMATION information{};
    if (!GetFileInformationByHandle(file, &information)) {
        return QStringLiteral("Could not inspect %1: %2").arg(path, winErrorText(GetLastError()));
    }
    if ((information.dwFileAttributes & FILE_ATTRIBUTE_REPARSE_POINT) != 0) {
        return QStringLiteral("Refusing secret file %1 because it is a symbolic link.").arg(path);
    }

    std::vector<BYTE> user = currentUser();
    if (user.empty()) return QStringLiteral("Could not read the user of this process: %1").arg(winErrorText(GetLastError()));
    PSID owner = nullptr;
    PACL list = nullptr;
    PSECURITY_DESCRIPTOR descriptor = nullptr;
    const DWORD status = GetSecurityInfo(file, SE_FILE_OBJECT, OWNER_SECURITY_INFORMATION | DACL_SECURITY_INFORMATION,
                                         &owner, nullptr, &list, nullptr, &descriptor);
    if (status != ERROR_SUCCESS) {
        return QStringLiteral("Could not inspect %1: %2").arg(path, winErrorText(status));
    }
    const auto freeDescriptor = qScopeGuard([descriptor] { LocalFree(descriptor); });
    if (owner == nullptr || !EqualSid(owner, sidOf(user))) {
        return QStringLiteral("Secret file %1 is not owned by this user.").arg(path);
    }

    const QString shared = QStringLiteral("Refusing secret file %1 with permissions for others than its owner.").arg(path);
    // Without a list everybody has access.
    if (list == nullptr) return shared;
    for (DWORD i = 0; i < list->AceCount; ++i) {
        void *entry = nullptr;
        if (!GetAce(list, i, &entry)) return shared;
        const auto type = static_cast<ACE_HEADER *>(entry)->AceType;
        if (type == ACCESS_DENIED_ACE_TYPE) continue;
        if (type != ACCESS_ALLOWED_ACE_TYPE || !EqualSid(&static_cast<ACCESS_ALLOWED_ACE *>(entry)->SidStart, sidOf(user))) {
            return shared;
        }
    }
    return {};
}

/** Writes all bytes into a new file that only this user can open. */
bool createPrivateFile(const QString &path, QByteArrayView data, QString *error)
{
    std::vector<BYTE> user = currentUser();
    if (user.empty()) {
        setError(error, QStringLiteral("Could not read the user of this process: %1").arg(winErrorText(GetLastError())));
        return false;
    }
    OwnerOnlyAccess access(sidOf(user));
    if (!access.isValid()) {
        setError(error, QStringLiteral("Could not set permissions on %1: %2").arg(path, winErrorText(GetLastError())));
        return false;
    }
    SECURITY_ATTRIBUTES attributes = access.attributes();
    HANDLE file = CreateFileW(wide(path), GENERIC_WRITE, 0, &attributes, CREATE_NEW, FILE_ATTRIBUTE_NORMAL, nullptr);
    if (file == INVALID_HANDLE_VALUE) {
        setError(error, QStringLiteral("Could not create %1: %2").arg(path, winErrorText(GetLastError())));
        return false;
    }
    bool complete = true;
    for (qsizetype written = 0; complete && written < data.size();) {
        const auto block = static_cast<DWORD>(std::min<qsizetype>(data.size() - written, std::numeric_limits<int>::max()));
        DWORD taken = 0;
        complete = WriteFile(file, data.data() + written, block, &taken, nullptr) && taken > 0;
        written += taken;
    }
    if (!complete) setError(error, QStringLiteral("Could not write %1: %2").arg(path, winErrorText(GetLastError())));
    CloseHandle(file);
    return complete;
}

} // namespace

bool writePrivateFile(const QString &path, QByteArrayView data, bool overwrite, QString *error)
{
    const QString directory = QFileInfo(path).absolutePath();
    if (!QDir().mkpath(directory)) {
        setError(error, QStringLiteral("Could not create directory %1.").arg(directory));
        return false;
    }
    const QString target = QDir::toNativeSeparators(path);
    const QString temporary = target + QStringLiteral(".tmp-") + QUuid::createUuid().toString(QUuid::Id128);
    if (createPrivateFile(temporary, data, error)) {
        if (MoveFileExW(wide(temporary), wide(target), MOVEFILE_WRITE_THROUGH | (overwrite ? MOVEFILE_REPLACE_EXISTING : 0))) return true;
        const DWORD code = GetLastError();
        setError(error, !overwrite && (code == ERROR_ALREADY_EXISTS || code == ERROR_FILE_EXISTS)
                     ? QStringLiteral("Secret file %1 already exists.").arg(path)
                     : QStringLiteral("Could not move %1 into place: %2").arg(path, winErrorText(code)));
    }
    DeleteFileW(wide(temporary));
    return false;
}

std::optional<QByteArray> readPrivateFile(const QString &path, QString *error)
{
    const QString native = QDir::toNativeSeparators(path);
    // Another process may replace the file while this one reads the old content.
    HANDLE file = CreateFileW(wide(native), GENERIC_READ, FILE_SHARE_READ | FILE_SHARE_DELETE, nullptr, OPEN_EXISTING,
                              FILE_FLAG_OPEN_REPARSE_POINT, nullptr);
    if (file == INVALID_HANDLE_VALUE) {
        const DWORD code = GetLastError();
        setError(error, code == ERROR_FILE_NOT_FOUND || code == ERROR_PATH_NOT_FOUND
                     ? QStringLiteral("Secret file %1 does not exist.").arg(path)
                     : QStringLiteral("Could not open %1: %2").arg(path, winErrorText(code)));
        return std::nullopt;
    }
    const auto closeFile = qScopeGuard([file] { CloseHandle(file); });
    if (const QString reason = refusal(file, path); !reason.isEmpty()) {
        setError(error, reason);
        return std::nullopt;
    }

    QByteArray contents;
    char buffer[4096];
    for (;;) {
        DWORD taken = 0;
        if (!ReadFile(file, buffer, sizeof(buffer), &taken, nullptr)) {
            setError(error, QStringLiteral("Could not read %1: %2").arg(path, winErrorText(GetLastError())));
            return std::nullopt;
        }
        if (taken == 0) return contents;
        contents.append(buffer, static_cast<qsizetype>(taken));
    }
}

} // namespace baander::core
