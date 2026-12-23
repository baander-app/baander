#include "core/device_identity.h"

#include <QFile>
#include <QFileInfo>
#include <QTemporaryDir>
#include <QTest>
#include <QUuid>

using namespace Qt::StringLiterals;
using baander::core::DeviceIdentity;

class DeviceIdentityTest : public QObject
{
    Q_OBJECT

private slots:
    void isCreatedOnceAndKept()
    {
        QTemporaryDir root;
        const QString directory = root.filePath(u"desktop"_s);
        const QString id = DeviceIdentity(directory).id();
        QVERIFY(!QUuid::fromString(id).isNull());
        QCOMPARE(id.size(), 36);
        QCOMPARE(DeviceIdentity(directory).id(), id);
        QVERIFY(DeviceIdentity(root.filePath(u"other"_s)).id() != id);
        QVERIFY(!(QFileInfo(directory + u"/device-id"_s).permissions()
                  & (QFileDevice::ReadGroup | QFileDevice::WriteGroup | QFileDevice::ReadOther | QFileDevice::WriteOther)));
    }

    void damagedFileIsReplaced()
    {
        QTemporaryDir root;
        QFile file(root.filePath(u"device-id"_s));
        QVERIFY(file.open(QIODevice::WriteOnly));
        // Others can read a file with the default permissions, and such a file is refused before its content is read.
        QVERIFY(file.setPermissions(QFileDevice::ReadOwner | QFileDevice::WriteOwner));
        file.write("not an id");
        file.close();
        const QString id = DeviceIdentity(root.path()).id();
        QVERIFY(!QUuid::fromString(id).isNull());
        QCOMPARE(DeviceIdentity(root.path()).id(), id);
    }
};

QTEST_GUILESS_MAIN(DeviceIdentityTest)

#include "tst_device_identity.moc"
