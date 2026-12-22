#pragma once

#include "core/api_client.h"

#include "baander/client/media/player_preferences_sync.h"

#include <QJsonObject>
#include <QObject>

#include <optional>

namespace baander::playback {

/** The client core's PlayerPreferencesSync of the member whose ApiClient is set. */
class PlayerPreferencesSync : public QObject
{
    Q_OBJECT

public:
    using QObject::QObject;

    /** Drops the pending changes, which belong to the previous client's member. */
    void setApiClient(core::ApiClient *api);
    void load();
    void change(const QJsonObject &values);
    QJsonObject payload() const;

signals:
    void loaded(const QJsonObject &payload);

private:
    std::optional<client::PlayerPreferencesSync> sync_;
    client::Connection loaded_;
    QMetaObject::Connection apiDestroyed_;
};

} // namespace baander::playback
