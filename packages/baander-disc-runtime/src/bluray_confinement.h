#ifndef BAANDER_DISC_BLURAY_CONFINEMENT_H
#define BAANDER_DISC_BLURAY_CONFINEMENT_H

/* The Blu-ray runtime uses the shared descriptor pinning and syscall filter, but
 * not the single-layer source rule. */
#pragma GCC diagnostic push
#pragma GCC diagnostic ignored "-Wunused-function"
#include "confinement.h"
#pragma GCC diagnostic pop

#include <sys/resource.h>

#include <algorithm>
#include <csignal>
#include <string>
#include <vector>

namespace baander::disc {

constexpr __u64 HandledAccess = LANDLOCK_ACCESS_FS_EXECUTE | LANDLOCK_ACCESS_FS_WRITE_FILE
    | LANDLOCK_ACCESS_FS_READ_FILE | LANDLOCK_ACCESS_FS_READ_DIR | LANDLOCK_ACCESS_FS_REMOVE_DIR
    | LANDLOCK_ACCESS_FS_REMOVE_FILE | LANDLOCK_ACCESS_FS_MAKE_CHAR | LANDLOCK_ACCESS_FS_MAKE_DIR
    | LANDLOCK_ACCESS_FS_MAKE_REG | LANDLOCK_ACCESS_FS_MAKE_SOCK | LANDLOCK_ACCESS_FS_MAKE_FIFO
    | LANDLOCK_ACCESS_FS_MAKE_BLOCK | LANDLOCK_ACCESS_FS_MAKE_SYM | LANDLOCK_ACCESS_FS_REFER
    | LANDLOCK_ACCESS_FS_TRUNCATE;
constexpr __u64 ReadAccess = LANDLOCK_ACCESS_FS_READ_FILE | LANDLOCK_ACCESS_FS_READ_DIR;
constexpr __u64 ScratchAccess = ReadAccess | LANDLOCK_ACCESS_FS_WRITE_FILE | LANDLOCK_ACCESS_FS_TRUNCATE
    | LANDLOCK_ACCESS_FS_MAKE_REG | LANDLOCK_ACCESS_FS_MAKE_DIR | LANDLOCK_ACCESS_FS_REMOVE_FILE
    | LANDLOCK_ACCESS_FS_REMOVE_DIR;
/* Landlock refuses directory rights on a rule for a regular file. */
constexpr __u64 FileAccess = LANDLOCK_ACCESS_FS_EXECUTE | LANDLOCK_ACCESS_FS_WRITE_FILE
    | LANDLOCK_ACCESS_FS_READ_FILE | LANDLOCK_ACCESS_FS_TRUNCATE;

inline bool allowBeneath(int rules, int fd, __u64 access)
{
    struct stat status{};
    if (fstat(fd, &status) != 0) return false;
    landlock_path_beneath_attr rule{};
    rule.allowed_access = S_ISDIR(status.st_mode) ? access : (access & FileAccess);
    rule.parent_fd = fd;
    return syscall(SYS_landlock_add_rule, rules, LANDLOCK_RULE_PATH_BENEATH, &rule, 0) == 0;
}

/* A runtime path the image does not install grants nothing. */
inline bool allowPath(int rules, const std::string &path, __u64 access)
{
    const int fd = open(path.c_str(), O_PATH | O_CLOEXEC);
    if (fd < 0) return errno == ENOENT;
    const bool added = allowBeneath(rules, fd, access);
    close(fd);
    return added;
}

/* Landlock ABI 3 adds the truncate right that the handled set names. */
inline int createRuleset()
{
    const int abi = landlock_abi();
    if (abi < 3) return -1;
    landlock_ruleset_attr attributes{};
    attributes.handled_access_fs = HandledAccess;
    scope_signals(&attributes, abi);
    return static_cast<int>(syscall(SYS_landlock_create_ruleset, &attributes, sizeof(attributes), 0));
}

inline bool enforce(int rules, bool added)
{
    const bool valid = added && syscall(SYS_landlock_restrict_self, rules, 0) == 0;
    close(rules);
    return valid;
}

constexpr rlim_t FileSizeLimit = 256ULL * 1024 * 1024;
/* The private writable memory one Blu-ray runtime may commit. */
constexpr rlim_t DataSizeLimit = 2ULL * 1024 * 1024 * 1024;
/* The niceness the native execution daemon gives every media command. */
constexpr int CommandNiceness = 10;

/* RLIMIT_FSIZE caps each file a BD-J title writes in the scratch, not the scratch
 * as a whole. With SIGXFSZ ignored, as HotSpot also does once it starts, a write
 * past the cap fails with EFBIG instead of ending the runtime. */
inline bool limitFileSize()
{
    rlimit limit{};
    if (getrlimit(RLIMIT_FSIZE, &limit) != 0) return false;
    limit.rlim_max = std::min(limit.rlim_max, FileSizeLimit);
    limit.rlim_cur = limit.rlim_max;
    return std::signal(SIGXFSZ, SIG_IGN) != SIG_ERR && setrlimit(RLIMIT_FSIZE, &limit) == 0;
}

/* RLIMIT_DATA bounds the private writable memory a Blu-ray runtime commits: the
 * JVM's heap, thread stacks, direct buffers and malloc, not the address space a
 * JVM only reserves. Soft and hard are set together, so the runtime cannot raise
 * the limit back once the filter refuses prlimit64 on another target. */
inline bool limitDataSize()
{
    rlimit limit{};
    if (getrlimit(RLIMIT_DATA, &limit) != 0) return false;
    limit.rlim_max = std::min(limit.rlim_max, DataSizeLimit);
    limit.rlim_cur = limit.rlim_max;
    return setrlimit(RLIMIT_DATA, &limit) == 0;
}

/* The runtime raises its own niceness before it confines itself, because the
 * filter refuses setpriority even on the runtime's own process. Threads inherit
 * the value, and neither the kernel nor the filter lets disc code lower it
 * again. */
inline bool raiseNiceness()
{
    return setpriority(PRIO_PROCESS, 0, CommandNiceness) == 0;
}

/* The first Landlock layer grants reads within the backup and the runtime files a
 * BD-J title loads after confinement, and read-write access within the private
 * session scratch. It also sets no-new-privileges and the shared syscall filter.
 * Threads created later, including the JVM's, inherit both. */
inline bool confineBluray(int sourceFd, int scratchFd, const std::vector<std::string> &runtimeReads)
{
    const int rules = createRuleset();
    if (rules < 0) return false;
    bool added = allowBeneath(rules, sourceFd, ReadAccess) && allowBeneath(rules, scratchFd, ScratchAccess);
    for (const auto &path : runtimeReads) added = added && allowPath(rules, path, ReadAccess);
    added = added && prctl(PR_SET_NO_NEW_PRIVS, 1, 0, 0, 0) == 0;
    return enforce(rules, added) && filter_syscalls();
}

/* A stacked layer for a disc without BD-J titles: reads within the backup only.
 * Landlock layers intersect, so the scratch and runtime files become unreachable. */
inline bool narrowToSource(int sourceFd)
{
    const int rules = createRuleset();
    return rules >= 0 && enforce(rules, allowBeneath(rules, sourceFd, ReadAccess));
}

} // namespace baander::disc

#endif
