#include "core/catalog_home_model.h"

#include "core/api_client.h"
#include "core/catalog_items.h"
#include "core/catalog_util.h"

#include <QJsonArray>
#include <QJsonObject>
#include <QPointer>

namespace baander::core {

namespace {

constexpr int kRowLimit = 20;

QVariantList albumIndexItems(const ApiResponse &response)
{
    QVariantList items;
    for (const QJsonValue &value : response.json.object().value(QStringLiteral("data")).toArray()) {
        if (value.isObject()) items.append(albumItemFromJson(value.toObject()));
    }
    return items;
}

QVariantList recentMusicItems(const ApiResponse &response)
{
    QVariantList items;
    for (const QJsonValue &value : response.json.object().value(QStringLiteral("data")).toArray()) {
        if (value.isObject()) items.append(recentMusicItemFromJson(value.toObject()));
    }
    return items;
}

} // namespace

CatalogHomeModel::CatalogHomeModel(QObject *parent)
    : QObject(parent)
{
}

CatalogHomeModel::CatalogHomeModel(ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api)
{
}

void CatalogHomeModel::setApiClient(ApiClient *api)
{
    api_ = api;
    ++generation_;
    pending_ = 0;
    setState(QStringLiteral("loading"));
}

void CatalogHomeModel::setState(const QString &state)
{
    if (state_ == state) return;
    state_ = state;
    emit stateChanged();
}

void CatalogHomeModel::setErrorMessage(const QString &message)
{
    if (errorMessage_ == message) return;
    errorMessage_ = message;
    emit errorMessageChanged();
}

void CatalogHomeModel::reload()
{
    const quint64 generation = ++generation_;
    pending_ = 0;
    results_ = QVector<RowResult>(4);
    rows_.clear();
    emit rowsChanged();
    setErrorMessage({});
    setState(QStringLiteral("loading"));

    if (api_ == nullptr) {
        setErrorMessage(QStringLiteral("No API client is available."));
        setState(QStringLiteral("rowError"));
        return;
    }

    pending_ = 4;
    const QList<QPair<int, QString>> requests{
        {0, QStringLiteral("/api/user/recent?mediaType=music&limit=%1").arg(kRowLimit)},
        {1, QStringLiteral("/api/albums/?sort=added&order=desc&limit=%1").arg(kRowLimit)},
        {2, QStringLiteral("/api/user/albums/not-played")},
        {3, QStringLiteral("/api/user/albums/loved?page=1&limit=%1").arg(kRowLimit)},
    };
    QPointer<CatalogHomeModel> self(this);
    for (const auto &[index, path] : requests) {
        api_->get(path, [self, generation, index](const ApiResponse &response) {
            if (!self || self->generation_ != generation) return;
            self->finishRow(index, response);
        });
    }
}

void CatalogHomeModel::finishRow(int index, const ApiResponse &response)
{
    if (index < 0 || index >= results_.size()) return;
    RowResult result;
    result.ok = response.ok;
    result.unreachable = !response.ok && isUnreachable(response);
    if (!response.ok) {
        result.error = apiErrorMessage(response, QStringLiteral("This row could not be loaded."));
    } else {
        switch (index) {
        case 0:
        case 2:
            result.items = recentMusicItems(response);
            break;
        case 1:
        case 3:
            result.items = albumIndexItems(response);
            break;
        default:
            break;
        }
    }
    results_[index] = std::move(result);
    if (--pending_ <= 0) finishLoad();
}

void CatalogHomeModel::finishLoad()
{
    static const QStringList ids{
        QStringLiteral("recentlyPlayed"),
        QStringLiteral("recentlyAdded"),
        QStringLiteral("notPlayed"),
        QStringLiteral("favourites"),
    };
    static const QStringList titles{
        QStringLiteral("Recently played"),
        QStringLiteral("Recently added"),
        QStringLiteral("Not played in a while"),
        QStringLiteral("Favourites"),
    };

    QVariantList rows;
    bool anyFailed = false;
    bool anyUnreachable = false;
    QString error;
    for (int i = 0; i < results_.size(); ++i) {
        const RowResult &result = results_.at(i);
        if (!result.ok) {
            anyFailed = true;
            anyUnreachable = anyUnreachable || result.unreachable;
            if (error.isEmpty()) error = result.error;
            continue;
        }
        if (result.items.isEmpty()) continue;
        QVariantMap row;
        row.insert(QStringLiteral("id"), ids.at(i));
        row.insert(QStringLiteral("title"), titles.at(i));
        row.insert(QStringLiteral("tileKind"), QStringLiteral("square"));
        row.insert(QStringLiteral("items"), result.items);
        rows.append(row);
    }

    rows_ = rows;
    emit rowsChanged();

    if (anyFailed) {
        setErrorMessage(error);
        setState(anyUnreachable ? QStringLiteral("serverUnreachable") : QStringLiteral("rowError"));
        return;
    }
    setErrorMessage({});
    setState(rows_.isEmpty() ? QStringLiteral("emptyHome") : QStringLiteral("ready"));
}

} // namespace baander::core
