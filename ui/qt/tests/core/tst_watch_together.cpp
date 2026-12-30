#include "core/member_store.h"
#include "core/watch_together.h"

#include <QDir>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;

class WatchTogetherTest : public QObject
{
    Q_OBJECT

private slots:
    void theGroupTellsWhatChangedAndWhyAMemberCannotLeave()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        MemberStore store(QDir(directory.path()).filePath(u"members"_s));
        for (const QString &id : {u"member-a"_s, u"member-b"_s, u"member-c"_s}) {
            Member member;
            member.id = id;
            member.subject = u"subject-"_s + id;
            QVERIFY(store.add(member));
        }
        WatchTogether group(store);
        QSignalSpy watching(&group, &WatchTogether::watchingTogetherChanged);
        QSignalSpy members(&group, &WatchTogether::membersChanged);
        QSignalSpy starter(&group, &WatchTogether::starterChanged);
        QSignalSpy rejected(&group, &WatchTogether::leaveRejected);

        QVERIFY(!group.start({u"member-a"_s}));
        QVERIFY(!group.lastError().isEmpty());
        QCOMPARE(watching.size(), 0);
        QVERIFY(group.start({u"member-b"_s, u"member-a"_s, u"member-c"_s}));
        QVERIFY(group.lastError().isEmpty());
        QCOMPARE(group.memberIds(), QStringList({u"member-b"_s, u"member-a"_s, u"member-c"_s}));
        QCOMPARE(group.starterId(), u"member-b"_s);
        QCOMPARE(group.creditedMemberIds(u"song"_s), QStringList{u"member-b"_s});
        QCOMPARE(watching.size(), 1);
        QCOMPARE(starter.size(), 1);

        group.setPlaybackActive(true);
        QVERIFY(!group.memberCanLeave(u"member-b"_s));
        QVERIFY(!group.leaveMember(u"member-b"_s));
        QCOMPARE(rejected, (QList<QVariantList>{{u"member-b"_s}}));
        QVERIFY(group.lastError().contains(u"cannot leave"_s));
        QVERIFY(!group.leaveMember(u"stranger"_s));
        QCOMPARE(rejected.size(), 1);
        group.setPlaybackActive(false);
        QVERIFY(group.lastError().isEmpty());

        QVERIFY(group.leaveMember(u"member-c"_s));
        QCOMPARE(members.size(), 2);
        QVERIFY(group.leaveMember(u"member-b"_s));
        QVERIFY(!group.isWatchingTogether());
        QCOMPARE(watching.size(), 2);
    }
};

QTEST_GUILESS_MAIN(WatchTogetherTest)
#include "tst_watch_together.moc"
