#pragma once

#include <QByteArray>
#include <QLocalServer>
#include <QLockFile>
#include <QObject>
#include <QString>

namespace baander::platform {

/**
 * Lets one process per user show the application. A lock file decides which one: it names its
 * process, so the file that a crash leaves behind does not count. Later processes ask the first
 * one, over a local socket that only the same user can open, to show its window.
 *
 * Any program of the user can write to that socket, so a message carries only a token for the
 * window manager. Nothing in it chooses what the application does.
 */
class SingleInstance : public QObject
{
    Q_OBJECT

public:
    enum class Outcome {
        /** This process shows the application. */
        First,
        /** The running one has been asked to show its window. */
        Handed,
        /** The running one does not answer. */
        Unanswered,
    };

    /** Keeps its files in `directory`; without one, in the user's directory for them. */
    explicit SingleInstance(const QString &directory = {}, QObject *parent = nullptr);

    /**
     * Takes the lock or hands over, and waits up to `timeoutMs` for either: a process that is ending
     * answers no more and gives the lock up at its end. `activationToken` is what the desktop gave
     * this launch so that a window of it may come to the front (`XDG_ACTIVATION_TOKEN`).
     */
    Outcome start(const QByteArray &activationToken = {}, int timeoutMs = 10000);
    /** Makes later processes wait for the lock, because this one is about to end. */
    void stopAnswering() { server_.close(); }

signals:
    void showRequested(const QByteArray &activationToken);

private:
    void listen();
    void answer(QLocalSocket *socket);
    bool handOver(const QByteArray &activationToken) const;

    QString serverName_;
    QLockFile lock_;
    QLocalServer server_;
};

} // namespace baander::platform
