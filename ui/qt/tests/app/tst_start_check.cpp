#include <QDir>
#include <QDirIterator>
#include <QFile>
#include <QProcess>
#include <QProcessEnvironment>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;

/** Starts the real client with `--check-start`, as the packages are checked. */
class StartCheckTest : public QObject
{
    Q_OBJECT

private slots:
    void init() { home_ = std::make_unique<QTemporaryDir>(); }

    void theReportNamesEveryPart()
    {
        const QString report = home_->filePath(u"report.txt"_s);
        const bool complete = BAANDER_HAS_LIBMPV && BAANDER_HAS_BOOKS && BAANDER_HAS_GAMEPADS;
        QCOMPARE(run({u"--check-start"_s, report}), complete ? 0 : 1);

        const QStringList lines = QString::fromUtf8(read(report)).split(u'\n', Qt::SkipEmptyParts);
        QCOMPARE(lines.size(), 5);
        QCOMPARE(lines.at(0), u"window: ok"_s);
        QCOMPARE(lines.at(1), u"fonts: ok"_s);
        QCOMPARE(lines.at(2) == u"libmpv: ok"_s, BAANDER_HAS_LIBMPV);
        QCOMPARE(lines.at(3) == u"books: ok"_s, BAANDER_HAS_BOOKS);
        QCOMPARE(lines.at(4) == u"gamepads: ok"_s, BAANDER_HAS_GAMEPADS);
    }

    void aMissingPartIsNamed()
    {
#ifndef Q_OS_LINUX
        QSKIP("Only on Linux does the program run from another folder without its libraries.");
#endif
        // The view for books lies beside the program, and the copy has none.
        const QString alone = home_->filePath(u"baander"_s);
        QVERIFY(QFile::copy(QStringLiteral(BAANDER_APP_BINARY), alone));
        const QString report = home_->filePath(u"report.txt"_s);
        QCOMPARE(run({u"--check-start"_s, report}, alone), 1);
        const QList<QByteArray> lines = read(report).split('\n');
        QCOMPARE(lines.at(0), "window: ok"_ba);
        QVERIFY2(lines.at(3).startsWith("books: ") && !lines.at(3).endsWith(": ok"), lines.at(3).constData());
    }

    void theFilesOfTheUserStayAsTheyAre()
    {
#ifndef Q_OS_LINUX
        QSKIP("Only Linux takes the folders of the user from the environment.");
#endif
        const QString settings = home_->filePath(u".config/baander/desktop.ini"_s);
        QVERIFY(QDir().mkpath(QFileInfo(settings).path()));
        QFile file(settings);
        QVERIFY(file.open(QIODevice::WriteOnly));
        file.write("[General]\nui_mode=tv\n");
        file.close();

        run({u"--check-start"_s, home_->filePath(u"report.txt"_s)});
        QCOMPARE(read(settings), "[General]\nui_mode=tv\n"_ba);
        QStringList left;
        for (QDirIterator files(home_->path(), QDir::Files | QDir::Hidden, QDirIterator::Subdirectories); files.hasNext();) {
            const QString name = QDir(home_->path()).relativeFilePath(files.next());
            // Drivers and font libraries keep caches there whoever starts them.
            if (!name.startsWith(u".cache/"_s)) left.append(name);
        }
        left.sort();
        QCOMPARE(left, QStringList({u".config/baander/desktop.ini"_s, u"report.txt"_s}));
    }

    /** The data folders stay those of the user there, and the check removes its own when it ends. */
    void anotherHomeOnAMacEndsTheCheckAtOnce()
    {
#ifndef Q_OS_MACOS
        QSKIP("Only macOS finds the folders of the user without the environment.");
#endif
        const QString report = home_->filePath(u"report.txt"_s);
        QCOMPARE(run({u"--check-start"_s, report}, QStringLiteral(BAANDER_APP_BINARY), home_->path()), 1);
        QVERIFY(!QFile::exists(report));
    }

    void aReportThatCannotBeWrittenIsAFailure()
    {
        QCOMPARE(run({u"--check-start"_s, home_->filePath(u"no folder/report.txt"_s)}), 1);
    }

private:
#ifdef Q_OS_LINUX
    QString ownHome() const { return home_->path(); }
#else
    QString ownHome() const { return QDir::homePath(); }
#endif

    int run(const QStringList &arguments, const QString &program = QStringLiteral(BAANDER_APP_BINARY)) const
    {
        return run(arguments, program, ownHome());
    }

    int run(const QStringList &arguments, const QString &program, const QString &home) const
    {
        QProcessEnvironment environment = QProcessEnvironment::systemEnvironment();
        // The offscreen platform has OpenGL on Linux only.
        environment.insert(u"QT_QPA_PLATFORM"_s, u"offscreen"_s);
        environment.insert(u"QT_QUICK_BACKEND"_s, u"software"_s);
        environment.insert(u"HOME"_s, home);
        // As after the launcher of the package: the process of the browser view must not search our media libraries.
        environment.insert(u"BAANDER_QT_MEDIA_PATH"_s, environment.value(u"LD_LIBRARY_PATH"_s));
        for (const QString &name : {u"XDG_CONFIG_HOME"_s, u"XDG_DATA_HOME"_s, u"XDG_CACHE_HOME"_s, u"XDG_SESSION_DESKTOP"_s,
                                    u"BAANDER_TV_KIOSK"_s}) {
            environment.remove(name);
        }
        QProcess client;
        client.setProcessChannelMode(QProcess::ForwardedChannels);
        client.setProcessEnvironment(environment);
        client.start(program, arguments);
        if (!client.waitForFinished(90'000) || client.exitStatus() != QProcess::NormalExit) return -1;
        return client.exitCode();
    }

    static QByteArray read(const QString &path)
    {
        QFile file(path);
        return file.open(QIODevice::ReadOnly | QIODevice::Text) ? file.readAll() : QByteArray();
    }

    std::unique_ptr<QTemporaryDir> home_;
};

QTEST_GUILESS_MAIN(StartCheckTest)
#include "tst_start_check.moc"
