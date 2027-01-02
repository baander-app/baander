#include "core/box_config.h"

#include "../private_file.h"

#include <QDir>
#include <QFile>
#include <QFileInfo>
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

QByteArray readAll(const QString &path)
{
    QFile file(path);
    if (!file.open(QIODevice::ReadOnly)) return {};
    return file.readAll();
}

/** Windows has no modes: a file there takes the access of its folder. */
bool hasMode([[maybe_unused]] const QString &path, [[maybe_unused]] unsigned mode)
{
#ifdef Q_OS_WIN
    return true;
#else
    struct stat info {};
    return ::stat(QFile::encodeName(path).constData(), &info) == 0 && (info.st_mode & 0777) == mode;
#endif
}

} // namespace

class BoxConfigTest : public QObject
{
    Q_OBJECT

private slots:
    void defaultPathUsesXdgConfigHome()
    {
#if defined(Q_OS_WIN) || defined(Q_OS_MACOS)
        QSKIP("Only Linux takes the folder of the settings from the environment.");
#endif
        const QByteArray previous = qgetenv("XDG_CONFIG_HOME");
        const bool hadValue = qEnvironmentVariableIsSet("XDG_CONFIG_HOME");
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        qputenv("XDG_CONFIG_HOME", QFile::encodeName(directory.path()));
        const QString path = BoxConfig::defaultPath();
        if (hadValue) qputenv("XDG_CONFIG_HOME", previous);
        else qunsetenv("XDG_CONFIG_HOME");
        QCOMPARE(path, QDir(directory.path()).filePath(u"baander/box.conf"_s));
        QVERIFY(!path.startsWith(u"/etc/"_s));
    }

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

    void normalizesAndPersistsServerUrlAtomically()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        QString error;
        QCOMPARE(BoxConfig::normalizeServerUrl(u" HTTPS://baander.app/ "_s, &error),
                 u"https://baander.app"_s);
        QVERIFY(error.isEmpty());
        QCOMPARE(BoxConfig::normalizeServerUrl(u"https://b\u00e5nder.baander.app"_s, &error),
                 u"https://xn--bnder-mra.baander.app"_s);
        QVERIFY(BoxConfig::normalizeServerUrl(u"https://baander.app/path"_s, &error).isEmpty());
        QVERIFY(!error.isEmpty());

        const QString newPath = directory.filePath(u"new"_s);
        QVERIFY(BoxConfig::persistServerUrl(newPath, QUrl(u"https://setup.baander.test/"_s), &error));
        QVERIFY(error.isEmpty());
        QFile created(newPath);
        QVERIFY(created.open(QIODevice::ReadOnly));
        QVERIFY(created.readAll().contains("server_url=https://setup.baander.test\n"));
        QVERIFY(BoxConfig::load(newPath).isValid());

        const QString existing = writeConfig(directory,
                                             "# keep me\n"
                                             "device_name=Living Room\n"
                                             "refresh_rate_matching=off\n");
        QVERIFY(BoxConfig::persistServerUrl(existing, QUrl(u"https://baander.test"_s), &error));
        const QByteArray text = readAll(existing);
        QVERIFY(text.contains("# keep me"));
        QVERIFY(text.contains("device_name=Living Room"));
        QVERIFY(text.contains("refresh_rate_matching=off"));
        QVERIFY(text.contains("server_url=https://baander.test"));
        const BoxConfig reloaded = BoxConfig::load(existing);
        QVERIFY(reloaded.isValid());
        QCOMPARE(reloaded.serverBaseUrl(), QUrl(u"https://baander.test"_s));
        QCOMPARE(reloaded.refreshRateMatching(), false);

        QVERIFY(!BoxConfig::persistServerUrl(newPath, QUrl(u"https://baander.test/path"_s), &error));
        QVERIFY(!error.isEmpty());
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

    void persistsRefreshRateMatchingAtomicallyPreservingCommentsAndKeys()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = writeConfig(directory,
                                         "# Bånder TV box\n"
                                         "server_url = https://baander.app\n"
                                         "device_name = \"Living room\"\n"
                                         "refresh_rate_matching = on\n"
                                         "custom_key = keep me\n");
        QFile::setPermissions(path, QFileDevice::ReadOwner | QFileDevice::WriteOwner
                                        | QFileDevice::ReadGroup | QFileDevice::ReadOther);
        QVERIFY(hasMode(path, 0644));

        BoxConfig config = BoxConfig::load(path);
        QVERIFY(config.isValid());
        QVERIFY(config.refreshRateMatching());
        QString error;
        QVERIFY2(config.setRefreshRateMatching(false, &error), qPrintable(error));
        QVERIFY(!config.refreshRateMatching());

        const QByteArray written = readAll(path);
        QVERIFY(written.contains("# Bånder TV box"));
        QVERIFY(written.contains("server_url = https://baander.app"));
        QVERIFY(written.contains("device_name = \"Living room\""));
        QVERIFY(written.contains("custom_key = keep me"));
        QVERIFY(written.contains("refresh_rate_matching = off"));
        QVERIFY(hasMode(path, 0644));
        const QStringList entries = QDir(directory.path()).entryList(QDir::AllEntries | QDir::NoDotAndDotDot);
        QCOMPARE(entries.size(), 1);

        const BoxConfig reloaded = BoxConfig::load(path, &error);
        QVERIFY2(reloaded.isValid(), qPrintable(error));
        QVERIFY(!reloaded.refreshRateMatching());
        QCOMPARE(reloaded.serverBaseUrl(), QUrl(u"https://baander.app"_s));
        QCOMPARE(reloaded.deviceName(), u"Living room"_s);
    }

    void persistCreatesMissingFileWithReadableConfigPermissions()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = directory.filePath(u"created.conf"_s);
        QString error;
        QVERIFY2(BoxConfig::persistRefreshRateMatching(path, false, &error), qPrintable(error));
        QVERIFY(QFileInfo::exists(path));
        QVERIFY(hasMode(path, 0644));
        QCOMPARE(readAll(path), QByteArrayLiteral("refresh_rate_matching=off\n"));
        QVERIFY2(BoxConfig::persistRefreshRateMatching(path, true, &error), qPrintable(error));
        QCOMPARE(readAll(path), QByteArrayLiteral("refresh_rate_matching=on\n"));
    }

    void persistPreservesPrivateFilePermissions()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = writeConfig(directory,
                                         "server_url=https://baander.app\nrefresh_rate_matching=on\n");
        QVERIFY(QFile::setPermissions(path, QFileDevice::ReadOwner | QFileDevice::WriteOwner));
        QVERIFY(hasMode(path, 0600));
        QString error;
        QVERIFY2(BoxConfig::persistRefreshRateMatching(path, false, &error), qPrintable(error));
        QVERIFY(hasMode(path, 0600));
        const BoxConfig reloaded = BoxConfig::load(path);
        QVERIFY(reloaded.isValid());
        QVERIFY(!reloaded.refreshRateMatching());
    }

    void persistReplacesLegacyRefreshRateSwitchingKey()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = writeConfig(directory,
                                         "server_url=https://baander.app\nrefresh_rate_switching=on\n");
        QString error;
        QVERIFY2(BoxConfig::persistRefreshRateMatching(path, false, &error), qPrintable(error));
        const BoxConfig reloaded = BoxConfig::load(path, &error);
        QVERIFY2(reloaded.isValid(), qPrintable(error));
        QVERIFY(!reloaded.refreshRateMatching());
        QVERIFY(readAll(path).contains("refresh_rate_matching=off"));
    }

    void persistRefusesSymbolicLink()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString target = directory.filePath(u"real.conf"_s);
        QFile file(target);
        QVERIFY(file.open(QIODevice::WriteOnly));
        file.write("server_url=https://baander.app\nrefresh_rate_matching=on\n");
        file.close();
        const QString link = directory.filePath(u"link.conf"_s);
        QVERIFY(baander::tests::makeSymbolicLink(target, link));
        QString error;
        QVERIFY(!BoxConfig::persistRefreshRateMatching(link, false, &error));
        QVERIFY(error.contains(u"symbolic link"_s));
        QVERIFY(readAll(target).contains("refresh_rate_matching=on"));
    }

    void saveWritesConfigurationPreservingOtherLines()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = writeConfig(directory,
                                         "# keep\n"
                                         "server_url=https://old.baander.app\n"
                                         "device_name=Old\n"
                                         "refresh_rate_matching=on\n"
                                         "someone_else=value\n");
        BoxConfig config = BoxConfig::load(path);
        QVERIFY(config.isValid());
        QVERIFY(config.setRefreshRateMatching(false));
        QVERIFY(config.save());
        const BoxConfig reloaded = BoxConfig::load(path);
        QVERIFY(reloaded.isValid());
        QVERIFY(!reloaded.refreshRateMatching());
        const QByteArray written = readAll(path);
        QVERIFY(written.contains("# keep"));
        QVERIFY(written.contains("someone_else=value"));
    }
};

QTEST_GUILESS_MAIN(BoxConfigTest)
#include "tst_box_config.moc"
