#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "core/bridge/qt_storage.h"

#include "baander/client/base/timer.h"

#include <QEventLoop>
#include <QFile>
#include <QJsonDocument>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace std::chrono_literals;
namespace client = baander::client;

class ClientBridgeTest : public QObject
{
    Q_OBJECT

private slots:
    void jsonSurvivesBothWays()
    {
        const QJsonObject object = QJsonDocument::fromJson(
            R"({"text":"æ😀","list":[1,-0.5,true,null,{}],"big":9007199254740993,"empty":"","nested":{"a":[[]]}})").object();
        const client::Json json = jsonToCore(QJsonValue(object));
        QCOMPARE(json["big"].integer(), 9007199254740993);
        QCOMPARE(json["list"].at(1).number(), -0.5);
        QCOMPARE(objectToQt(json), object);
        QVERIFY(jsonToCore(QJsonValue(QJsonValue::Undefined)).isNull());
    }

    void textAndAddressesSurviveBothWays()
    {
        QCOMPARE(toQt(toCore(u"æ😀 \u2028"_s)), u"æ😀 \u2028"_s);
        const QUrl url(u"https://baander.app:8443/søg/a%2Fb?q=a%20b&r=%26#x"_s);
        QCOMPARE(urlToQt(*urlToCore(url)), url);
        QCOMPARE(urlToCore(QUrl(u"https://båd.baander.app/"_s))->host(), "xn--bd-yia.baander.app");
        QVERIFY(!urlToCore(QUrl(u"https://"_s)));
    }

    void theLoopRunsInTheEventLoop()
    {
        QtLoopHost host;
        QString order;
        client::Timer timer(host.loop(), [&order] { order += u't'; });
        timer.start(20ms);
        host.loop().post([&order] { order += u'a'; });
        QVERIFY(order.isEmpty());
        QTRY_COMPARE(order, u"at"_s);
    }

    void privateEntriesAreFilesOnlyThisUserCanRead()
    {
        QTemporaryDir directory;
        QtPrivateStorage storage(directory.filePath(u"data"_s));
        QCOMPARE(storage.read("logouts/a.json").value(), std::nullopt);
        QVERIFY(storage.list("logouts/").empty());

        const std::string bytes("a\0b", 3);
        QVERIFY(storage.write("logouts/a.json", "earlier").has_value());
        QVERIFY(storage.write("logouts/a.json", bytes).has_value());
        QVERIFY(storage.write("session.json", "x").has_value());
        QCOMPARE(storage.read("logouts/a.json").value(), std::optional(bytes));
        QCOMPARE(storage.list("logouts/"), std::vector<std::string>{"logouts/a.json"});
        QFile file(storage.path("logouts/a.json"));
        QCOMPARE(file.permissions() & (QFileDevice::ReadGroup | QFileDevice::WriteGroup | QFileDevice::ReadOther | QFileDevice::WriteOther),
                 QFileDevice::Permissions());

        // An entry others could read is not the same as none.
        QVERIFY(file.setPermissions(file.permissions() | QFileDevice::ReadGroup));
        QVERIFY(!storage.read("logouts/a.json").has_value());

        QVERIFY(storage.remove("logouts/a.json").has_value());
        QVERIFY(storage.remove("logouts/a.json").has_value());
        QVERIFY(!file.exists());
    }

    void waitingTasksRunWhileATaskRunsAnEventLoop()
    {
        QtLoopHost host;
        QEventLoop dialog;
        QTimer::singleShot(5s, &dialog, [&dialog] { dialog.exit(1); });
        int result = -1;
        host.loop().post([&] { result = dialog.exec(); });
        host.loop().post([&dialog] { dialog.exit(0); });
        QTRY_COMPARE(result, 0);
    }

    void randomBytesDiffer()
    {
        QtLoopHost host;
        QCOMPARE(host.randomBytes(33).size(), 33uz);
        QVERIFY(host.randomBytes(16) != host.randomBytes(16));
    }
};

QTEST_GUILESS_MAIN(ClientBridgeTest)
#include "tst_client_bridge.moc"
