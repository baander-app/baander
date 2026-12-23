#include "core/catalog_model.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <QPointer>

#include <utility>

namespace baander::core {

CatalogModel::CatalogModel(ApiClient *api, QObject *parent, QString state) : QObject(parent), api_(api), state_(std::move(state)) {}

void CatalogModel::setApiClient(ApiClient *api)
{
    api_ = api;
    drop();
}

void CatalogModel::read(const Read &read, client::Catalog::Done done)
{
    drop();
    settle(QStringLiteral("loading"));
    if (api_ == nullptr) return settle(QStringLiteral("rowError"), QStringLiteral("No API client is available."));
    client::Catalog catalog(appLoop(), api_->coreClient());
    read(catalog, [self = QPointer(this), generation = generation_, done = std::move(done)](client::CatalogPage page) {
        if (self && self->generation_ == generation) done(std::move(page));
    });
}

void CatalogModel::settle(const QString &state, const QString &errorMessage)
{
    if (std::exchange(errorMessage_, errorMessage) != errorMessage) emit errorMessageChanged();
    if (std::exchange(state_, state) != state) emit stateChanged();
}

void CatalogModel::settle(const client::Failure &failure)
{
    settle(client::isUnreachable(failure) ? QStringLiteral("serverUnreachable") : QStringLiteral("rowError"), toQt(failure.message));
}

} // namespace baander::core
