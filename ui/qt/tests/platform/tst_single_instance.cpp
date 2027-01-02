#include "platform/single_instance.h"

#include <QCoreApplication>
#include <QCryptographicHash>
#include <QDir>
#include <QLocalSocket>
#include <QProcess>
#include <QProcessEnvironment>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using baander::platform::SingleInstance;
using Outcome = SingleInstance::Outcome;

namespace {

/** This test in a process of its own, as the first instance until it is killed. */
constexpr auto kHoldArgument = "--hold";

} // namespace

class SingleInstanceTest : public QObject
{
    Q_OBJECT

private slots:
    void init() { directory_ = std::make_unique<QTemporaryDir>(); }

    void theFirstInstanceIsAskedToShowItsWindow()
    {
        if (!startsTheClient()) QSKIP(kNoClient);
        SingleInstance first(directory_->path());
        QCOMPARE(first.start(), Outcome::First);
        QSignalSpy requests(&first, &SingleInstance::showRequested);

        QProcess second;
        QProcessEnvironment environment = applicationEnvironment();
        environment.insert(u"XDG_ACTIVATION_TOKEN"_s, u"token-1"_s);
        second.setProcessEnvironment(environment);
        second.start(QStringLiteral(BAANDER_APP_BINARY), {u"--version"_s, u"baander://open?run=calc"_s});
        QTRY_COMPARE(requests.size(), 1);
        QTRY_COMPARE_WITH_TIMEOUT(second.state(), QProcess::NotRunning, 20000);
        QCOMPARE(second.exitStatus(), QProcess::NormalExit);
        QCOMPARE(second.exitCode(), 0);
        // The option beside the link was not looked at.
        QCOMPARE(second.readAllStandardOutput(), QByteArray());
        QCOMPARE(requests.constFirst().constFirst().toByteArray(), "token-1"_ba);
    }

    void aTvBoxSessionStartsBesideTheDesktop()
    {
        if (!startsTheClient()) QSKIP(kNoClient);
        SingleInstance desktop(directory_->path());
        QCOMPARE(desktop.start(), Outcome::First);
        QSignalSpy requests(&desktop, &SingleInstance::showRequested);

        QProcess box;
        QProcessEnvironment environment = applicationEnvironment();
        environment.insert(u"BAANDER_TV_KIOSK"_s, u"1"_s);
        environment.insert(u"QT_FORCE_STDERR_LOGGING"_s, u"1"_s);
        box.setProcessEnvironment(environment);
        // The mode it does not know ends it, which is after the point where a second desktop ends.
        box.start(QStringLiteral(BAANDER_APP_BINARY), {u"--mode"_s, u"unknown"_s});
        QTRY_COMPARE_WITH_TIMEOUT(box.state(), QProcess::NotRunning, 20000);
        QCOMPARE(box.exitCode(), 1);
        QVERIFY(box.readAllStandardError().contains("Unknown UI mode"));
        QCOMPARE(requests.size(), 0);
    }

    void aCrashedInstanceDoesNotBlockAStart()
    {
        QProcess crashed;
        crashed.start(QCoreApplication::applicationFilePath(), {QString::fromLatin1(kHoldArgument), directory_->path()});
        QVERIFY(crashed.waitForReadyRead());
        QCOMPARE(crashed.readAll().trimmed(), "first"_ba);
        SingleInstance blocked(directory_->path());
        QCOMPARE(blocked.start({}, 0), Outcome::Handed);
        crashed.kill();
        QVERIFY(crashed.waitForFinished());
        QVERIFY(QFile::exists(directory_->filePath(u"app.baander.lock"_s)));
#ifndef Q_OS_WIN
        // A pipe goes with its process.
        QVERIFY(QFile::exists(serverName()));
#endif

        SingleInstance next(directory_->path());
        QCOMPARE(next.start({}, 0), Outcome::First);
        QSignalSpy requests(&next, &SingleInstance::showRequested);
        QLocalSocket socket;
        socket.connectToServer(serverName());
        socket.write("\n");
        QTRY_COMPARE(requests.size(), 1);
    }

    void aStartDuringAnotherInstancesEndTakesOver()
    {
        auto ending = std::make_unique<SingleInstance>(directory_->path());
        QCOMPARE(ending->start(), Outcome::First);
        ending->stopAnswering();
        SingleInstance next(directory_->path());
        QCOMPARE(next.start({}, 150), Outcome::Unanswered);
        ending.reset();
        QCOMPARE(next.start({}, 0), Outcome::First);
    }

    void onlyATokenIsReadFromAMessage_data()
    {
        QTest::addColumn<QByteArray>("message");
        QTest::addColumn<int>("requests");
        QTest::addColumn<QByteArray>("token");
        QTest::newRow("token") << "kwin-12\n"_ba << 1 << "kwin-12"_ba;
        QTest::newRow("no token") << "\n"_ba << 1 << ""_ba;
        QTest::newRow("later lines") << "kwin-12\n--mode tv\n"_ba << 1 << "kwin-12"_ba;
        QTest::newRow("spaces") << "kwin-12 --mode tv\n"_ba << 1 << ""_ba;
        QTest::newRow("control characters") << "kwin\x1b[0m\n"_ba << 1 << ""_ba;
        QTest::newRow("endless") << QByteArray(4096, 'x') << 0 << ""_ba;
    }

    void onlyATokenIsReadFromAMessage()
    {
        QFETCH(QByteArray, message);
        QFETCH(int, requests);
        SingleInstance first(directory_->path());
        QCOMPARE(first.start(), Outcome::First);
        QSignalSpy shows(&first, &SingleInstance::showRequested);
        QLocalSocket socket;
        socket.connectToServer(serverName());
        socket.write(message);
        QTRY_COMPARE(socket.state(), QLocalSocket::UnconnectedState);
        QCOMPARE(shows.size(), requests);
        if (requests > 0) QTEST(shows.constFirst().constFirst().toByteArray(), "token");
    }

private:
    static constexpr auto kNoClient = "Only Linux takes the folder for the client's lock from the environment.";

    static bool startsTheClient()
    {
#ifdef Q_OS_LINUX
        return true;
#else
        return false;
#endif
    }

    /** What an instance in the test's directory listens on. Pipes of Windows take no path. */
    QString serverName() const
    {
#ifdef Q_OS_WIN
        return u"app.baander-"_s
            + QString::fromLatin1(QCryptographicHash::hash(directory_->path().toUtf8(), QCryptographicHash::Sha256).toHex());
#else
        return directory_->filePath(u"app.baander.socket"_s);
#endif
    }

    /** Gives the real program the test's directory as the user's home and runtime directory. */
    QProcessEnvironment applicationEnvironment() const
    {
        QProcessEnvironment environment = QProcessEnvironment::systemEnvironment();
        environment.insert(u"QT_QPA_PLATFORM"_s, u"offscreen"_s);
        environment.insert(u"XDG_RUNTIME_DIR"_s, directory_->path());
        environment.insert(u"HOME"_s, directory_->path());
        environment.remove(u"BAANDER_TV_KIOSK"_s);
        environment.remove(u"XDG_SESSION_DESKTOP"_s);
        return environment;
    }

    std::unique_ptr<QTemporaryDir> directory_;
};

int main(int argc, char *argv[])
{
    QCoreApplication application(argc, argv);
    if (argc == 3 && qstrcmp(argv[1], kHoldArgument) == 0) {
        SingleInstance instance(QString::fromLocal8Bit(argv[2]));
        if (instance.start() != Outcome::First) return EXIT_FAILURE;
        std::puts("first");
        std::fflush(stdout);
        return application.exec();
    }
    SingleInstanceTest test;
    return QTest::qExec(&test, argc, argv);
}

#include "tst_single_instance.moc"
