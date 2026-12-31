#include "desktop/client_script.h"

#include <QJSEngine>
#include <QTest>

using namespace baander;

class TestClientScript : public QObject
{
    Q_OBJECT

private slots:
    void readsScriptValuesInsideOfTheParameters();
};

void TestClientScript::readsScriptValuesInsideOfTheParameters()
{
    QJSEngine engine;
    const QJSValue words = engine.evaluate(QStringLiteral("({ day: 'd. MMMM yyyy', months: ['januar', 'februar'] })"));
    const client::Json expected = client::Json::object({{"day", "d. MMMM yyyy"}, {"months", client::Json::array({"januar", "februar"})}});

    const client::Json parameters = desktop::parametersToCore({
        {QStringLiteral("limit"), 24},
        {QStringLiteral("dates"), QVariant::fromValue(words)},
        {QStringLiteral("inside"), QVariantMap{{QStringLiteral("dates"), QVariant::fromValue(words)}}},
        {QStringLiteral("listed"), QVariantList{QVariant::fromValue(words)}},
    });

    QCOMPARE(parameters["limit"].integer(), 24);
    QVERIFY(parameters["dates"] == expected);
    QVERIFY(parameters["inside"]["dates"] == expected);
    QCOMPARE(parameters["listed"].items().size(), std::size_t{1});
    QVERIFY(parameters["listed"].items().front() == expected);
}

QTEST_MAIN(TestClientScript)
#include "tst_client_script.moc"
