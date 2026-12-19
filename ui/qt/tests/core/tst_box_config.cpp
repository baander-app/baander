#include "core/box_config.h"

#include <QFile>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

QString writeConfig(const QTemporaryDir &directory, const QByteArray &contents)
{
    const QString path = directory.filePath(u"box.conf"_s);
    QFile file(path);
    if (!file.open(QIODevice::WriteOnly | QIODevice::Truncate)) return {};
    file.write(contents);
    return path;
}

} // namespace

class BoxConfigTest : public QObject
{
    Q_OBJECT

private slots:
    void loadsServerUrlAndDeviceNameFromKeyValueFile()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = writeConfig(directory,
                                         "# Bånder TV box\n"
                                         "server_url = https://baander.app\n"
                                         "device_name = \"Living room\"\n");
        QString error;
        const BoxConfig config = BoxConfig::load(path, &error);
        QVERIFY2(config.isValid(), qPrintable(error));
        QVERIFY(error.isEmpty());
        QCOMPARE(config.serverBaseUrl(), QUrl(u"https://baander.app"_s));
        QCOMPARE(config.deviceName(), u"Living room"_s);
        QCOMPARE(config.path(), path);
        QVERIFY(config.error().isEmpty());
    }

    void usesTheDefaultDeviceNameWhenTheFileSetsNone()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = writeConfig(directory, "server_url=http://baander.test:8080\n");
        const BoxConfig config = BoxConfig::load(path);
        QVERIFY(config.isValid());
        QCOMPARE(config.serverBaseUrl(), QUrl(u"http://baander.test:8080"_s));
        QCOMPARE(config.deviceName(), defaultDeviceName());
    }

    void reportsAMissingFileWithoutBecomingValid()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        QString error;
        const BoxConfig config = BoxConfig::load(directory.filePath(u"absent.conf"_s), &error);
        QVERIFY(!config.isValid());
        QVERIFY(!error.isEmpty());
        QVERIFY(error.contains(u"absent.conf"_s));
    }

    void requiresServerUrl()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = writeConfig(directory, "device_name=Hall\n");
        QString error;
        const BoxConfig config = BoxConfig::load(path, &error);
        QVERIFY(!config.isValid());
        QVERIFY(error.contains(u"server_url"_s));
    }

    void refusesNonHttpAndOriginWithPath()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        for (const QByteArray &contents : {QByteArrayLiteral("server_url=ftp://baander.app\n"),
                                           QByteArrayLiteral("server_url=https://baander.app/somewhere\n"),
                                           QByteArrayLiteral("server_url=https://baander.app?x=1\n")}) {
            const QString path = writeConfig(directory, contents);
            QString error;
            const BoxConfig config = BoxConfig::load(path, &error);
            QVERIFY2(!config.isValid(), contents.constData());
            QVERIFY(error.contains(u"server_url"_s));
        }
    }

    void parsesRefreshRateMatchingSetting()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString defaultPath = writeConfig(directory,
                                                "server_url=https://baander.app\n");
        const BoxConfig defaults = BoxConfig::load(defaultPath);
        QVERIFY(defaults.isValid());
        QVERIFY(defaults.refreshRateMatching());

        const QString offPath = writeConfig(directory,
                                            "server_url=https://baander.app\nrefresh_rate_matching=off\n");
        const BoxConfig off = BoxConfig::load(offPath);
        QVERIFY(off.isValid());
        QVERIFY(!off.refreshRateMatching());

        const QString invalidPath = writeConfig(directory,
                                                "server_url=https://baander.app\nrefresh_rate_matching=maybe\n");
        QString error;
        const BoxConfig invalid = BoxConfig::load(invalidPath, &error);
        QVERIFY(!invalid.isValid());
        QVERIFY(error.contains(u"refresh_rate_matching"_s));
    }

    void parsesCecDeviceAndPhysicalAddress()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString defaultsPath = writeConfig(directory, "server_url=https://baander.app\n");
        const BoxConfig defaults = BoxConfig::load(defaultsPath);
        QVERIFY(defaults.isValid());
        QCOMPARE(defaults.cecDevice(), u"/dev/cec0"_s);
        QCOMPARE(defaults.cecPhysicalAddress(), u"1.0.0.0"_s);

        const QString path = writeConfig(directory,
                                         "server_url=https://baander.app\n"
                                         "cec_device = /dev/cec2\n"
                                         "cec_physical_address = 2.1.0.0\n");
        const BoxConfig config = BoxConfig::load(path);
        QVERIFY(config.isValid());
        QCOMPARE(config.cecDevice(), u"/dev/cec2"_s);
        QCOMPARE(config.cecPhysicalAddress(), u"2.1.0.0"_s);

        for (const QByteArray &contents : {QByteArrayLiteral("server_url=https://baander.app\ncec_device=cec0\n"),
                                           QByteArrayLiteral("server_url=https://baander.app\ncec_physical_address=1.0.0\n"),
                                           QByteArrayLiteral("server_url=https://baander.app\ncec_physical_address=1.0.0.g\n")}) {
            const QString invalidPath = writeConfig(directory, contents);
            QString error;
            const BoxConfig invalid = BoxConfig::load(invalidPath, &error);
            QVERIFY(!invalid.isValid());
            QVERIFY(error.contains(u"cec_"_s));
        }
    }
};

QTEST_GUILESS_MAIN(BoxConfigTest)
#include "tst_box_config.moc"
