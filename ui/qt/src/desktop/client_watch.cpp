#include "desktop/client_watch.h"

#include "core/bridge/convert.h"
#include "desktop/client_script.h"

#include <QQmlContext>
#include <QQmlEngine>
#include <QQuickWindow>

namespace baander::desktop {

ClientWatch::ClientWatch(QQuickItem *parent) : QQuickItem(parent) {}

ClientWatch::~ClientWatch()
{
    disconnect(visibility_);
}

void ClientWatch::setClient(QObject *client)
{
    if (client_ == client) return;
    if (client_) disconnect(client_, nullptr, this, nullptr);
    client_ = client;
    if (const auto *names = qobject_cast<ClientNames *>(client)) {
        connect(names, &ClientNames::ending, this, [this] {
            watch_.disconnect();
            setClient(nullptr);
        });
    }
    emit clientChanged();
    reopen();
}

void ClientWatch::setName(const QString &name)
{
    if (name_ == name) return;
    name_ = name;
    emit nameChanged();
    reopen();
}

void ClientWatch::setParameters(const QVariantMap &parameters)
{
    if (parameters_ == parameters) return;
    parameters_ = parameters;
    emit parametersChanged();
    reopen();
}

void ClientWatch::setActive(bool active)
{
    if (active_ == active) return;
    active_ = active;
    emit activeChanged();
    reopen();
}

void ClientWatch::setHeld(bool held)
{
    if (held_ == held) return;
    held_ = held;
    tell(held ? client::WatchCommand::Hold : client::WatchCommand::Release);
    emit heldChanged();
}

QJSValue ClientWatch::state() const
{
    if (!state_) state_ = scriptOf(this, value_);
    return *state_;
}

void ClientWatch::componentComplete()
{
    QQuickItem::componentComplete();
    if (!client_) {
        const QQmlContext *context = qmlContext(this);
        if (context != nullptr) setClient(context->contextProperty(QStringLiteral("desktopClient")).value<QObject *>());
    }
    updateShown();
    reopen();
}

void ClientWatch::itemChange(ItemChange change, const ItemChangeData &data)
{
    QQuickItem::itemChange(change, data);
    if (change == ItemSceneChange) {
        disconnect(visibility_);
        if (data.window != nullptr) visibility_ = connect(data.window, &QWindow::visibilityChanged, this, &ClientWatch::updateShown);
    }
    if (change == ItemSceneChange || change == ItemVisibleHasChanged) updateShown();
}

void ClientWatch::updateShown()
{
    const bool shown = isVisible() && window() != nullptr && window()->isVisible() && window()->visibility() != QWindow::Minimized;
    if (shown_ == shown) return;
    shown_ = shown;
    tell(shown ? client::WatchCommand::Show : client::WatchCommand::Hide);
}

void ClientWatch::tell(client::WatchCommand command)
{
    // A watch that is about to begin anew reads everything and is told what is shown and held.
    if (commands_ && !opening_) (*std::shared_ptr(commands_))(command);
}

void ClientWatch::reopen()
{
    if (!isComponentComplete()) return;
    opening(active_ && client_ && !name_.isEmpty());
    if (std::exchange(opening_, true)) return;
    QMetaObject::invokeMethod(this, &ClientWatch::open, Qt::QueuedConnection);
}

void ClientWatch::open()
{
    opening_ = false;
    watch_.disconnect();
    commands_.reset();
    const auto *names = qobject_cast<ClientNames *>(client_);
    if (!active_ || names == nullptr || name_.isEmpty()) return;
    commands_ = std::make_shared<client::Signal<client::WatchCommand>>();
    watch_ = names->registry().watch(core::toCore(name_), {.parameters = coreParameters(), .commands = commands_},
                                     [this](client::NamedOutcome outcome) { report(std::move(outcome)); });
    if (!shown_) tell(client::WatchCommand::Hide);
    if (held_) tell(client::WatchCommand::Hold);
    emit watchBegan();
}

void ClientWatch::report(client::NamedOutcome outcome)
{
    // It is about the parameters before, and the page already shows the new ones.
    if (opening_) return;
    if (!outcome) return failed(toJson(outcome.error()));
    value_ = std::move(outcome->value);
    state_.reset();
    const QPointer guard(this);
    received();
    if (guard) emit stateChanged();
}

client::Json ClientWatch::coreParameters() const
{
    return parametersToCore(parameters_);
}

void ClientWatch::opening(bool) {}

void ClientWatch::received() {}

void ClientWatch::failed(const client::Json &failure)
{
    qWarning().noquote() << name_ << failureText(failure);
}

} // namespace baander::desktop
