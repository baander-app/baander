#pragma once

#include "core/api_client.h"

#include <QObject>
#include <QString>
#include <QVariantList>

#include <QVector>

namespace baander::core {

class ApiClient;

/**
 * The Music home's four rows from the member's own history and library: recently played,
 * recently added, albums not played in a while and favourites. Rows with no items are left
 * out of rows(); no recommendation route is called while mixes do not exist.
 */
class CatalogHomeModel : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QVariantList rows READ rows NOTIFY rowsChanged)
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY errorMessageChanged)

public:
    explicit CatalogHomeModel(QObject *parent = nullptr);
    explicit CatalogHomeModel(ApiClient *api, QObject *parent = nullptr);

    void setApiClient(ApiClient *api);
    ApiClient *apiClient() const { return api_; }

    QVariantList rows() const { return rows_; }
    QString state() const { return state_; }
    QString errorMessage() const { return errorMessage_; }

    Q_INVOKABLE void reload();

signals:
    void rowsChanged();
    void stateChanged();
    void errorMessageChanged();

private:
    struct RowResult {
        bool ok = false;
        bool unreachable = false;
        QString error;
        QVariantList items;
    };

    void finishRow(int index, const ApiResponse &response);
    void finishLoad();
    void setState(const QString &state);
    void setErrorMessage(const QString &message);

    ApiClient *api_ = nullptr;
    QVariantList rows_;
    QString state_ = QStringLiteral("loading");
    QString errorMessage_;
    quint64 generation_ = 0;
    int pending_ = 0;
    QVector<RowResult> results_;
};

} // namespace baander::core
