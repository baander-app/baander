#include "app/termination_signals.h"

#include <QSocketNotifier>

#ifdef Q_OS_UNIX
#include <cerrno>
#include <csignal>
#include <fcntl.h>
#include <sys/socket.h>
#include <unistd.h>

#include <array>
#endif

namespace baander::app {

#ifdef Q_OS_UNIX

namespace {

constexpr std::array kSignals{SIGTERM, SIGINT};

/** The handler's end and the event loop's, or -1. */
std::array<int, 2> sockets{-1, -1};

/** A handler may call little more than write(). */
void handleSignal(int)
{
    const int error = errno;
    const char byte = 0;
    [[maybe_unused]] const ssize_t written = write(sockets[0], &byte, 1);
    errno = error;
}

} // namespace

TerminationSignals::TerminationSignals(QObject *parent)
    : QObject(parent)
{
    if (socketpair(AF_UNIX, SOCK_STREAM, 0, sockets.data()) != 0) {
        qWarning("Without a socket pair, a signal ends the client at once.");
        return;
    }
    for (const int socket : sockets) {
        fcntl(socket, F_SETFD, FD_CLOEXEC);
        fcntl(socket, F_SETFL, O_NONBLOCK);
    }
    notifier_ = new QSocketNotifier(sockets[1], QSocketNotifier::Read, this);
    connect(notifier_, &QSocketNotifier::activated, this, [this] {
        std::array<char, 8> bytes;
        if (read(sockets[1], bytes.data(), bytes.size()) > 0) emit received();
    });
    struct sigaction action = {};
    action.sa_handler = handleSignal;
    action.sa_flags = SA_RESTART | SA_RESETHAND;
    sigemptyset(&action.sa_mask);
    for (const int signal : kSignals) sigaction(signal, &action, nullptr);
}

TerminationSignals::~TerminationSignals()
{
    if (notifier_ == nullptr) return;
    for (const int signal : kSignals) std::signal(signal, SIG_DFL);
    delete notifier_;
    for (int &socket : sockets) {
        close(socket);
        socket = -1;
    }
}

#else

TerminationSignals::TerminationSignals(QObject *parent)
    : QObject(parent)
{
}

TerminationSignals::~TerminationSignals() = default;

#endif

} // namespace baander::app
