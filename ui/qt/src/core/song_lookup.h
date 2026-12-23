#pragma once

#include "core/api_client.h"
#include "core/bridge/convert.h"

#include "baander/client/playback/song_lookup.h"

#include <QObject>
#include <QPointer>
#include <QString>
#include <QStringList>
#include <QVariantList>

#include <functional>

namespace baander::core {

/** The client core's SongLookup in Qt's types. */
class SongLookup : public QObject
{
    Q_OBJECT

public:
    explicit SongLookup(QObject *parent = nullptr);

    client::SongLookup &coreLookup() { return lookup_; }

    void setApiClient(ApiClient *api);
    void remember(const QVariantList &tracks);
    /** Unlike the core it answers for known songs before it returns, so that a queue of them is shown at once. */
    void resolve(const QStringList &ids, std::function<void(bool ok)> done);
    QVariantList tracks(const QStringList &ids) const;
    bool isKnown(const QString &id) const { return lookup_.isKnown(toCore(id)); }

private:
    QPointer<ApiClient> api_;
    client::SongLookup lookup_;
};

} // namespace baander::core
