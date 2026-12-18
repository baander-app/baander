#include "core/catalog_search_model.h"

#include "core/catalog_items.h"
#include "core/catalog_util.h"

#include <QJsonArray>
#include <QJsonObject>
#include <QPointer>
#include <QUrlQuery>

namespace baander::core {

namespace {

QString queryPath(const QString &path, const QString &query, const QString &extra = {})
{
    QUrlQuery parameters;
    parameters.addQueryItem(QStringLiteral("q"), query);
    if (!extra.isEmpty()) {
        const QUrlQuery extraQuery(extra);
        for (const auto &item : extraQuery.queryItems(QUrl::FullyEncoded)) parameters.addQueryItem(item.first, item.second);
    }
    return path + QStringLiteral("?") + parameters.toString(QUrl::FullyEncoded);
}

} // namespace

CatalogSearchModel::CatalogSearchModel(QObject *parent)
    : QObject(parent)
{
}

CatalogSearchModel::CatalogSearchModel(ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api)
{
}

void CatalogSearchModel::setApiClient(ApiClient *api)
{
    api_ = api;
    ++generation_;
}

void CatalogSearchModel::setState(const QString &state)
{
    if (state_ == state) return;
    state_ = state;
    emit stateChanged();
}

void CatalogSearchModel::setErrorMessage(const QString &message)
{
    if (errorMessage_ == message) return;
    errorMessage_ = message;
    emit errorMessageChanged();
}

void CatalogSearchModel::clear()
{
    ++generation_;
    pending_ = 0;
    if (!query_.isEmpty()) {
        query_.clear();
        emit queryChanged();
    }
    if (!groups_.isEmpty() || !results_.isEmpty()) {
        groups_.clear();
        results_.clear();
        emit resultsChanged();
    }
    setErrorMessage({});
    setState(QStringLiteral("idle"));
}

void CatalogSearchModel::retry()
{
    if (!query_.isEmpty()) search(query_);
}

void CatalogSearchModel::search(const QString &query)
{
    const QString trimmed = query.trimmed();
    if (trimmed.isEmpty()) {
        clear();
        return;
    }

    const quint64 generation = ++generation_;
    if (query_ != trimmed) {
        query_ = trimmed;
        emit queryChanged();
    }
    pending_ = 0;
    groupResults_ = QVector<GroupResult>(5);
    if (!groups_.isEmpty() || !results_.isEmpty()) {
        groups_.clear();
        results_.clear();
        emit resultsChanged();
    }
    setErrorMessage({});
    setState(QStringLiteral("loading"));

    if (api_ == nullptr) {
        setErrorMessage(QStringLiteral("No API client is available."));
        setState(QStringLiteral("rowError"));
        return;
    }

    pending_ = 5;
    const QList<QPair<int, QString>> requests{
        {0, queryPath(QStringLiteral("/api/albums/"), trimmed, QStringLiteral("limit=20&sort=title&order=asc"))},
        {1, queryPath(QStringLiteral("/api/artists/"), trimmed, QStringLiteral("limit=20&sort=name&order=asc"))},
        {2, queryPath(QStringLiteral("/api/songs/"), trimmed, QStringLiteral("limit=20&sort=title&order=asc"))},
        {3, queryPath(QStringLiteral("/api/movies/search"), trimmed)},
        {4, queryPath(QStringLiteral("/api/tv/series"), trimmed, QStringLiteral("limit=20"))},
    };
    QPointer<CatalogSearchModel> self(this);
    for (const auto &[index, path] : requests) {
        api_->get(path, [self, generation, index](const ApiResponse &response) {
            if (!self || self->generation_ != generation) return;
            self->finishGroup(index, response);
        });
    }
}

void CatalogSearchModel::finishGroup(int index, const ApiResponse &response)
{
    if (index < 0 || index >= groupResults_.size()) return;
    GroupResult result;
    result.ok = response.ok;
    result.unreachable = !response.ok && isUnreachable(response);
    if (!response.ok) {
        result.error = apiErrorMessage(response, QStringLiteral("This search group could not be loaded."));
    } else {
        switch (index) {
        case 0: {
            for (const QJsonValue &value : response.json.object().value(QStringLiteral("data")).toArray()) {
                if (value.isObject()) result.items.append(albumItemFromJson(value.toObject()));
            }
            break;
        }
        case 1: {
            for (const QJsonValue &value : response.json.object().value(QStringLiteral("data")).toArray()) {
                if (value.isObject()) result.items.append(artistItemFromJson(value.toObject()));
            }
            break;
        }
        case 2: {
            for (const QJsonValue &value : response.json.object().value(QStringLiteral("data")).toArray()) {
                if (value.isObject()) result.items.append(songItemFromJson(value.toObject()));
            }
            break;
        }
        case 3: {
            const QJsonArray movies = response.json.object()
                                          .value(QStringLiteral("data"))
                                          .toObject()
                                          .value(QStringLiteral("movies"))
                                          .toArray();
            for (const QJsonValue &value : movies) {
                if (value.isObject()) result.items.append(movieItemFromJson(value.toObject()));
            }
            break;
        }
        case 4: {
            for (const QJsonValue &value : response.json.object().value(QStringLiteral("data")).toArray()) {
                if (value.isObject()) result.items.append(seriesItemFromJson(value.toObject()));
            }
            break;
        }
        default:
            break;
        }
    }
    groupResults_[index] = std::move(result);
    if (--pending_ <= 0) finishSearch();
}

void CatalogSearchModel::finishSearch()
{
    static const QStringList ids{
        QStringLiteral("albums"),
        QStringLiteral("artists"),
        QStringLiteral("songs"),
        QStringLiteral("movies"),
        QStringLiteral("series"),
    };
    static const QStringList titles{
        QStringLiteral("Albums"),
        QStringLiteral("Artists"),
        QStringLiteral("Songs"),
        QStringLiteral("Movies"),
        QStringLiteral("Series"),
    };

    QVariantList groups;
    QVariantList flat;
    bool anyFailed = false;
    bool anyUnreachable = false;
    QString error;
    for (int i = 0; i < groupResults_.size(); ++i) {
        const GroupResult &result = groupResults_.at(i);
        if (!result.ok) {
            anyFailed = true;
            anyUnreachable = anyUnreachable || result.unreachable;
            if (error.isEmpty()) error = result.error;
            continue;
        }
        if (result.items.isEmpty()) continue;
        QVariantMap group;
        group.insert(QStringLiteral("id"), ids.at(i));
        group.insert(QStringLiteral("title"), titles.at(i));
        group.insert(QStringLiteral("kind"), ids.at(i));
        group.insert(QStringLiteral("items"), result.items);
        groups.append(group);
        for (const QVariant &item : result.items) flat.append(item);
    }

    groups_ = groups;
    results_ = flat;
    emit resultsChanged();

    if (anyFailed && groups_.isEmpty()) {
        setErrorMessage(error);
        setState(anyUnreachable ? QStringLiteral("serverUnreachable") : QStringLiteral("rowError"));
    } else if (groups_.isEmpty()) {
        setErrorMessage({});
        setState(QStringLiteral("noResults"));
    } else {
        setErrorMessage({});
        setState(QStringLiteral("ready"));
    }
}

} // namespace baander::core
