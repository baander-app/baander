#pragma once

#include "core/api_client.h"

#include "baander/client/media/viewing_progress.h"

#include <QDateTime>
#include <QJsonObject>
#include <QObject>
#include <QString>

#include <functional>

namespace baander::playback {

/** The client core's ViewingProgress, which sends through the member's client or a sender of the owner. */
class ViewingProgressReporter : public QObject
{
    Q_OBJECT

public:
    using Sender = std::function<void(const QString &videoId, const QJsonObject &body,
                                      std::function<void(bool ok, const QString &error)> done)>;
    using Clock = std::function<QDateTime()>;

    explicit ViewingProgressReporter(QObject *parent = nullptr);

    void configure(const QString &videoId, const QString &titleKind, const QString &titleId,
                   const QString &sourceGeneration, core::ApiClient *api = nullptr);
    void setApiClient(core::ApiClient *api) { api_ = api; }
    /** Takes the place of the client. */
    void setSender(Sender sender) { sender_ = std::move(sender); }
    void setClock(Clock clock) { clock_ = std::move(clock); }

    void tick(double positionSeconds, bool playing) { progress_.tick(positionSeconds, playing, now()); }
    void pause(double positionSeconds) { progress_.report("pause", positionSeconds, now()); }
    void seek(double positionSeconds) { progress_.report("seek", positionSeconds, now()); }
    void ended(double positionSeconds) { progress_.report("end", positionSeconds, now()); }

    /** Forgets the queued reports and the answer still on its way; the next ones go to another account. */
    void discardPending() { progress_.discardPending(); }
    client::ViewingProgress &coreProgress() { return progress_; }
    int pendingCount() const { return static_cast<int>(progress_.pending().size()); }

    static QString progressPath(const QString &videoId);

signals:
    void reportQueued(const QJsonObject &body);

private:
    client::WallTime now() const;
    void send(const client::ProgressReport &report, std::function<void(bool taken)> done);

    core::ApiClient *api_ = nullptr;
    Sender sender_;
    Clock clock_;
    client::ViewingProgress progress_;
    client::Scope scope_;
};

} // namespace baander::playback
