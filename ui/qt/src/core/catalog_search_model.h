#pragma once

#include "core/api_client.h"

#include <QObject>
#include <QString>
#include <QVariantList>

namespace baander::core {

/**
 * One search across the member's visible albums, artists, songs, movies and series.
 * Results are grouped by kind and flattened in results for previews; calls made with an
 * older query are dropped.
 */
class CatalogSearchModel : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString query READ query NOTIFY queryChanged)
    Q_PROPERTY(QVariantList groups READ groups NOTIFY resultsChanged)
    Q_PROPERTY(QVariantList results READ results NOTIFY resultsChanged)
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY errorMessageChanged)

public:
    explicit CatalogSearchModel(QObject *parent = nullptr);
    explicit CatalogSearchModel(ApiClient *api, QObject *parent = nullptr);

    void setApiClient(ApiClient *api);
    ApiClient *apiClient() const { return api_; }

    QString query() const { return query_; }
    QVariantList groups() const { return groups_; }
    QVariantList results() const { return results_; }
    QString state() const { return state_; }
    QString errorMessage() const { return errorMessage_; }

    Q_INVOKABLE void search(const QString &query);
    Q_INVOKABLE void clear();
    Q_INVOKABLE void retry();

signals:
    void queryChanged();
    void resultsChanged();
    void stateChanged();
    void errorMessageChanged();

private:
    struct GroupResult {
        bool ok = false;
        bool unreachable = false;
        QString error;
        QVariantList items;
    };

    void finishGroup(int index, const ApiResponse &response);
    void finishSearch();
    void setState(const QString &state);
    void setErrorMessage(const QString &message);

    ApiClient *api_ = nullptr;
    QString query_;
    QVariantList groups_;
    QVariantList results_;
    QString state_ = QStringLiteral("idle");
    QString errorMessage_;
    quint64 generation_ = 0;
    int pending_ = 0;
    QVector<GroupResult> groupResults_;
};

} // namespace baander::core
