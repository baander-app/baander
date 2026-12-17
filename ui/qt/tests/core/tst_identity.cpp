#include "core/identity.h"

#include <QCoreApplication>
#include <QStandardPaths>
#include <QTest>

using namespace Qt::StringLiterals;

class IdentityTest : public QObject
{
    Q_OBJECT

private slots:
    void theApplicationDataDirectoryIsNamedBaander()
    {
        baander::core::identity::apply();

        QCOMPARE(QCoreApplication::applicationName(), u"baander"_s);
        QVERIFY(QStandardPaths::writableLocation(QStandardPaths::AppDataLocation).endsWith(u"/baander"_s));
    }
};

QTEST_GUILESS_MAIN(IdentityTest)
#include "tst_identity.moc"
