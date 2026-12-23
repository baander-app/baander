#include "core/catalog_search_model.h"

#include "core/bridge/convert.h"

#include <QVariantMap>

#include <utility>

namespace baander::core {

CatalogSearchModel::CatalogSearchModel(QObject *parent) : CatalogSearchModel(nullptr, parent) {}

CatalogSearchModel::CatalogSearchModel(ApiClient *api, QObject *parent) : CatalogModel(api, parent, QStringLiteral("idle")) {}

void CatalogSearchModel::setQuery(const QString &query)
{
    if (std::exchange(query_, query) != query) emit queryChanged();
}

void CatalogSearchModel::show(const QVariantList &groups)
{
    if (groups.isEmpty() && groups_.isEmpty()) return;
    groups_.clear();
    results_.clear();
    for (const QVariant &row : groups) {
        QVariantMap group = row.toMap();
        group.insert(QStringLiteral("kind"), group.value(QStringLiteral("id")));
        groups_.append(group);
        results_.append(group.value(QStringLiteral("items")).toList());
    }
    emit resultsChanged();
}

void CatalogSearchModel::clear()
{
    drop();
    setQuery({});
    show({});
    settle(QStringLiteral("idle"));
}

void CatalogSearchModel::retry()
{
    if (!query_.isEmpty()) search(query_);
}

void CatalogSearchModel::search(const QString &query)
{
    const QString words = query.trimmed();
    if (words.isEmpty()) return clear();
    setQuery(words);
    show({});
    read([words = toCore(words)](client::Catalog &catalog, client::Catalog::Done done) { catalog.search(words, std::move(done)); },
         [this](const client::CatalogPage &page) {
             show(tracksToQt(page.value.items()));
             if (!groups_.isEmpty()) settle(QStringLiteral("ready"));
             else if (page.failure) settle(*page.failure);
             else settle(QStringLiteral("noResults"));
         });
}

} // namespace baander::core
