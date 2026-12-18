#pragma once

#include "core/api_client.h"
#include "core/watch_together.h"

#include <QDateTime>
#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QStringList>

#include <functional>

namespace baander::core {

/**
 * Sends the watching-together reports that the starter's playback reporter does not send:
 * one progress report per other credited member without `sourceGeneration`, and one credits
 * report per non-starter when the credits countdown fires. Members outside the title's
 * libraries are excluded, and music credits only the member who started it.
 */
class WatchTogetherReporter : public QObject
{
    Q_OBJECT

public:
    using ApiResolver = std::function<ApiClient *(const QString &memberId)>;
    using Sender = std::function<void(const QString &memberId, const QString &path,
                                      const QJsonObject &body,
                                      std::function<void(bool ok, const QString &error)> done)>;
    using Queue = std::function<void(const QString &memberId, const QString &path,
                                     const QJsonObject &body)>;
    using Clock = std::function<QDateTime()>;

    explicit WatchTogetherReporter(WatchTogether *group = nullptr, QObject *parent = nullptr);

    void setGroup(WatchTogether *group) { group_ = group; }
    WatchTogether *group() const { return group_; }
    void setApiResolver(ApiResolver resolver) { apiResolver_ = std::move(resolver); }
    void setSender(Sender sender) { sender_ = std::move(sender); }
    void setQueue(Queue queue) { queue_ = std::move(queue); }
    void setClock(Clock clock);

    /** Starts reporting for one video item; a new item resets the once-per-item credits guard. */
    void beginTitle(const QString &videoId, const QString &titleKind, const QString &titleId,
                    const QString &episodeId);
    void setExcludedMemberIds(const QStringList &memberIds) { excludedMemberIds_ = memberIds; }
    void clearExcludedMemberIds() { excludedMemberIds_.clear(); }
    QStringList excludedMemberIds() const { return excludedMemberIds_; }

    QString videoId() const { return videoId_; }
    QString titleKind() const { return titleKind_; }
    QString titleId() const { return titleId_; }
    QString episodeId() const { return episodeId_; }

    /** All credited members other than the starter, excluding members without title access. */
    QStringList progressRecipients(const QString &mediaKind = {}) const;
    QStringList creditsRecipients() const;

    /**
     * Mirrors the starter's progress report to every credited member other than the starter.
     * Non-starter reports omit `sourceGeneration`.
     */
    void mirrorProgress(const QJsonObject &starterReport, const QString &mediaKind = {});
    /** Sends the per-member credits report to every non-starter credited member once. */
    void reportCredits(double positionSeconds, const QString &reportedAt = {});
    void reportCredits(const QString &episodeId, double positionSeconds,
                       const QString &reportedAt = {});

    bool creditsReported() const { return creditsReported_; }
    static QString progressPath(const QString &videoId);
    static QString creditsPath(const QString &videoId);

signals:
    void reportQueued(const QString &memberId, const QString &path, const QJsonObject &body);
    void reportSent(const QString &memberId, const QString &path);
    void reportFailed(const QString &memberId, const QString &path, const QString &error);

private:
    void sendReport(const QString &memberId, const QString &path, const QJsonObject &body);
    QString resolvedEpisodeId() const;

    WatchTogether *group_ = nullptr;
    ApiResolver apiResolver_;
    Sender sender_;
    Queue queue_;
    Clock clock_;

    QString videoId_;
    QString titleKind_;
    QString titleId_;
    QString episodeId_;
    QStringList excludedMemberIds_;
    bool creditsReported_ = false;
};

} // namespace baander::core
