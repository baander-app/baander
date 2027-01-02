#pragma once

#include <QDir>
#include <QFile>
#include <QString>

#ifdef Q_OS_WIN
#ifndef NOMINMAX
#define NOMINMAX
#endif
#ifndef WIN32_LEAN_AND_MEAN
#define WIN32_LEAN_AND_MEAN
#endif
#include <windows.h>

#include <aclapi.h>

#include <vector>
#else
#include <sys/stat.h>
#endif

/** What the system itself says about the access to a file, read without the code under test. */
namespace baander::tests {

#ifdef Q_OS_WIN

inline std::wstring nativePath(const QString &path)
{
    return QDir::toNativeSeparators(path).toStdWString();
}

/** The TOKEN_USER of this process, or nothing. */
inline std::vector<BYTE> currentUser()
{
    HANDLE token = nullptr;
    if (!OpenProcessToken(GetCurrentProcess(), TOKEN_QUERY, &token)) return {};
    DWORD size = 0;
    GetTokenInformation(token, TokenUser, nullptr, 0, &size);
    std::vector<BYTE> user(size);
    if (size == 0 || !GetTokenInformation(token, TokenUser, user.data(), size, &size)) user.clear();
    CloseHandle(token);
    return user;
}

inline EXPLICIT_ACCESSW entryFor(PSID sid, DWORD permissions)
{
    EXPLICIT_ACCESSW entry{};
    entry.grfAccessPermissions = permissions;
    entry.grfAccessMode = GRANT_ACCESS;
    entry.Trustee.TrusteeForm = TRUSTEE_IS_SID;
    entry.Trustee.ptstrName = static_cast<LPWSTR>(sid);
    return entry;
}

/** Whether the file belongs to this user and its only entry, which is not inherited, is theirs. */
inline bool isPrivateFile(const QString &path)
{
    std::vector<BYTE> user = currentUser();
    if (user.empty()) return false;
    PSID self = reinterpret_cast<TOKEN_USER *>(user.data())->User.Sid;

    PSID owner = nullptr;
    PACL list = nullptr;
    PSECURITY_DESCRIPTOR descriptor = nullptr;
    if (GetNamedSecurityInfoW(nativePath(path).c_str(), SE_FILE_OBJECT, OWNER_SECURITY_INFORMATION | DACL_SECURITY_INFORMATION,
                              &owner, nullptr, &list, nullptr, &descriptor) != ERROR_SUCCESS) {
        return false;
    }
    ULONG count = 0;
    PEXPLICIT_ACCESSW entries = nullptr;
    const bool listed = list != nullptr && GetExplicitEntriesFromAclW(list, &count, &entries) == ERROR_SUCCESS;
    const bool result = EqualSid(owner, self) && listed && list->AceCount == 1 && count == 1
        && entries[0].grfAccessMode == GRANT_ACCESS && entries[0].Trustee.TrusteeForm == TRUSTEE_IS_SID
        && EqualSid(reinterpret_cast<PSID>(entries[0].Trustee.ptstrName), self);
    if (entries != nullptr) LocalFree(entries);
    LocalFree(descriptor);
    return result;
}

/** Lets everybody on the computer read the file. */
inline bool letOthersRead(const QString &path)
{
    std::wstring name = nativePath(path);
    PACL before = nullptr;
    PSECURITY_DESCRIPTOR descriptor = nullptr;
    if (GetNamedSecurityInfoW(name.c_str(), SE_FILE_OBJECT, DACL_SECURITY_INFORMATION, nullptr, nullptr, &before, nullptr,
                              &descriptor) != ERROR_SUCCESS) {
        return false;
    }
    BYTE everyone[SECURITY_MAX_SID_SIZE];
    DWORD size = sizeof(everyone);
    PACL after = nullptr;
    EXPLICIT_ACCESSW entry = entryFor(everyone, GENERIC_READ);
    const bool result = CreateWellKnownSid(WinWorldSid, nullptr, everyone, &size)
        && SetEntriesInAclW(1, &entry, before, &after) == ERROR_SUCCESS
        && SetNamedSecurityInfoW(name.data(), SE_FILE_OBJECT, DACL_SECURITY_INFORMATION, nullptr, nullptr, after, nullptr) == ERROR_SUCCESS;
    if (after != nullptr) LocalFree(after);
    LocalFree(descriptor);
    return result;
}

/** Takes the file for this user alone, whoever could open it before. */
inline bool keepToOwner(const QString &path)
{
    std::vector<BYTE> user = currentUser();
    if (user.empty()) return false;
    PSID self = reinterpret_cast<TOKEN_USER *>(user.data())->User.Sid;
    EXPLICIT_ACCESSW entry = entryFor(self, FILE_ALL_ACCESS);
    PACL list = nullptr;
    if (SetEntriesInAclW(1, &entry, nullptr, &list) != ERROR_SUCCESS) return false;
    const bool result = SetNamedSecurityInfoW(nativePath(path).data(), SE_FILE_OBJECT,
                                              OWNER_SECURITY_INFORMATION | DACL_SECURITY_INFORMATION | PROTECTED_DACL_SECURITY_INFORMATION,
                                              self, nullptr, list, nullptr) == ERROR_SUCCESS;
    LocalFree(list);
    return result;
}

/** A symbolic link. QFile::link() would make a shortcut, which is an ordinary file. */
inline bool makeSymbolicLink(const QString &target, const QString &link)
{
    return CreateSymbolicLinkW(nativePath(link).c_str(), nativePath(target).c_str(), SYMBOLIC_LINK_FLAG_ALLOW_UNPRIVILEGED_CREATE) != 0;
}

#else

inline bool isPrivateFile(const QString &path)
{
    struct stat status {};
    return ::lstat(QFile::encodeName(path).constData(), &status) == 0 && S_ISREG(status.st_mode)
        && (status.st_mode & 07777) == 0600;
}

inline bool letOthersRead(const QString &path)
{
    return ::chmod(QFile::encodeName(path).constData(), 0644) == 0;
}

inline bool keepToOwner(const QString &path)
{
    return ::chmod(QFile::encodeName(path).constData(), 0600) == 0;
}

inline bool makeSymbolicLink(const QString &target, const QString &link)
{
    return QFile::link(target, link);
}

#endif

} // namespace baander::tests
