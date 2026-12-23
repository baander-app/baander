#include "core/catalog_grid_model.h"

#include "core/bridge/convert.h"

#include <QStringList>

#include <utility>

namespace baander::core {

CatalogGridModel::CatalogGridModel(QObject *parent) : CatalogGridModel(nullptr, parent) {}

CatalogGridModel::CatalogGridModel(ApiClient *api, QObject *parent) : CatalogModel(api, parent) {}

void CatalogGridModel::load(const QString &kind)
{
    static const QStringList kinds{QStringLiteral("albums"), QStringLiteral("artists"), QStringLiteral("playlists")};
    QString plural = kind.trimmed().toLower();
    if (!plural.endsWith(u's')) plural.append(u's');
    if (std::exchange(kind_, plural) != plural) emit kindChanged();
    items_.clear();
    emit itemsChanged();
    if (!kinds.contains(plural)) {
        drop();
        return settle(QStringLiteral("rowError"), QStringLiteral("Unknown catalog grid: %1").arg(kind));
    }
    read([kind = toCore(plural)](client::Catalog &catalog, client::Catalog::Done done) { catalog.grid(kind, std::move(done)); },
         [this](const client::CatalogPage &page) {
             if (page.failure) return settle(*page.failure);
             items_ = tracksToQt(page.value.items());
             emit itemsChanged();
             settle(items_.isEmpty() ? QStringLiteral("empty") : QStringLiteral("ready"));
         });
}

void CatalogGridModel::reload()
{
    load(kind_);
}

} // namespace baander::core
