#include "platform/window_buttons.h"

#include <QFile>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using baander::platform::windowButtons;

class WindowButtonsTest : public QObject
{
    Q_OBJECT

private slots:
    void followsTheOrderOfKde_data()
    {
        QTest::addColumn<QString>("desktop");
        QTest::addColumn<QByteArray>("config");
        QTest::addColumn<QStringList>("left");
        QTest::addColumn<QStringList>("right");
        const QStringList usual{u"minimize"_s, u"maximize"_s, u"close"_s};
        QTest::newRow("both sides") << u"KDE"_s << "[org.kde.kdecoration2]\nButtonsOnLeft=XAI\nButtonsOnRight=MH\n"_ba
                                    << QStringList{u"close"_s, u"maximize"_s, u"minimize"_s} << QStringList{};
        QTest::newRow("letters of other buttons") << u"ubuntu:KDE"_s << "[org.kde.kdecoration2]\nButtonsOnLeft=MS_X\nButtonsOnRight=HIFA\n"_ba
                                                  << QStringList{u"close"_s} << QStringList{u"minimize"_s, u"maximize"_s};
        QTest::newRow("no close button") << u"KDE"_s << "[org.kde.kdecoration2]\nButtonsOnRight=IA\n"_ba
                                         << QStringList{} << QStringList{u"minimize"_s, u"maximize"_s};
        QTest::newRow("one side is KWin's default") << u"KDE"_s << "[org.kde.kdecoration2]\nButtonsOnLeft=X\n"_ba
                                                    << QStringList{u"close"_s} << QStringList{u"minimize"_s, u"maximize"_s};
        QTest::newRow("nothing set") << u"KDE"_s << "[Desktops]\nNumber=2\n"_ba << QStringList{} << usual;
        QTest::newRow("another desktop") << u"GNOME"_s << "[org.kde.kdecoration2]\nButtonsOnLeft=XAI\nButtonsOnRight=\n"_ba
                                         << QStringList{} << usual;
    }

    void followsTheOrderOfKde()
    {
        QFETCH(QString, desktop);
        QFETCH(QByteArray, config);
        const QVariantMap buttons = windowButtons(desktop, {directory_.filePath(u"missing"_s), file(u"kwinrc"_s, config)});
        QTEST(buttons.value(u"left"_s).toStringList(), "left");
        QTEST(buttons.value(u"right"_s).toStringList(), "right");
    }

    void theUsersFileComesBeforeTheSystems()
    {
        const QStringList files{file(u"user"_s, "[org.kde.kdecoration2]\nButtonsOnRight=X\n"),
                                file(u"system"_s, "[org.kde.kdecoration2]\nButtonsOnLeft=A\nButtonsOnRight=IX\n")};
        const QVariantMap buttons = windowButtons(u"KDE"_s, files);
        QCOMPARE(buttons.value(u"left"_s).toStringList(), QStringList{u"maximize"_s});
        QCOMPARE(buttons.value(u"right"_s).toStringList(), QStringList{u"close"_s});
    }

private:
    QString file(const QString &name, const QByteArray &content) const
    {
        QFile file(directory_.filePath(name));
        if (!file.open(QIODevice::WriteOnly)) qFatal("The test cannot write its file.");
        file.write(content);
        return file.fileName();
    }

    QTemporaryDir directory_;
};

QTEST_GUILESS_MAIN(WindowButtonsTest)
#include "tst_window_buttons.moc"
