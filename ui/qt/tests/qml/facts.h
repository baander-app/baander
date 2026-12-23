#pragma once

#include "core/bridge/convert.h"

#include "baander/client/library/media_facts.h"
#include "baander/client/library/movies.h"
#include "baander/client/library/series.h"
#include "baander/client/library/viewing.h"

#include <QJsonObject>
#include <QObject>
#include <QVariantMap>

namespace baander::desktop::test {

/** Rows as the television's pages get them: a test gives the server's members and has the client core's added. */
class Facts : public QObject
{
    Q_OBJECT

public:
    Q_INVOKABLE static QVariantMap movie(const QVariantMap &row) { return described(row, client::describeMovie); }
    Q_INVOKABLE static QVariantMap episode(const QVariantMap &row) { return described(row, client::describeEpisode); }
    Q_INVOKABLE static QVariantMap credit(const QVariantMap &row) { return described(row, client::describeCredit); }
    Q_INVOKABLE static QVariantMap viewingItem(const QVariantMap &row) { return described(row, client::describeViewingItem); }
    /** A series with all its episodes and the rows to watch next. */
    Q_INVOKABLE static QVariantMap series(const QVariantMap &row, const QVariantList &episodes = {}, const QVariantList &upNext = {})
    {
        client::Json json = toCore(row);
        client::describeSeries(json);
        client::describeEpisodesOf(json, core::tracksToCore(episodes), core::tracksToCore(upNext));
        return core::objectToQt(json).toVariantMap();
    }

private:
    static client::Json toCore(const QVariantMap &row) { return core::jsonToCore(QJsonObject::fromVariantMap(row)); }
    static QVariantMap described(const QVariantMap &row, void (*describe)(client::Json &))
    {
        client::Json json = toCore(row);
        describe(json);
        return core::objectToQt(json).toVariantMap();
    }
};

} // namespace baander::desktop::test
