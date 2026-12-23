#pragma once

#include "core/catalog_model.h"

#include <QVariantList>

namespace baander::core {

/** A–Z grids of the member's catalog: albums, artists or playlists, sorted for letter navigation. */
class CatalogGridModel : public CatalogModel
{
    Q_OBJECT
    Q_PROPERTY(QString kind READ kind NOTIFY kindChanged)
    Q_PROPERTY(QVariantList items READ items NOTIFY itemsChanged)

public:
    explicit CatalogGridModel(QObject *parent = nullptr);
    explicit CatalogGridModel(ApiClient *api, QObject *parent = nullptr);

    QString kind() const { return kind_; }
    QVariantList items() const { return items_; }

    Q_INVOKABLE void load(const QString &kind);
    Q_INVOKABLE void reload();

signals:
    void kindChanged();
    void itemsChanged();

private:
    QString kind_ = QStringLiteral("albums");
    QVariantList items_;
};

} // namespace baander::core
