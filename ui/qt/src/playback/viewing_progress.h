#pragma once

#include "core/api_client.h"

#include <QDateTime>
#include <QJsonObject>
#include <QList>
#include <QObject>
#include <QString>

#include <functional>
#include <optional>

namespace baander::playback {

/**
 * Reports a member's video viewing progress at the web player's cadence (30 s of played
 * time) and on pause, seek and end. Reports carry the observation time in `reportedAt`; when
 * the network is unavailable they stay queued in order with that original time until the
 * connection returns.
 */
class ViewingProgressReporter : public QObject
{
    Q_OBJECT

public:
    using Sender = std::function<void(const QString &videoId, const QJsonObject &body,
                                      std::function<void(bool ok, const QString &error)> done)>;
    using Clock = std::function<QDateTime()>;

    static constexpr int kProgressIntervalMs = 30'000;

    explicit ViewingProgressReporter(QObject *parent = nullptr);

    void configure(const QString &videoId, const QString &titleKind, const QString &titleId,
                   const QString &sourceGeneration, core::ApiClient *api = nullptr);
    void setSender(Sender sender);
    void setClock(Clock clock);
    void setOnline(bool online);
    bool isOnline() const { return online_; }

    void tick(double positionSeconds, bool playing);
    void action(const QString &action, double positionSeconds);
    void reportProgress(double positionSeconds) { action(QStringLiteral("progress"), positionSeconds); }
    void pause(double positionSeconds) { action(QStringLiteral("pause"), positionSeconds); }
    void seek(double positionSeconds) { action(QStringLiteral("seek"), positionSeconds); }
    void ended(double positionSeconds) { action(QStringLiteral("end"), positionSeconds); }

    void flush();
    /** Forgets the queued reports and the answer still on its way; the next ones go to another account. */
    void discardPending();
    int pendingCount() const { return static_cast<int>(queue_.size()); }
    bool isConfigured() const { return !videoId_.isEmpty(); }
    QList<QJsonObject> pendingReports() const;

    static QString progressPath(const QString &videoId);

signals:
    void reportQueued(const QJsonObject &body);
    void reportSent(const QJsonObject &body);
    void reportFailed(const QJsonObject &body, const QString &error);
    void pendingChanged();

private:
    struct QueuedReport
    {
        QString videoId;
        QJsonObject body;
    };

    QJsonObject buildReport(const QString &action, double positionSeconds);
    void flushQueue();
    void scheduleFlush();
    QDateTime nextReportedAt();
    void send(const QString &videoId, const QJsonObject &body,
              std::function<void(bool ok, const QString &error)> done);

    QString videoId_;
    QString titleKind_;
    QString titleId_;
    QString sourceGeneration_;
    core::ApiClient *api_ = nullptr;
    Sender sender_;
    Clock clock_;

    QList<QueuedReport> queue_;
    bool online_ = true;
    bool inFlight_ = false;
    int queueSerial_ = 0;
    bool flushScheduled_ = false;

    std::optional<QDateTime> lastSample_;
    std::optional<QDateTime> lastReportedAt_;
    bool wasPlaying_ = false;
    qint64 playedMilliseconds_ = 0;
};

} // namespace baander::playback
