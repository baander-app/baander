#include "core/catalog_grid_model.h"

#include "core/catalog_items.h"
#include "core/catalog_util.h"

#include <QJsonArray>
#include <QJsonObject>
#include <QPointer>

namespace baander::core {

CatalogGridModel::CatalogGridModel(QObject *parent)
    : QObject(parent)
{
}

CatalogGridModel::CatalogGridModel(ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api)
{
}

void CatalogGridModel::setApiClient(ApiClient *api)
{
    api_ = api;
    ++generation_;
}

void CatalogGridModel::setKind(const QString &kind)
{
    if (kind_ == kind) return;
    kind_ = kind;
    emit kindChanged();
}

void CatalogGridModel::setState(const QString &state)
{
    if (state_ == state) return;
    state_ = state;
    emit stateChanged();
}

void CatalogGridModel::setErrorMessage(const QString &message)
{
    if (errorMessage_ == message) return;
    errorMessage_ = message;
    emit errorMessageChanged();
}

void CatalogGridModel::load(const QString &kind)
{
    QString normalized = kind.trimmed().toLower();
    if (normalized == QStringLiteral("album")) normalized = QStringLiteral("albums");
    else if (normalized == QStringLiteral("artist")) normalized = QStringLiteral("artists");
    else if (normalized == QStringLiteral("playlist")) normalized = QStringLiteral("playlists");

    const quint64 generation = ++generation_;
    setKind(normalized);
    items_.clear();
    emit itemsChanged();
    setErrorMessage({});
    setState(QStringLiteral("loading"));

    if (normalized != QStringLiteral("albums") && normalized != QStringLiteral("artists")
        && normalized != QStringLiteral("playlists")) {
        setErrorMessage(QStringLiteral("Unknown catalog grid: %1").arg(kind));
        setState(QStringLiteral("rowError"));
        return;
    }
    if (api_ == nullptr) {
        setErrorMessage(QStringLiteral("No API client is available."));
        setState(QStringLiteral("rowError"));
        return;
    }

    QString path;
    if (normalized == QStringLiteral("albums")) {
        path = QStringLiteral("/api/albums/?sort=title&order=asc&limit=100");
    } else if (normalized == QStringLiteral("artists")) {
        path = QStringLiteral("/api/artists/?sort=name&order=asc&limit=100");
    } else {
        path = QStringLiteral("/api/playlists/?limit=100&offset=0");
    }

    QPointer<CatalogGridModel> self(this);
    api_->get(path, [self, generation, normalized](const ApiResponse &response) {
        if (!self || self->generation_ != generation) return;

        if (!response.ok) {
            self->setErrorMessage(apiErrorMessage(response, QStringLiteral("The catalog could not be loaded.")));
            self->setState(isUnreachable(response) ? QStringLiteral("serverUnreachable")
                                                   : QStringLiteral("rowError"));
            return;
        }

        QVariantList items;
        const QJsonArray data = response.json.object().value(QStringLiteral("data")).toArray();
        for (const QJsonValue &value : data) {
            if (!value.isObject()) continue;
            const QJsonObject object = value.toObject();
            if (normalized == QStringLiteral("albums")) items.append(albumItemFromJson(object));
            else if (normalized == QStringLiteral("artists")) items.append(artistItemFromJson(object));
            else items.append(playlistItemFromJson(object));
        }
        self->items_ = items;
        emit self->itemsChanged();
        self->setErrorMessage({});
        self->setState(items.isEmpty() ? QStringLiteral("empty") : QStringLiteral("ready"));
    });
}

void CatalogGridModel::reload()
{
    load(kind_);
}

} // namespace baander::core
