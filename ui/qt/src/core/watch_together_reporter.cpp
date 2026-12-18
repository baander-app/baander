#include "core/watch_together_reporter.h"

#include <QJsonValue>
#include <QPointer>
#include <QUrl>

#include <cmath>

namespace baander::core {

namespace {

QString encodedId(const QString &value)
{
    return QString::fromLatin1(QUrl::toPercentEncoding(value));
}

QString responseError(const ApiResponse &response)
{
    QString message = response.error;
    if (message.isEmpty() && response.json.isObject()) {
        const QJsonValue error = response.json.object().value(QStringLiteral("error"));
        if (error.isObject()) message = error.toObject().value(QStringLiteral("message")).toString();
        else if (error.isString()) message = error.toString();
    }
    if (message.isEmpty() && response.status > 0) {
        message = QStringLiteral("The report failed with status %1.").arg(response.status);
    }
    if (message.isEmpty()) message = QStringLiteral("The report failed.");
    return message;
}

} // namespace

WatchTogetherReporter::WatchTogetherReporter(WatchTogether *group, QObject *parent)
    : QObject(parent)
    , group_(group)
    , clock_([] { return QDateTime::currentDateTimeUtc(); })
{
}

void WatchTogetherReporter::setClock(Clock clock)
{
    clock_ = clock ? std::move(clock) : Clock([] { return QDateTime::currentDateTimeUtc(); });
}

QString WatchTogetherReporter::progressPath(const QString &videoId)
{
    return QStringLiteral("/api/activity/videos/%1/progress").arg(encodedId(videoId));
}

QString WatchTogetherReporter::creditsPath(const QString &videoId)
{
    return QStringLiteral("/api/activity/videos/%1/credits").arg(encodedId(videoId));
}

void WatchTogetherReporter::beginTitle(const QString &videoId, const QString &titleKind,
                                       const QString &titleId, const QString &episodeId)
{
    videoId_ = videoId;
    titleKind_ = titleKind;
    titleId_ = titleId;
    episodeId_ = episodeId;
    creditsReported_ = false;
}

QStringList WatchTogetherReporter::progressRecipients(const QString &mediaKind) const
{
    if (group_ == nullptr || !group_->isWatchingTogether()) return {};
    const QString kind = mediaKind.isEmpty() ? titleKind_ : mediaKind;
    QStringList recipients;
    for (const QString &id : group_->creditedMemberIds(kind)) {
        if (id == group_->starterId()) continue;
        if (excludedMemberIds_.contains(id)) continue;
        recipients.append(id);
    }
    return recipients;
}

QStringList WatchTogetherReporter::creditsRecipients() const
{
    if (group_ == nullptr || !group_->isWatchingTogether()) return {};
    if (titleKind_ != QStringLiteral("episode")) return {};
    QStringList recipients;
    for (const QString &id : group_->creditedMemberIds(QStringLiteral("episode"))) {
        if (id == group_->starterId()) continue;
        if (excludedMemberIds_.contains(id)) continue;
        recipients.append(id);
    }
    return recipients;
}

void WatchTogetherReporter::mirrorProgress(const QJsonObject &starterReport, const QString &mediaKind)
{
    if (videoId_.isEmpty()) return;
    const QStringList recipients = progressRecipients(mediaKind);
    if (recipients.isEmpty()) return;
    QJsonObject body = starterReport;
    body.remove(QStringLiteral("sourceGeneration"));
    const QString path = progressPath(videoId_);
    for (const QString &memberId : recipients) sendReport(memberId, path, body);
}

QString WatchTogetherReporter::resolvedEpisodeId() const
{
    if (!episodeId_.isEmpty()) return episodeId_;
    if (titleKind_ == QStringLiteral("episode")) return titleId_;
    return {};
}

void WatchTogetherReporter::reportCredits(double positionSeconds, const QString &reportedAt)
{
    reportCredits(resolvedEpisodeId(), positionSeconds, reportedAt);
}

void WatchTogetherReporter::reportCredits(const QString &episodeId, double positionSeconds,
                                          const QString &reportedAt)
{
    if (videoId_.isEmpty() || titleKind_ != QStringLiteral("episode") || episodeId.isEmpty()) return;
    if (!std::isfinite(positionSeconds) || positionSeconds < 0) return;
    if (group_ == nullptr || !group_->isWatchingTogether()) return;
    if (creditsReported_) return;
    creditsReported_ = true;

    const QStringList recipients = creditsRecipients();
    if (recipients.isEmpty()) return;

    QDateTime now = clock_();
    if (!now.isValid()) now = QDateTime::currentDateTimeUtc();
    const QString timestamp = reportedAt.isEmpty()
                                  ? now.toUTC().toString(Qt::ISODateWithMs)
                                  : reportedAt;
    const QJsonObject body{
        {QStringLiteral("episodeId"), episodeId},
        {QStringLiteral("positionSeconds"), positionSeconds},
        {QStringLiteral("reportedAt"), timestamp},
    };
    const QString path = creditsPath(videoId_);
    for (const QString &memberId : recipients) sendReport(memberId, path, body);
}

void WatchTogetherReporter::sendReport(const QString &memberId, const QString &path,
                                       const QJsonObject &body)
{
    emit reportQueued(memberId, path, body);
    if (queue_) {
        queue_(memberId, path, body);
        return;
    }
    if (sender_) {
        QPointer<WatchTogetherReporter> self(this);
        sender_(memberId, path, body, [self, memberId, path](bool ok, const QString &error) {
            if (!self) return;
            if (ok) emit self->reportSent(memberId, path);
            else emit self->reportFailed(memberId, path, error);
        });
        return;
    }
    ApiClient *api = apiResolver_ ? apiResolver_(memberId) : nullptr;
    if (api == nullptr) {
        emit reportFailed(memberId, path, QStringLiteral("No authenticated API client is available."));
        return;
    }
    QPointer<WatchTogetherReporter> self(this);
    api->postJson(path, body, [self, memberId, path](const ApiResponse &response) {
        if (!self) return;
        if (response.ok) emit self->reportSent(memberId, path);
        else emit self->reportFailed(memberId, path, responseError(response));
    });
}

} // namespace baander::core
