#include "desktop/desktop_server_config.h"

#include <QDir>
#include <QFile>
#include <QSettings>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::desktop;

namespace {

class EnvironmentGuard
{
public:
    explicit EnvironmentGuard(const QByteArray &name)
        : name_(name)
        , hadValue_(qEnvironmentVariableIsSet(name.constData()))
        , value_(qgetenv(name.constData()))
    {
    }
    ~EnvironmentGuard()
    {
        if (hadValue_) qputenv(name_.constData(), value_);
        else qunsetenv(name_.constData());
    }
    void set(const QByteArray &value) { qputenv(name_.constData(), value); }
    void clear() { qunsetenv(name_.constData()); }

private:
    QByteArray name_;
    bool hadValue_ = false;
    QByteArray value_;
};

} // namespace

class DesktopServerConfigTest : public QObject
{
    Q_OBJECT

private slots:
    void normalizesAndRejectsInvalidAddresses()
    {
        QString error;
        QCOMPARE(DesktopServerConfig::normalize(u" https://baander.app/ "_s, &error), u"https://baander.app"_s);
        QVERIFY(error.isEmpty());
        QCOMPARE(DesktopServerConfig::normalize(u"http://127.0.0.1:8080"_s, &error), u"http://127.0.0.1:8080"_s);
        QCOMPARE(DesktopServerConfig::normalize(u"https://localhost:8443/"_s, &error), u"https://localhost:8443"_s);
        QCOMPARE(DesktopServerConfig::normalize(u"http://[::1]:8080"_s, &error), u"http://[::1]:8080"_s);

        const QList<QString> invalid{
            u""_s, u"baander.app"_s, u"ftp://baander.app"_s, u"https://"_s,
            u"https://baander.app/path"_s, u"https://baander.app?x=1"_s,
            u"https://baander.app#top"_s, u"https://user:pass@baander.app"_s,
        };
        for (const QString &text : invalid) {
            error.clear();
            QVERIFY2(DesktopServerConfig::normalize(text, &error).isEmpty(), qPrintable(text));
            QVERIFY2(!error.isEmpty(), qPrintable(text));
        }
    }

    void persistsServerUrlBesideUiModeAndIgnoresEnvironmentOnceSaved()
    {
        EnvironmentGuard env("BAANDER_SERVER_URL");
        EnvironmentGuard box("BAANDER_BOX_CONFIG");
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        env.set("https://env.baander.test");
        box.set(QDir(directory.path()).filePath(u"missing-box.conf"_s).toUtf8());

        const QString settingsFile = QDir(directory.path()).filePath(u"desktop.ini"_s);
        {
            QSettings settings(settingsFile, QSettings::IniFormat);
            settings.setValue(u"uiMode"_s, u"tv"_s);
            settings.sync();
        }

        DesktopServerConfig config(settingsFile);
        QCOMPARE(config.serverUrl(), u"https://env.baander.test"_s);
        QVERIFY(config.hasServer());

        QString error;
        QVERIFY(config.setServerUrl(u"https://saved.baander.test/"_s, &error));
        QVERIFY(error.isEmpty());
        QCOMPARE(config.serverUrl(), u"https://saved.baander.test"_s);

        QSettings settings(settingsFile, QSettings::IniFormat);
        QCOMPARE(settings.value(u"serverUrl"_s).toString(), u"https://saved.baander.test"_s);
        QCOMPARE(settings.value(u"uiMode"_s).toString(), u"tv"_s);

        DesktopServerConfig reloaded(settingsFile);
        QCOMPARE(reloaded.serverUrl(), u"https://saved.baander.test"_s);
        QCOMPARE(reloaded.baseUrl(), QUrl(u"https://saved.baander.test"_s));

        // Clearing the saved address falls back to the environment default.
        QVERIFY(reloaded.setServerUrl(QString(), &error));
        QCOMPARE(reloaded.serverUrl(), u"https://env.baander.test"_s);
        QSettings afterClear(settingsFile, QSettings::IniFormat);
        QVERIFY(!afterClear.contains(u"serverUrl"_s));
        QCOMPARE(afterClear.value(u"uiMode"_s).toString(), u"tv"_s);

        QVERIFY(!reloaded.setServerUrl(u"ftp://baander.test"_s, &error));
        QVERIFY(!error.isEmpty());
        QCOMPARE(reloaded.serverUrl(), u"https://env.baander.test"_s);
    }

    void fallsBackToBoxConfigurationWhenEnvironmentIsAbsent()
    {
        EnvironmentGuard env("BAANDER_SERVER_URL");
        EnvironmentGuard box("BAANDER_BOX_CONFIG");
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        env.clear();

        const QString boxPath = QDir(directory.path()).filePath(u"box.conf"_s);
        QFile file(boxPath);
        QVERIFY(file.open(QIODevice::WriteOnly | QIODevice::Truncate));
        file.write("server_url=https://box.baander.test\n# keep\ndevice_name=Living Room\n");
        file.close();
        box.set(boxPath.toUtf8());

        const QString settingsFile = QDir(directory.path()).filePath(u"desktop.ini"_s);
        DesktopServerConfig config(settingsFile);
        QCOMPARE(config.serverUrl(), u"https://box.baander.test"_s);

        // BAANDER_SERVER_URL takes precedence over the box file.
        env.set("https://desktop.baander.test");
        DesktopServerConfig fromEnv(settingsFile);
        QCOMPARE(fromEnv.serverUrl(), u"https://desktop.baander.test"_s);

        // With neither source, the setup screen is shown.
        env.clear();
        const QString noBox = QDir(directory.path()).filePath(u"missing.conf"_s);
        box.set(noBox.toUtf8());
        DesktopServerConfig empty(settingsFile);
        QVERIFY(empty.serverUrl().isEmpty());
        QVERIFY(!empty.hasServer());
    }
};

QTEST_MAIN(DesktopServerConfigTest)
#include "tst_desktop_server_config.moc"
