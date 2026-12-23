#include "core/catalog_home_model.h"

#include "core/bridge/convert.h"

#include <QVariantMap>

#include <utility>

namespace baander::core {

CatalogHomeModel::CatalogHomeModel(QObject *parent) : CatalogHomeModel(nullptr, parent) {}

CatalogHomeModel::CatalogHomeModel(ApiClient *api, QObject *parent) : CatalogModel(api, parent) {}

void CatalogHomeModel::setApiClient(ApiClient *api)
{
    CatalogModel::setApiClient(api);
    settle(QStringLiteral("loading"));
}

void CatalogHomeModel::reload()
{
    rows_.clear();
    emit rowsChanged();
    read([](client::Catalog &catalog, client::Catalog::Done done) { catalog.home(std::move(done)); }, [this](const client::CatalogPage &page) {
        for (const QVariant &row : tracksToQt(page.value.items())) {
            QVariantMap tiles = row.toMap();
            tiles.insert(QStringLiteral("tileKind"), QStringLiteral("square"));
            rows_.append(tiles);
        }
        emit rowsChanged();
        if (page.failure) settle(*page.failure);
        else settle(rows_.isEmpty() ? QStringLiteral("emptyHome") : QStringLiteral("ready"));
    });
}

} // namespace baander::core
