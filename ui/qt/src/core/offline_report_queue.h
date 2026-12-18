#pragma once

#include <QJsonObject>
#include <QList>
#include <QObject>
#include <QString>

#include <functional>

namespace baander::core {

class ApiClient;

struct QueuedReport
{
    QString path;
    QJsonObject body;
};

/**
 * Keeps reports produced while the member's socket is down, with their bodies untouched (a
 * report's own `reportedAt` stays what the player observed), and sends them in order once the
 * socket carries an answered registration again.
 */
class OfflineReportQueue : public QObject
{
    Q_OBJECT

public:
    explicit OfflineReportQueue(QObject *parent = nullptr);

    void enqueue(const QString &path, const QJsonObject &body);
    void flush();
    void clear();
    bool isEmpty() const { return reports_.isEmpty(); }
    int size() const { return static_cast<int>(reports_.size()); }
    QList<QueuedReport> reports() const { return reports_; }

    /** A predicate that says whether reports may be sent now, usually "the socket is registered". */
    void setReadyPredicate(std::function<bool()> ready);
    void setApiClient(ApiClient *api);

signals:
    void reportDelivered(const QString &path, const QJsonObject &body);
    void reportFailed(const QString &path, const QString &error);
    void drained();

private:
    void sendNext();

    QList<QueuedReport> reports_;
    std::function<bool()> ready_;
    ApiClient *api_ = nullptr;
    bool flushing_ = false;
};

} // namespace baander::core
