#pragma once

#include "core/bridge/convert.h"

#include "baander/client/playback/radio_player.h"

#include <QObject>
#include <QString>
#include <QVariant>
#include <QVariantMap>

namespace baander::playback {

/** The client core's RadioPlayer for QML. */
class RadioPlayer : public QObject
{
    Q_OBJECT
    /** The station as the core describes it, or null. */
    Q_PROPERTY(QVariant station READ station NOTIFY changed)
    /** `connecting`, `playing`, `paused` or `failed`; empty without a station. */
    Q_PROPERTY(QString state READ state NOTIFY changed)
    Q_PROPERTY(QString statusText READ statusText NOTIFY changed)

public:
    explicit RadioPlayer(client::MusicPlayback &playback, QObject *parent = nullptr);

    void setApiClient(client::ApiClient *api) { player_.setApiClient(api); }
    client::RadioPlayer &corePlayer() { return player_; }

    QVariant station() const;
    QString state() const { return core::toQt(client::nameOf(player_.state())); }
    QString statusText() const { return core::toQt(player_.statusText()); }

    /** These two return why the station cannot be played; empty when it can. */
    Q_INVOKABLE QString play(const QVariantMap &station);
    Q_INVOKABLE QString toggle(const QVariantMap &station);
    Q_INVOKABLE void stop() { player_.stop(); }

signals:
    void changed();

private:
    client::RadioPlayer player_;
    client::Scope scope_;
};

} // namespace baander::playback
