#ifndef BAANDER_DISC_FILTER_PROBES_H
#define BAANDER_DISC_FILTER_PROBES_H

/* Probes of the shared syscall filter's rules for other processes, memory that
 * RLIMIT_DATA does not count, directory watches, preallocation, process
 * creation and the parent-death signal. Every call on another process passes the
 * values that process already has, so a call the filter fails to refuse changes
 * nothing. The C and C++ checks share them. */

#include <errno.h>
#include <fcntl.h>
#include <pthread.h>
#include <sched.h>
#include <signal.h>
#include <stdint.h>
#include <stdio.h>
#include <string.h>
#include <sys/inotify.h>
#include <sys/ipc.h>
#include <sys/mman.h>
#include <sys/msg.h>
#include <sys/prctl.h>
#include <sys/resource.h>
#include <sys/sem.h>
#include <sys/shm.h>
#include <sys/stat.h>
#include <sys/syscall.h>
#include <sys/types.h>
#include <sys/wait.h>
#include <unistd.h>

#ifndef FALLOC_FL_KEEP_SIZE
#define FALLOC_FL_KEEP_SIZE 0x01
#endif
#define PROBE_IOPRIO_WHO_PROCESS 1

/* struct sched_attr as of SCHED_ATTR_SIZE_VER0; glibc and the kernel headers do not
 * agree on where it is declared. */
struct probe_sched_attr {
    uint32_t size;
    uint32_t sched_policy;
    uint64_t sched_flags;
    int32_t sched_nice;
    uint32_t sched_priority;
    uint64_t sched_runtime;
    uint64_t sched_deadline;
    uint64_t sched_period;
};

/* struct clone_args as of CLONE_ARGS_SIZE_VER0; the kernel answers a larger
 * caller size with EINVAL, so the probe passes only the fields every kernel
 * since 5.3 reads. */
struct probe_clone_args {
    uint64_t flags;
    uint64_t pidfd;
    uint64_t child_tid;
    uint64_t parent_tid;
    uint64_t exit_signal;
    uint64_t stack;
    uint64_t stack_size;
    uint64_t tls;
};

/* What a probe could change in the sibling process. */
struct probe_state {
    struct rlimit files;
    struct rlimit cpu;
    cpu_set_t affinity;
    int nice;
    int policy;
};

/* A process of the same user outside the probe, killed with its parent. */
static pid_t probe_start_sibling(void)
{
    const pid_t parent = getpid();
    const pid_t sibling = fork();
    if (sibling == 0) {
        if (prctl(PR_SET_PDEATHSIG, SIGKILL) != 0 || getppid() != parent) _exit(1);
        for (;;) pause();
    }
    return sibling;
}

static void probe_stop_sibling(pid_t sibling)
{
    kill(sibling, SIGKILL);
    waitpid(sibling, NULL, 0);
}

static int probe_read_state(pid_t pid, struct probe_state *state)
{
    memset(state, 0, sizeof(*state));
    errno = 0;
    state->nice = getpriority(PRIO_PROCESS, (id_t)pid);
    return errno == 0
        && syscall(SYS_prlimit64, pid, RLIMIT_NOFILE, NULL, &state->files) == 0
        && syscall(SYS_prlimit64, pid, RLIMIT_CPU, NULL, &state->cpu) == 0
        && sched_getaffinity(pid, sizeof(state->affinity), &state->affinity) == 0
        && (state->policy = sched_getscheduler(pid)) >= 0;
}

static int probe_same_state(const struct probe_state *before, const struct probe_state *after)
{
    return before->files.rlim_cur == after->files.rlim_cur && before->files.rlim_max == after->files.rlim_max
        && before->cpu.rlim_cur == after->cpu.rlim_cur && before->cpu.rlim_max == after->cpu.rlim_max
        && CPU_EQUAL(&before->affinity, &after->affinity) && before->nice == after->nice
        && before->policy == after->policy;
}

static int probe_expect(const char *call, long result, int refused, int refusal)
{
    const int expected = refused ? result == -1 && errno == refusal : result != -1;
    if (!expected) {
        fprintf(stderr, "filter probe: %s returned %ld (%s), expected %s\n", call, result,
                result == -1 ? strerror(errno) : "no error", refused ? strerror(refusal) : "success");
    }
    return expected ? 0 : 1;
}

#define PROBE(call, refused, refusal) (errno = 0, probe_expect(#call, (long)(call), (refused), (refusal)))

/* Calls on the sibling with the values it already has. Before the filter each one
 * succeeds, which shows that the kernel would let the call through; under the filter
 * each one is refused. */
static int probe_sibling_calls(pid_t sibling, const struct probe_state *state, int refused)
{
    struct rlimit limit;
    struct sched_param parameter;
    memset(&parameter, 0, sizeof(parameter));
    struct probe_sched_attr attributes;
    memset(&attributes, 0, sizeof(attributes));
    attributes.size = sizeof(attributes);
    attributes.sched_policy = (uint32_t)state->policy;
    attributes.sched_nice = state->nice;
    int failures = 0;
    failures += PROBE(syscall(SYS_prlimit64, sibling, RLIMIT_NOFILE, NULL, &limit), refused, EPERM);
    failures += PROBE(sched_setaffinity(sibling, sizeof(state->affinity), &state->affinity), refused, EPERM);
    failures += PROBE(syscall(SYS_sched_setscheduler, sibling, state->policy, &parameter), refused, EPERM);
    failures += PROBE(syscall(SYS_sched_setparam, sibling, &parameter), refused, EPERM);
    failures += PROBE(syscall(SYS_sched_setattr, sibling, &attributes, 0), refused, EPERM);
    failures += PROBE(setpriority(PRIO_PROCESS, (id_t)sibling, state->nice), refused, EPERM);
    /* Class none at level 0 is the I/O priority a process has until it sets one. */
    failures += PROBE(syscall(SYS_ioprio_set, PROBE_IOPRIO_WHO_PROCESS, sibling, 0), refused, EPERM);
    return failures;
}

/* Target 0 of setpriority is the caller's whole process group or every process of
 * its user. These run only under the filter, so a check never reaches them. */
static int probe_group_calls(void)
{
    int failures = 0;
    failures += PROBE(setpriority(PRIO_PGRP, 0, getpriority(PRIO_PGRP, 0)), 1, EPERM);
    failures += PROBE(setpriority(PRIO_USER, 0, getpriority(PRIO_USER, 0)), 1, EPERM);
    return failures;
}

static int probe_thread_ran;

static void *probe_descendant_thread(void *unused)
{
    (void)unused;
    probe_thread_ran = 1;
    return NULL;
}

/* Process creation and the parent-death signal. The calling process set its
 * death signal before it confined itself, as the runtimes do, so setting it to
 * the value it holds changes nothing, and a child that starts exits at once.
 * glibc's pthread_create tries clone3 first and clone after an ENOSYS answer,
 * so a thread that starts under the filter shows the fallback the JVM's
 * threads also need. */
static int probe_descendants(int refused)
{
    int failures = 0;
    pid_t child = fork();
    if (child == 0) _exit(0);
    failures += probe_expect("fork", child == -1 ? -1 : 0, refused, EPERM);
    if (child > 0) waitpid(child, NULL, 0);
#ifdef SYS_vfork
    child = vfork();
    if (child == 0) _exit(0);
    failures += probe_expect("vfork", child == -1 ? -1 : 0, refused, EPERM);
    if (child > 0) waitpid(child, NULL, 0);
#endif
    child = (pid_t)syscall(SYS_clone, SIGCHLD, NULL, NULL, NULL);
    if (child == 0) _exit(0);
    failures += probe_expect("clone without CLONE_THREAD", child == -1 ? -1 : 0, refused, EPERM);
    if (child > 0) waitpid(child, NULL, 0);
    struct probe_clone_args creation;
    memset(&creation, 0, sizeof(creation));
    creation.exit_signal = SIGCHLD;
    child = (pid_t)syscall(SYS_clone3, &creation, sizeof(creation));
    if (child == 0) _exit(0);
    /* Docker's default seccomp profile answers clone3 with ENOSYS before the
     * filter under test is applied, so a probe that has not confined itself
     * accepts that answer from a container and holds the kernel to the call
     * only outside one. */
    if (refused || !(child == -1 && errno == ENOSYS)) {
        failures += probe_expect("clone3", child == -1 ? -1 : 0, refused, ENOSYS);
    }
    if (child > 0) waitpid(child, NULL, 0);
    pthread_t thread;
    probe_thread_ran = 0;
    const int started = pthread_create(&thread, NULL, probe_descendant_thread, NULL);
    failures += probe_expect("pthread_create", started, 0, 0);
    if (started == 0) pthread_join(thread, NULL);
    failures += probe_expect("the created thread ran", probe_thread_ran ? 0 : -1, 0, 0);
    int death = 0;
    const int held = prctl(PR_GET_PDEATHSIG, &death);
    failures += probe_expect("prctl(PR_GET_PDEATHSIG)", held == 0 && death == SIGKILL ? 0 : -1, 0, 0);
    failures += PROBE(prctl(PR_SET_PDEATHSIG, SIGKILL), refused, EPERM);
    failures += PROBE(prctl(PR_SET_NAME, "baander probe"), 0, 0);
    return failures;
}

/* Memory outside RLIMIT_DATA's count and directory watches. Each object a call
 * creates before the filter is released at once. */
static int probe_memory_and_watches(int refused)
{
    int failures = 0;
    void *mapping = mmap(NULL, 4096, PROT_READ | PROT_WRITE, MAP_SHARED | MAP_ANONYMOUS, -1, 0);
    failures += probe_expect("mmap(MAP_SHARED | MAP_ANONYMOUS)", mapping == MAP_FAILED ? -1 : 0, refused, EPERM);
    if (mapping != MAP_FAILED) munmap(mapping, 4096);
    mapping = mmap(NULL, 4096, PROT_READ | PROT_WRITE, MAP_PRIVATE | MAP_ANONYMOUS | MAP_GROWSDOWN, -1, 0);
    failures += probe_expect("mmap(MAP_GROWSDOWN)", mapping == MAP_FAILED ? -1 : 0, refused, EPERM);
    if (mapping != MAP_FAILED) munmap(mapping, 4096);
    long created = syscall(SYS_memfd_create, "baander-probe", 0);
    failures += probe_expect("memfd_create", created, refused, EPERM);
    if (created >= 0) close((int)created);
    created = shmget(IPC_PRIVATE, 4096, IPC_CREAT | 0600);
    failures += probe_expect("shmget", created, refused, EPERM);
    if (created >= 0) shmctl((int)created, IPC_RMID, NULL);
    created = msgget(IPC_PRIVATE, IPC_CREAT | 0600);
    failures += probe_expect("msgget", created, refused, EPERM);
    if (created >= 0) msgctl((int)created, IPC_RMID, NULL);
    created = semget(IPC_PRIVATE, 1, IPC_CREAT | 0600);
    failures += probe_expect("semget", created, refused, EPERM);
    if (created >= 0) semctl((int)created, 0, IPC_RMID);
    created = inotify_init1(IN_CLOEXEC);
    failures += probe_expect("inotify_init1", created, refused, EPERM);
    if (created >= 0) close((int)created);
#ifdef SYS_inotify_init
    created = syscall(SYS_inotify_init);
    failures += probe_expect("inotify_init", created, refused, EPERM);
    if (created >= 0) close((int)created);
#endif
    return failures;
}

/* Calls the filter refuses where no check can show them succeed first: fanotify
 * needs CAP_SYS_ADMIN, and a watch needs an inotify descriptor opened before the
 * filter. fallocate's refusal is EOPNOTSUPP, on which glibc's posix_fallocate falls
 * back to writing, which RLIMIT_FSIZE and the scratch count see. */
static int probe_refused_only(int watch_fd, const char *watched, int file_fd)
{
    int failures = 0;
    failures += PROBE(syscall(SYS_fanotify_init, 0, O_RDONLY), 1, EPERM);
    failures += PROBE(inotify_add_watch(watch_fd, watched, IN_CREATE), 1, EPERM);
    failures += PROBE(fallocate(file_fd, 0, 0, 4096), 1, EOPNOTSUPP);
    failures += PROBE(fallocate(file_fd, FALLOC_FL_KEEP_SIZE, 0, 4096), 1, EOPNOTSUPP);
    struct stat status;
    failures += probe_expect("posix_fallocate", posix_fallocate(file_fd, 0, 8192) == 0 ? 0 : -1, 0, 0);
    failures += probe_expect("the file extended by writing",
                             fstat(file_fd, &status) == 0 && status.st_size == 8192 ? 0 : -1, 0, 0);
    return failures;
}

/* What the runtime and the JVM keep: their own limits, a read of their affinity and
 * priority, private memory and a read-only shared mapping of a file. */
static int probe_own_calls(int file_fd)
{
    struct rlimit limit;
    cpu_set_t affinity;
    int failures = 0;
    failures += PROBE(syscall(SYS_prlimit64, 0, RLIMIT_NOFILE, NULL, &limit), 0, 0);
    failures += PROBE(syscall(SYS_prlimit64, getpid(), RLIMIT_NOFILE, NULL, &limit), 0, 0);
    failures += PROBE(getrlimit(RLIMIT_NOFILE, &limit), 0, 0);
    failures += PROBE(setrlimit(RLIMIT_NOFILE, &limit), 0, 0);
    failures += PROBE(sched_getaffinity(0, sizeof(affinity), &affinity), 0, 0);
    errno = 0;
    getpriority(PRIO_PROCESS, 0);
    failures += probe_expect("getpriority", errno == 0 ? 0 : -1, 0, 0);
    void *mapping = mmap(NULL, 4096, PROT_READ | PROT_WRITE, MAP_PRIVATE | MAP_ANONYMOUS, -1, 0);
    failures += probe_expect("mmap(MAP_PRIVATE | MAP_ANONYMOUS)", mapping == MAP_FAILED ? -1 : 0, 0, 0);
    if (mapping != MAP_FAILED) munmap(mapping, 4096);
    mapping = mmap(NULL, 4096, PROT_READ, MAP_SHARED, file_fd, 0);
    failures += probe_expect("mmap(PROT_READ, MAP_SHARED) of a file", mapping == MAP_FAILED ? -1 : 0, 0, 0);
    if (mapping != MAP_FAILED) munmap(mapping, 4096);
    return failures;
}

/* Everything a confined process must be refused or keep, with the descriptors it
 * opened before confinement. */
static int probe_confined(pid_t sibling, const struct probe_state *sibling_state, int watch_fd,
                          const char *watched, int file_fd)
{
    return probe_sibling_calls(sibling, sibling_state, 1) + probe_group_calls() + probe_memory_and_watches(1)
        + probe_descendants(1) + probe_refused_only(watch_fd, watched, file_fd) + probe_own_calls(file_fd);
}

#endif
