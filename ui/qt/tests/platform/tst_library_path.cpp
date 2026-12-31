#include "platform/library_path.h"

#include <QTest>

using baander::platform::keepLibrariesToThisProcess;
using baander::platform::withoutFolders;

class LibraryPathTest : public QObject
{
    Q_OBJECT

private slots:
    void leavesTheFoldersOfOthers_data()
    {
        QTest::addColumn<QByteArray>("folders");
        QTest::addColumn<QByteArray>("own");
        QTest::addColumn<QByteArray>("left");
        QTest::newRow("before another one") << QByteArray("/media/lib:/opt/lib") << QByteArray("/media/lib") << QByteArray("/opt/lib");
        QTest::newRow("both of them") << QByteArray("/media/lib:/media/lib64:/opt/lib") << QByteArray("/media/lib:/media/lib64") << QByteArray("/opt/lib");
        QTest::newRow("a longer name") << QByteArray("/media/lib:/media/library") << QByteArray("/media/lib") << QByteArray("/media/library");
        QTest::newRow("nothing else") << QByteArray("/media/lib") << QByteArray("/media/lib") << QByteArray();
        // An empty entry means the working directory to the dynamic linker.
        QTest::newRow("an empty entry") << QByteArray("/media/lib:") << QByteArray("/media/lib") << QByteArray();
    }
    void leavesTheFoldersOfOthers()
    {
        QFETCH(QByteArray, folders);
        QFETCH(QByteArray, own);
        QTEST(withoutFolders(folders, own), "left");
    }

    void programsThatItStartsSearchTheSystemAlone()
    {
        qputenv("LD_LIBRARY_PATH", "/media/lib");
        qputenv("BAANDER_QT_MEDIA_PATH", "/media/lib");
        keepLibrariesToThisProcess();
        QVERIFY(!qEnvironmentVariableIsSet("LD_LIBRARY_PATH"));
        QVERIFY(!qEnvironmentVariableIsSet("BAANDER_QT_MEDIA_PATH"));

        // Without the launcher the path is the person's own.
        qputenv("LD_LIBRARY_PATH", "/media/lib");
        keepLibrariesToThisProcess();
        QCOMPARE(qgetenv("LD_LIBRARY_PATH"), QByteArray("/media/lib"));
        qunsetenv("LD_LIBRARY_PATH");
    }
};

QTEST_GUILESS_MAIN(LibraryPathTest)
#include "tst_library_path.moc"
