#include "desktop/file_manager.h"

#include <QDBusConnection>
#include <QDBusContext>
#include <QDesktopServices>
#include <QTest>
#include <QUrl>

using namespace Qt::StringLiterals;

/** Stands in for the desktop's file manager on the private session bus that CTest starts. */
class FakeFileManager : public QObject, protected QDBusContext
{
    Q_OBJECT
    Q_CLASSINFO("D-Bus Interface", "org.freedesktop.FileManager1")

public:
    QStringList shown;
    bool refuse = false;

public slots:
    void ShowItems(const QStringList &uris, const QString &)
    {
        if (refuse) sendErrorReply(u"org.freedesktop.DBus.Error.Failed"_s, u"No window"_s);
        else shown = uris;
    }
};

class FileManagerTest : public QObject
{
    Q_OBJECT

public:
    QList<QUrl> opened;

public slots:
    void open(const QUrl &url) { opened.append(url); }

private slots:
    void init()
    {
        opened.clear();
        QDesktopServices::setUrlHandler(u"file"_s, this, "open");
    }

    void cleanup() { QDesktopServices::unsetUrlHandler(u"file"_s); }

    void withoutAFileManagerServiceTheFolderOpens()
    {
        baander::desktop::showInFileManager(u"/videos/A Film.mp4"_s);
        QTRY_COMPARE(opened, QList<QUrl>{QUrl::fromLocalFile(u"/videos"_s)});
    }

    void fileIsSelectedThroughTheFileManagerService()
    {
        QDBusConnection bus = QDBusConnection::connectToBus(QDBusConnection::SessionBus, u"file-manager"_s);
        QVERIFY2(bus.isConnected(), "CTest runs this under dbus-run-session.");
        FakeFileManager manager;
        QVERIFY(bus.registerObject(u"/org/freedesktop/FileManager1"_s, &manager, QDBusConnection::ExportAllSlots));
        QVERIFY(bus.registerService(u"org.freedesktop.FileManager1"_s));

        baander::desktop::showInFileManager(u"/videos/50% #1.mp4"_s);
        QTRY_COMPARE(manager.shown, QStringList{u"file:///videos/50%25%20%231.mp4"_s});
        QVERIFY(opened.isEmpty());

        manager.refuse = true;
        baander::desktop::showInFileManager(u"/videos/A Film.mp4"_s);
        QTRY_COMPARE(opened, QList<QUrl>{QUrl::fromLocalFile(u"/videos"_s)});
    }
};

QTEST_MAIN(FileManagerTest)

#include "tst_file_manager.moc"
