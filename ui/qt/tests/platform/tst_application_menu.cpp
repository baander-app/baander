#include "fake_media_player.h"

#include "platform/application_menu.h"

#include <QAction>
#include <QDesktopServices>
#include <QLineEdit>
#include <QMenu>
#include <QMenuBar>
#include <QSignalSpy>
#include <QTest>
#include <QWindow>

using namespace Qt::StringLiterals;
using baander::platform::ApplicationMenu;
using baander::platform::MediaState;

namespace {

QStringList labels(const QMenu &menu)
{
    QStringList result;
    for (const QAction *action : menu.actions()) result.append(action->isSeparator() ? u"-"_s : action->text());
    return result;
}

} // namespace

class ApplicationMenuTest : public QObject
{
    Q_OBJECT

public slots:
    void open(const QUrl &url) { opened_.append(url); }

private slots:
    void init() { opened_.clear(); }

    void trayListsItsCommandsInOrder()
    {
        FakeMediaPlayer player;
        const ApplicationMenu menu(&player);
        const auto tray = menu.createTrayMenu();
        QCOMPARE(labels(*tray), (QStringList{u"Show/Hide"_s, u"-"_s, u"Play"_s, u"Next"_s, u"Previous"_s, u"-"_s,
                                             u"Settings…"_s, u"-"_s, u"Quit"_s}));
    }

    void titleBarListsEveryCommand()
    {
        FakeMediaPlayer player;
        const ApplicationMenu menu(&player);
        QStringList ids;
        for (const QVariant &value : menu.entries()) {
            const QVariantMap entry = value.toMap();
            ids.append(entry.value(u"separator"_s).toBool() ? u"-"_s : entry.value(u"id"_s).toString());
        }
        QCOMPARE(ids, (QStringList{u"toggle"_s, u"previous"_s, u"next"_s, u"seekBackward"_s, u"seekForward"_s, u"-"_s,
                                   u"settings"_s, u"fullScreen"_s, u"tvMode"_s, u"-"_s, u"documentation"_s, u"support"_s, u"-"_s,
                                   u"quit"_s}));
    }

    void menuBarHoldsTheSameCommands()
    {
        FakeMediaPlayer player;
        const ApplicationMenu menu(&player);
        const auto bar = menu.createMenuBar();
        QStringList titles;
        QStringList entries;
        for (const QAction *action : bar->actions()) {
            titles.append(action->text());
            entries.append(labels(*action->menu()));
        }
        QCOMPARE(titles, (QStringList{u"Edit"_s, u"View"_s, u"Playback"_s, u"Window"_s, u"Help"_s}));
        QCOMPARE(labels(*bar->actions().constFirst()->menu()),
                 (QStringList{u"Undo"_s, u"Redo"_s, u"-"_s, u"Cut"_s, u"Copy"_s, u"Paste"_s, u"Select All"_s}));
        QCOMPARE(labels(*bar->actions().at(1)->menu()), (QStringList{u"Toggle Full Screen"_s, u"Switch to TV Mode"_s}));
        QCOMPARE(labels(*bar->actions().at(3)->menu()), (QStringList{u"Minimize"_s, u"Zoom"_s, u"-"_s, u"Bring All to Front"_s}));
        for (const QVariant &entry : menu.entries()) {
            if (!entry.toMap().contains(u"separator"_s)) QVERIFY(entries.contains(entry.toMap().value(u"label"_s).toString()));
        }
    }

    void entriesFollowThePlayer()
    {
        FakeMediaPlayer player;
        ApplicationMenu menu(&player);
        QCOMPARE(enabled(menu), (QStringList{u"fullScreen"_s, u"documentation"_s, u"support"_s, u"quit"_s}));

        QSignalSpy changes(&menu, &ApplicationMenu::changed);
        player.show(FakeMediaPlayer::song());
        QCOMPARE(changes.size(), 1);
        QCOMPARE(enabled(menu).first(5), (QStringList{u"toggle"_s, u"previous"_s, u"next"_s, u"seekBackward"_s, u"seekForward"_s}));
        QCOMPARE(menu.entries().constFirst().toMap().value(u"label"_s).toString(), u"Pause"_s);

        MediaState radio = FakeMediaPlayer::song();
        radio.status = MediaState::Status::Paused;
        radio.canSkip = radio.canSeek = false;
        player.show(radio);
        QCOMPARE(menu.entries().constFirst().toMap().value(u"label"_s).toString(), u"Play"_s);
        QCOMPARE(enabled(menu).first(2), (QStringList{u"toggle"_s, u"fullScreen"_s}));
    }

    void entriesControlThePlayer()
    {
        FakeMediaPlayer player;
        ApplicationMenu menu(&player);
        player.show(FakeMediaPlayer::song());
        for (const QString &id : {u"toggle"_s, u"previous"_s, u"next"_s, u"seekBackward"_s, u"seekForward"_s, u"unknown"_s}) {
            menu.trigger(id);
        }
        QCOMPARE(player.calls, (QStringList{u"toggle"_s, u"previous"_s, u"next"_s, u"seek by -10"_s, u"seek by 10"_s}));

        MediaState book = FakeMediaPlayer::song();
        book.skipBack = 15;
        book.skipForward = 30;
        player.show(book);
        player.calls.clear();
        menu.trigger(u"seekBackward"_s);
        menu.trigger(u"seekForward"_s);
        QCOMPARE(player.calls, (QStringList{u"seek by -15"_s, u"seek by 30"_s}));
    }

    void windowEntryHidesOrShows()
    {
        FakeMediaPlayer player;
        ApplicationMenu menu(&player);
        QSignalSpy shows(&menu, &ApplicationMenu::showRequested);
        QSignalSpy hides(&menu, &ApplicationMenu::hideRequested);
        menu.trigger(u"window"_s);
        QCOMPARE(shows.size(), 1);
        menu.setWindowHideable(true);
        menu.trigger(u"window"_s);
        QCOMPARE(shows.size(), 1);
        QCOMPARE(hides.size(), 1);
    }

    void editingActsOnTheFocusedTextField()
    {
        FakeMediaPlayer player;
        ApplicationMenu menu(&player);
        menu.trigger(u"copy"_s);
        QWidget window;
        QLineEdit field(&window);
        QLineEdit other(&window);
        field.setText(u"Gold"_s);
        other.setText(u"ABBA"_s);
        window.show();
        QVERIFY(QTest::qWaitForWindowActive(&window));
        field.setFocus();
        for (const QString &id : {u"selectAll"_s, u"cut"_s, u"paste"_s, u"paste"_s}) menu.trigger(id);
        QCOMPARE(field.text(), u"GoldGold"_s);
        menu.trigger(u"undo"_s);
        QCOMPARE(field.text(), u"Gold"_s);
        menu.trigger(u"redo"_s);
        QCOMPARE(field.text(), u"GoldGold"_s);
        QCOMPARE(other.text(), u"ABBA"_s);
    }

    void theWindowCarriesOutItsCommands()
    {
        FakeMediaPlayer player;
        ApplicationMenu menu(&player);
        QSignalSpy minimized(&menu, &ApplicationMenu::minimizeRequested);
        QSignalSpy zoomed(&menu, &ApplicationMenu::zoomRequested);
        QSignalSpy shows(&menu, &ApplicationMenu::showRequested);
        for (const QString &id : {u"minimize"_s, u"zoom"_s, u"front"_s}) menu.trigger(id);
        QCOMPARE(minimized.size(), 1);
        QCOMPARE(zoomed.size(), 1);
        QCOMPARE(shows.size(), 1);
    }

    void theShellCarriesOutItsCommandsOnlyWhileItCanBeReached()
    {
        FakeMediaPlayer player;
        ApplicationMenu menu(&player);
        QSignalSpy settings(&menu, &ApplicationMenu::settingsRequested);
        QSignalSpy tvMode(&menu, &ApplicationMenu::tvModeRequested);
        const auto trigger = [&menu] {
            for (const QString &id : {u"settings"_s, u"tvMode"_s}) menu.trigger(id);
        };
        trigger();
        QCOMPARE(settings.size(), 0);
        QCOMPARE(tvMode.size(), 0);
        QSignalSpy changes(&menu, &ApplicationMenu::changed);
        menu.setShellReachable(true);
        QCOMPARE(changes.size(), 1);
        QVERIFY(enabled(menu).contains(u"tvMode"_s));
        trigger();
        QCOMPARE(settings.size(), 1);
        QCOMPARE(tvMode.size(), 1);
        menu.setShellReachable(false);
        QVERIFY(!enabled(menu).contains(u"tvMode"_s));
    }

    void tvModeShowsItsKey()
    {
        FakeMediaPlayer player;
        const ApplicationMenu menu(&player);
        for (const QVariant &value : menu.entries()) {
            const QVariantMap entry = value.toMap();
            if (entry.value(u"id"_s) != u"tvMode"_s) continue;
            QCOMPARE(entry.value(u"label"_s).toString(), u"Switch to TV Mode"_s);
            QCOMPARE(entry.value(u"shortcut"_s).toString(), QKeySequence(u"Ctrl+Shift+M"_s).toString(QKeySequence::NativeText));
        }
    }

    void helpOpensTheWebPages()
    {
        QDesktopServices::setUrlHandler(u"https"_s, this, "open");
        FakeMediaPlayer player;
        ApplicationMenu menu(&player);
        menu.trigger(u"documentation"_s);
        menu.trigger(u"support"_s);
        QDesktopServices::unsetUrlHandler(u"https"_s);
        QCOMPARE(opened_, (QList<QUrl>{QUrl(u"https://baander.app/docs"_s), QUrl(u"https://baander.app/support"_s)}));
    }

    void aMinimizedWindowComesBackAsItWas()
    {
        FakeMediaPlayer player;
        const ApplicationMenu menu(&player);
        QWindow window;
        window.setWindowStates(Qt::WindowMaximized | Qt::WindowMinimized);
        window.setVisible(true);
        menu.activate(&window);
        QCOMPARE(window.windowStates(), Qt::WindowMaximized);
        QTRY_VERIFY(window.isActive());
    }

private:
    static QStringList enabled(const ApplicationMenu &menu)
    {
        QStringList result;
        for (const QVariant &value : menu.entries()) {
            const QVariantMap entry = value.toMap();
            if (entry.value(u"enabled"_s).toBool()) result.append(entry.value(u"id"_s).toString());
        }
        return result;
    }

    QList<QUrl> opened_;
};

QTEST_MAIN(ApplicationMenuTest)
#include "tst_application_menu.moc"
