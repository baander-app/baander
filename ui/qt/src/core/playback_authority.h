#pragma once

#include "baander/client/base/scope.h"
#include "baander/client/playback/playback_authority.h"

#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QVariantList>

#include <functional>
#include <optional>

namespace baander::core {

/** The client core's PlaybackIntent, member by member, in Qt's types. */
struct PlaybackIntent
{
    using Action = client::PlaybackIntent::Action;

    Action action = Action::Play;
    QJsonObject media;
    QVariantList tracks;
    int index = 0;
    double value = 0;
    bool keepState = false;
    QString title;
    std::function<void()> start;
};

PlaybackIntent intentToQt(const client::PlaybackIntent &intent);

/** The client core's PlaybackAuthority for owners and engines that use Qt's types. */
class PlaybackAuthority : public QObject
{
    Q_OBJECT

public:
    using Owner = client::PlaybackOwner;
    using Handler = std::function<bool(const PlaybackIntent &)>;

    /** The core's Driver; without an authority it does nothing. */
    class Driver
    {
    public:
        explicit Driver(PlaybackAuthority *authority);

    private:
        std::optional<client::PlaybackAuthority::Driver> driver_;
    };

    explicit PlaybackAuthority(QObject *parent = nullptr);

    client::PlaybackAuthority &coreAuthority() { return authority_; }

    Owner owner() const { return authority_.owner(); }
    void take(Owner owner, Handler handler);
    void release(Owner owner) { authority_.release(owner); }
    void watch(Handler handler);
    bool offer(const PlaybackIntent &intent);

    bool hasControl() const { return authority_.hasControl(); }
    void setPartyControl(bool granted) { authority_.setPartyControl(granted); }

signals:
    void ownerChanged();
    void partyControlChanged();

private:
    client::PlaybackAuthority authority_;
    client::Scope scope_;
};

} // namespace baander::core
