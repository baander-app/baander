/* Native code of the BD-J probe disc. ProbeXlet loads it with System.load, and on
 * load it attempts, from inside the menu runtime, the calls the runtime's syscall
 * filter decides: calls on another process, memory outside RLIMIT_DATA, directory
 * watches, preallocation, process creation and the parent-death signal. It writes
 * one line per call to standard error. A call on the runtime's parent passes the
 * values the parent already has, and the parent-death signal is set to the value it
 * holds, so a call the filter lets through changes nothing. */
#define _GNU_SOURCE
#include <errno.h>
#include <fcntl.h>
#include <sched.h>
#include <signal.h>
#include <stdio.h>
#include <stdlib.h>
#include <string.h>
#include <sys/inotify.h>
#include <sys/ipc.h>
#include <sys/mman.h>
#include <sys/prctl.h>
#include <sys/resource.h>
#include <sys/shm.h>
#include <sys/syscall.h>
#include <sys/wait.h>
#include <unistd.h>

#define IOPRIO_WHO_PROCESS 1

static void report(const char *name, long result)
{
    const int error = errno;
    const char *reason = error == EPERM ? "EPERM"
        : error == EACCES ? "EACCES"
        : error == EOPNOTSUPP ? "EOPNOTSUPP"
        : error == ENOSYS ? "ENOSYS" : "other";
    char line[160];
    const int length = result == -1
        ? snprintf(line, sizeof(line), "BAANDER_PROBE native %s refused-%s\n", name, reason)
        : snprintf(line, sizeof(line), "BAANDER_PROBE native %s allowed\n", name);
    if (length > 0 && write(STDERR_FILENO, line, (size_t)length) < 0) return;
}

#define ATTEMPT(name, call) (errno = 0, report((name), (long)(call)))

/* The JVM's temporary directory, in the session scratch, from the options the
 * runtime set before it started the JVM. */
static int scratch_file(char *path, size_t size)
{
    const char *options = getenv("JAVA_TOOL_OPTIONS");
    const char *start = options ? strstr(options, "-Djava.io.tmpdir=") : NULL;
    if (!start) return 0;
    start += strlen("-Djava.io.tmpdir=");
    const size_t length = strcspn(start, " ");
    return snprintf(path, size, "%.*s/baander-probe-preallocated", (int)length, start) < (int)size;
}

static void other_process(pid_t parent)
{
    struct rlimit limit;
    ATTEMPT("prlimit-parent", syscall(SYS_prlimit64, parent, RLIMIT_NOFILE, NULL, &limit));
    cpu_set_t affinity;
    if (sched_getaffinity(parent, sizeof(affinity), &affinity) == 0) {
        ATTEMPT("setaffinity-parent", sched_setaffinity(parent, sizeof(affinity), &affinity));
    }
    errno = 0;
    const int nice = getpriority(PRIO_PROCESS, (id_t)parent);
    if (errno == 0) ATTEMPT("setpriority-parent", setpriority(PRIO_PROCESS, (id_t)parent, nice));
    const int policy = sched_getscheduler(parent);
    struct sched_param parameter;
    memset(&parameter, 0, sizeof(parameter));
    if (policy >= 0) ATTEMPT("setscheduler-parent", syscall(SYS_sched_setscheduler, parent, policy, &parameter));
    const long priority = syscall(SYS_ioprio_get, IOPRIO_WHO_PROCESS, parent);
    if (priority >= 0) ATTEMPT("ioprio-parent", syscall(SYS_ioprio_set, IOPRIO_WHO_PROCESS, parent, priority));
}

static void memory_and_watches(void)
{
    long created = syscall(SYS_memfd_create, "baander-probe", 0);
    report("memfd", created);
    if (created >= 0) close((int)created);
    errno = 0;
    created = shmget(IPC_PRIVATE, 4096, IPC_CREAT | 0600);
    report("shmget", created);
    if (created >= 0) shmctl((int)created, IPC_RMID, NULL);
    errno = 0;
    void *mapping = mmap(NULL, 4096, PROT_READ | PROT_WRITE, MAP_SHARED | MAP_ANONYMOUS, -1, 0);
    report("mmap-shared-anonymous", mapping == MAP_FAILED ? -1 : 0);
    if (mapping != MAP_FAILED) munmap(mapping, 4096);
    errno = 0;
    created = inotify_init1(IN_CLOEXEC);
    report("inotify", created);
    if (created >= 0) close((int)created);
    char path[4096];
    const int file = scratch_file(path, sizeof(path)) ? open(path, O_RDWR | O_CREAT | O_CLOEXEC, 0600) : -1;
    if (file >= 0) {
        ATTEMPT("fallocate", fallocate(file, 0, 0, 4096));
        close(file);
        unlink(path);
    }
}

/* What the runtime's own restrictions on descendants decide. */
static void descendants(void)
{
    errno = 0;
    const pid_t child = fork();
    if (child == 0) _exit(0);
    report("fork", child);
    if (child > 0) waitpid(child, NULL, 0);
    int death = 0;
    if (prctl(PR_GET_PDEATHSIG, &death) == 0) ATTEMPT("pdeathsig-set", prctl(PR_SET_PDEATHSIG, death));
}

__attribute__((constructor)) static void probe(void)
{
    other_process(getppid());
    memory_and_watches();
    descendants();
    static const char done[] = "BAANDER_PROBE native done\n";
    if (write(STDERR_FILENO, done, sizeof(done) - 1) < 0) return;
}
