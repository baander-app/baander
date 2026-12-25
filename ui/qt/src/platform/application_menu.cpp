#include "platform/application_menu.h"

#include "platform/media_player.h"

#include <QAction>
#include <QDesktopServices>
#include <QKeySequence>
#include <QMenu>
#include <QMenuBar>
#include <QUrl>
#include <QVariantMap>
#include <QWindow>

namespace baander::platform {

namespace {

constexpr double kSeekSeconds = 10;

void openPage(const QString &address)
{
    QDesktopServices::openUrl(QUrl(address));
}

} // namespace

ApplicationMenu::ApplicationMenu(MediaPlayer *player, QObject *parent)
    : QObject(parent)
    , player_(player)
{
    connect(add(QStringLiteral("window"), QStringLiteral("Show/Hide")), &QAction::triggered, this, [this] {
        if (windowHideable_) emit hideRequested();
        else emit showRequested();
    });

    connect(add(QStringLiteral("toggle"), {}), &QAction::triggered, player, &MediaPlayer::togglePause);
    connect(add(QStringLiteral("previous"), QStringLiteral("Previous")), &QAction::triggered, player, &MediaPlayer::previous);
    connect(add(QStringLiteral("next"), QStringLiteral("Next")), &QAction::triggered, player, &MediaPlayer::next);
    connect(add(QStringLiteral("seekBackward"), QStringLiteral("Seek Backward")), &QAction::triggered, player,
            [player] { player->seekBy(-kSeekSeconds); });
    connect(add(QStringLiteral("seekForward"), QStringLiteral("Seek Forward")), &QAction::triggered, player,
            [player] { player->seekBy(kSeekSeconds); });

    QAction *settings = add(QStringLiteral("settings"), QStringLiteral("Settings…"));
    settings->setShortcut(QKeySequence(Qt::CTRL | Qt::Key_Comma));
    settings->setEnabled(false);
    settings->setMenuRole(QAction::PreferencesRole);
    connect(settings, &QAction::triggered, this, &ApplicationMenu::settingsRequested);
    QAction *fullScreen = add(QStringLiteral("fullScreen"), QStringLiteral("Toggle Full Screen"));
    fullScreen->setShortcut(QKeySequence::FullScreen);
    connect(fullScreen, &QAction::triggered, this, &ApplicationMenu::fullScreenRequested);

    connect(add(QStringLiteral("documentation"), QStringLiteral("Documentation")), &QAction::triggered, this,
            [] { openPage(QStringLiteral("https://baander.app/docs")); });
    connect(add(QStringLiteral("support"), QStringLiteral("Report Issue")), &QAction::triggered, this,
            [] { openPage(QStringLiteral("https://baander.app/support")); });

    QAction *quit = add(QStringLiteral("quit"), QStringLiteral("Quit"));
    quit->setShortcut(QKeySequence::Quit);
    quit->setMenuRole(QAction::QuitRole);
    connect(quit, &QAction::triggered, this, &ApplicationMenu::quitRequested);

    connect(player, &MediaPlayer::stateChanged, this, &ApplicationMenu::showPlayback);
    showPlayback();
}

QAction *ApplicationMenu::add(const QString &id, const QString &text)
{
    auto *action = new QAction(text, this);
    // macOS otherwise moves entries to the application menu by what they are called.
    action->setMenuRole(QAction::NoRole);
    actions_.insert(id, action);
    return action;
}

void ApplicationMenu::showPlayback()
{
    const MediaState &state = player_->state();
    actions_[QStringLiteral("toggle")]->setText(state.status == MediaState::Status::Playing ? QStringLiteral("Pause") : QStringLiteral("Play"));
    actions_[QStringLiteral("toggle")]->setEnabled(!state.id.isEmpty());
    for (const QString &id : {QStringLiteral("previous"), QStringLiteral("next")}) {
        actions_[id]->setEnabled(state.canSkip);
    }
    for (const QString &id : {QStringLiteral("seekBackward"), QStringLiteral("seekForward")}) {
        actions_[id]->setEnabled(state.canSeek);
    }
    emit changed();
}

QVariantList ApplicationMenu::entries() const
{
    QVariantList result;
    for (const QString &id : {QStringLiteral("toggle"), QStringLiteral("previous"), QStringLiteral("next"),
                              QStringLiteral("seekBackward"), QStringLiteral("seekForward"), QString(),
                              QStringLiteral("settings"), QStringLiteral("fullScreen"), QString(),
                              QStringLiteral("documentation"), QStringLiteral("support"), QString(),
                              QStringLiteral("quit")}) {
        if (id.isEmpty()) {
            result.append(QVariantMap{{QStringLiteral("separator"), true}});
            continue;
        }
        const QAction *action = actions_[id];
        result.append(QVariantMap{
            {QStringLiteral("id"), id},
            {QStringLiteral("label"), action->text()},
            {QStringLiteral("shortcut"), action->shortcut().toString(QKeySequence::NativeText)},
            {QStringLiteral("enabled"), action->isEnabled()},
        });
    }
    return result;
}

void ApplicationMenu::trigger(const QString &id)
{
    if (QAction *action = actions_.value(id)) action->trigger();
}

bool ApplicationMenu::isSettingsReachable() const
{
    return actions_[QStringLiteral("settings")]->isEnabled();
}

void ApplicationMenu::setSettingsReachable(bool reachable)
{
    if (isSettingsReachable() == reachable) return;
    actions_[QStringLiteral("settings")]->setEnabled(reachable);
    emit changed();
}

void ApplicationMenu::setWindowHideable(bool hideable)
{
    if (windowHideable_ == hideable) return;
    windowHideable_ = hideable;
    emit changed();
}

void ApplicationMenu::fill(QMenu *menu, const QStringList &ids) const
{
    for (const QString &id : ids) {
        if (id.isEmpty()) menu->addSeparator();
        else menu->addAction(actions_[id]);
    }
}

std::unique_ptr<QMenu> ApplicationMenu::createTrayMenu() const
{
    auto menu = std::make_unique<QMenu>();
    fill(menu.get(), {QStringLiteral("window"), {}, QStringLiteral("toggle"), QStringLiteral("next"),
                      QStringLiteral("previous"), {}, QStringLiteral("settings"), {}, QStringLiteral("quit")});
    return menu;
}

std::unique_ptr<QMenuBar> ApplicationMenu::createMenuBar() const
{
    auto bar = std::make_unique<QMenuBar>();
    fill(bar->addMenu(QStringLiteral("View")), {QStringLiteral("fullScreen")});
    // Qt moves the preferences and Quit to the application menu by their roles.
    fill(bar->addMenu(QStringLiteral("Playback")), {QStringLiteral("toggle"), {}, QStringLiteral("previous"), QStringLiteral("next"),
                                        {}, QStringLiteral("seekBackward"), QStringLiteral("seekForward"),
                                        QStringLiteral("settings"), QStringLiteral("quit")});
    fill(bar->addMenu(QStringLiteral("Help")), {QStringLiteral("documentation"), QStringLiteral("support")});
    return bar;
}

void ApplicationMenu::activate(QWindow *window) const
{
    if (window == nullptr) return;
    window->setWindowStates(window->windowStates() & ~Qt::WindowMinimized);
    window->raise();
    window->requestActivate();
}

} // namespace baander::platform
