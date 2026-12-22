#include "platform/single_instance.h"

#include <QCryptographicHash>
#include <QDeadlineTimer>
#include <QDir>
#include <QLocalSocket>
#include <QStandardPaths>
#include <QThread>

#include <algorithm>

#ifdef Q_OS_WIN
#ifndef NOMINMAX
#define NOMINMAX
#endif
#include <windows.h>
#endif

namespace baander::platform {

namespace {

constexpr qint64 kMaxMessageBytes = 256;
constexpr int kAnswerTimeoutMs = 2000;
constexpr int kRetryMs = 100;

QString instanceDirectory(const QString &directory)
{
    if (!directory.isEmpty()) return directory;
#if defined(Q_OS_MACOS) || defined(Q_OS_WIN)
    return QStandardPaths::writableLocation(QStandardPaths::AppLocalDataLocation);
#else
    return QStandardPaths::writableLocation(QStandardPaths::RuntimeLocation);
#endif
}

QString serverName(const QString &directory)
{
#ifdef Q_OS_WIN
    // Pipes share one name space for all users and take no path.
    return QStringLiteral("app.baander-")
        + QString::fromLatin1(QCryptographicHash::hash(directory.toUtf8(), QCryptographicHash::Sha256).toHex());
#else
    return QDir(directory).filePath(QStringLiteral("app.baander.socket"));
#endif
}

/** Tokens are opaque names that a compositor has written in printable ASCII. */
bool isToken(const QByteArray &value)
{
    return std::ranges::all_of(value, [](char character) { return character > ' ' && character <= '~'; });
}

} // namespace

SingleInstance::SingleInstance(const QString &directory, QObject *parent)
    : QObject(parent)
    , serverName_(serverName(instanceDirectory(directory)))
    , lock_(QDir(instanceDirectory(directory)).filePath(QStringLiteral("app.baander.lock")))
{
    QDir().mkpath(instanceDirectory(directory));
    // The lock holds for as long as its process runs, however long that is.
    lock_.setStaleLockTime(0);
    server_.setSocketOptions(QLocalServer::UserAccessOption);
    connect(&server_, &QLocalServer::newConnection, this, [this] {
        while (QLocalSocket *socket = server_.nextPendingConnection()) {
            connect(socket, &QLocalSocket::disconnected, socket, &QObject::deleteLater);
            connect(socket, &QLocalSocket::readyRead, this, [this, socket] { answer(socket); });
        }
    });
}

SingleInstance::Outcome SingleInstance::start(const QByteArray &activationToken, int timeoutMs)
{
    const QDeadlineTimer deadline(timeoutMs);
    for (;;) {
        if (lock_.tryLock(0)) {
            listen();
            return Outcome::First;
        }
        if (lock_.error() != QLockFile::LockFailedError) {
            qWarning("A second start of the application cannot be noticed: the lock file cannot be written.");
            return Outcome::First;
        }
        if (handOver(activationToken)) return Outcome::Handed;
        if (deadline.hasExpired()) return Outcome::Unanswered;
        QThread::msleep(kRetryMs);
    }
}

void SingleInstance::listen()
{
    // With the lock held, a socket under this name belongs to a process that has crashed.
    QLocalServer::removeServer(serverName_);
    if (!server_.listen(serverName_)) {
        qWarning("A second start cannot show this window: %s", qPrintable(server_.errorString()));
    }
}

void SingleInstance::answer(QLocalSocket *socket)
{
    if (!socket->canReadLine()) {
        if (socket->bytesAvailable() > kMaxMessageBytes) socket->abort();
        return;
    }
    const QByteArray token = socket->readLine(kMaxMessageBytes).trimmed();
    disconnect(socket, &QLocalSocket::readyRead, this, nullptr);
    socket->write("\n");
    socket->disconnectFromServer();
    emit showRequested(isToken(token) ? token : QByteArray());
}

bool SingleInstance::handOver(const QByteArray &activationToken) const
{
    QLocalSocket socket;
    socket.connectToServer(serverName_);
    if (!socket.waitForConnected(kAnswerTimeoutMs)) return false;
#ifdef Q_OS_WIN
    // Windows lets only the process that the user has just started put a window in front.
    AllowSetForegroundWindow(ASFW_ANY);
#endif
    socket.write(activationToken + '\n');
    return socket.waitForReadyRead(kAnswerTimeoutMs);
}

} // namespace baander::platform
