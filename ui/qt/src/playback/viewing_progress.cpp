#include "playback/viewing_progress.h"

#include <QMetaObject>
#include <QUrl>

#include <algorithm>
#include <cmath>
#include <memory>

namespace baander::playback {

ViewingProgressReporter::ViewingProgressReporter(QObject *parent)
    : QObject(parent)
    , clock_([] { return QDateTime::currentDateTimeUtc(); })
{
}

void ViewingProgressReporter::configure(const QString &videoId, const QString &titleKind,
                                        const QString &titleId, const QString &sourceGeneration,
                                        core::ApiClient *api)
{
    videoId_ = videoId;
    titleKind_ = titleKind;
    titleId_ = titleId;
    sourceGeneration_ = sourceGeneration;
    api_ = api;
    lastSample_.reset();
    wasPlaying_ = false;
    playedMilliseconds_ = 0;
}

void ViewingProgressReporter::setSender(Sender sender)
{
    sender_ = std::move(sender);
}

void ViewingProgressReporter::setClock(Clock clock)
{
    clock_ = clock ? std::move(clock) : Clock([] { return QDateTime::currentDateTimeUtc(); });
}

void ViewingProgressReporter::setOnline(bool online)
{
    if (online_ == online) {
        if (online) flushQueue();
        return;
    }
    online_ = online;
    if (online_) flushQueue();
}

QString ViewingProgressReporter::progressPath(const QString &videoId)
{
    return QStringLiteral("/api/activity/videos/%1/progress").arg(QString::fromLatin1(QUrl::toPercentEncoding(videoId)));
}

QList<QJsonObject> ViewingProgressReporter::pendingReports() const
{
    QList<QJsonObject> reports;
    for (const QueuedReport &queued : queue_) reports.append(queued.body);
    return reports;
}

QDateTime ViewingProgressReporter::nextReportedAt()
{
    QDateTime now = clock_();
    if (!now.isValid()) now = QDateTime::currentDateTimeUtc();
    now = now.toUTC();
    if (lastReportedAt_ && now <= *lastReportedAt_) {
        now = lastReportedAt_->addMSecs(1);
    }
    lastReportedAt_ = now;
    return now;
}

void ViewingProgressReporter::tick(double positionSeconds, bool playing)
{
    if (!isConfigured()) {
        lastSample_.reset();
        wasPlaying_ = false;
        playedMilliseconds_ = 0;
        return;
    }
    const QDateTime now = clock_().toUTC();
    if (lastSample_) {
        if (wasPlaying_ && playing) {
            const qint64 elapsed = lastSample_->msecsTo(now);
            if (elapsed > 0) playedMilliseconds_ += elapsed;
        }
    }
    lastSample_ = now;
    wasPlaying_ = playing;
    if (playing && playedMilliseconds_ >= kProgressIntervalMs) {
        playedMilliseconds_ = 0;
        action(QStringLiteral("progress"), positionSeconds);
    }
}

QJsonObject ViewingProgressReporter::buildReport(const QString &action, double positionSeconds)
{
    QJsonObject body;
    body.insert(QStringLiteral("titleKind"), titleKind_);
    body.insert(QStringLiteral("titleId"), titleId_);
    body.insert(QStringLiteral("positionSeconds"), positionSeconds);
    body.insert(QStringLiteral("action"), action);
    if (!sourceGeneration_.isEmpty()) body.insert(QStringLiteral("sourceGeneration"), sourceGeneration_);
    body.insert(QStringLiteral("reportedAt"), nextReportedAt().toString(Qt::ISODateWithMs));
    return body;
}

void ViewingProgressReporter::action(const QString &action, double positionSeconds)
{
    if (!isConfigured()) return;
    if (!std::isfinite(positionSeconds) || positionSeconds < 0) return;
    if (action != QStringLiteral("progress")) playedMilliseconds_ = 0;
    const QJsonObject body = buildReport(action, positionSeconds);
    queue_.append(QueuedReport{videoId_, body});
    emit reportQueued(body);
    emit pendingChanged();
    flushQueue();
}

void ViewingProgressReporter::scheduleFlush()
{
    if (flushScheduled_) return;
    flushScheduled_ = true;
    QMetaObject::invokeMethod(this, [this] {
        flushScheduled_ = false;
        flushQueue();
    }, Qt::QueuedConnection);
}

void ViewingProgressReporter::flush()
{
    flushQueue();
}

void ViewingProgressReporter::discardPending()
{
    ++queueSerial_;
    inFlight_ = false;
    if (queue_.isEmpty()) return;
    queue_.clear();
    emit pendingChanged();
}

void ViewingProgressReporter::send(const QString &videoId, const QJsonObject &body,
                                   std::function<void(bool ok, const QString &error)> done)
{
    if (sender_) {
        sender_(videoId, body, std::move(done));
        return;
    }
    if (api_ == nullptr) {
        if (done) done(false, QStringLiteral("No progress transport is available."));
        return;
    }
    api_->postJson(progressPath(videoId), body,
                   [done = std::move(done)](const core::ApiResponse &response) {
                       if (!done) return;
                       if (response.ok) {
                           done(true, {});
                       } else {
                           QString error = response.error;
                           if (error.isEmpty() && response.json.isObject()) {
                               const QJsonValue message = response.json.object().value(QStringLiteral("error")).toObject().value(QStringLiteral("message"));
                               if (message.isString()) error = message.toString();
                           }
                           if (error.isEmpty()) error = QStringLiteral("Progress report failed with status %1.").arg(response.status);
                           done(false, error);
                       }
                   });
}

void ViewingProgressReporter::flushQueue()
{
    if (!online_ || inFlight_ || queue_.isEmpty()) return;
    inFlight_ = true;
    const QueuedReport item = queue_.first();
    auto completed = std::make_shared<bool>(false);
    send(item.videoId, item.body, [this, completed, serial = queueSerial_](bool ok, const QString &error) {
        if (*completed || serial != queueSerial_) return;
        *completed = true;
        inFlight_ = false;
        if (!queue_.isEmpty()) {
            const QJsonObject sent = queue_.first().body;
            if (ok) {
                queue_.removeFirst();
                emit reportSent(sent);
                emit pendingChanged();
                scheduleFlush();
            } else {
                emit reportFailed(sent, error);
            }
        }
    });
}

} // namespace baander::playback
