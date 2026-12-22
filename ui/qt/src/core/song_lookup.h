#pragma once

#include "core/api_client.h"

#include <QHash>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QStringList>
#include <QVariantList>
#include <QVariantMap>

#include <functional>

namespace baander::core {

/**
 * Turns the song ids of a queue that comes from another device into the track maps of
 * PlaybackQueue. Songs already seen in this device's own queues keep the maps they had there.
 */
class SongLookup : public QObject
{
    Q_OBJECT

public:
    explicit SongLookup(QObject *parent = nullptr);

    /** Another client means another account, whose library may differ. */
    void setApiClient(ApiClient *api);
    void remember(const QVariantList &tracks);
    /**
     * Reads the unknown ones of these songs. `done(false)` means the server did not answer; a lookup
     * that is deleted before the answer calls nothing.
     */
    void resolve(const QStringList &ids, std::function<void(bool ok)> done);
    /** The songs in this order; one the library no longer has is there as unavailable. */
    QVariantList tracks(const QStringList &ids) const;
    bool isKnown(const QString &id) const { return tracks_.contains(id); }

private:
    void readPage(QStringList missing, std::function<void(bool ok)> done);

    QPointer<ApiClient> api_;
    QHash<QString, QVariantMap> tracks_;
    quint64 generation_ = 0;
};

} // namespace baander::core
