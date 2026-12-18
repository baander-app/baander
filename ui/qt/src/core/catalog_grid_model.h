#pragma once

#include "core/api_client.h"

#include <QObject>
#include <QString>
#include <QVariantList>

namespace baander::core {

/**
 * A–Z grids of the member's catalog: albums, artists or playlists from the catalog index
 * routes, sorted for letter navigation. switchTo() loads one kind at a time.
 */
class CatalogGridModel : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString kind READ kind NOTIFY kindChanged)
    Q_PROPERTY(QVariantList items READ items NOTIFY itemsChanged)
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY errorMessageChanged)

public:
    explicit CatalogGridModel(QObject *parent = nullptr);
    explicit CatalogGridModel(ApiClient *api, QObject *parent = nullptr);

    void setApiClient(ApiClient *api);
    ApiClient *apiClient() const { return api_; }

    QString kind() const { return kind_; }
    QVariantList items() const { return items_; }
    QString state() const { return state_; }
    QString errorMessage() const { return errorMessage_; }

    Q_INVOKABLE void load(const QString &kind);
    Q_INVOKABLE void reload();

signals:
    void kindChanged();
    void itemsChanged();
    void stateChanged();
    void errorMessageChanged();

private:
    void setKind(const QString &kind);
    void setState(const QString &state);
    void setErrorMessage(const QString &message);

    ApiClient *api_ = nullptr;
    QString kind_ = QStringLiteral("albums");
    QVariantList items_;
    QString state_ = QStringLiteral("loading");
    QString errorMessage_;
    quint64 generation_ = 0;
};

} // namespace baander::core
