#include "app/playback_overlay.h"

#include <QSignalSpy>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::app;
using namespace baander::playback;

class PlaybackOverlayTest : public QObject
{
    Q_OBJECT

private slots:
    void promptTakesExclusiveKeyboardModeDuringPlaybackAndRestoresIt()
    {
        PlaybackOverlay overlay;
        QCOMPARE(overlay.keyboardMode(), KeyboardMode::Exclusive);
        overlay.setPlaying(true);
        QCOMPARE(overlay.keyboardMode(), KeyboardMode::None);

        QSignalSpy modeSpy(&overlay, &PlaybackOverlay::keyboardModeChanged);
        overlay.setPromptVisible(true);
        QCOMPARE(overlay.keyboardMode(), KeyboardMode::Exclusive);
        QCOMPARE(overlay.keyboardModeString(), u"exclusive"_s);
        QCOMPARE(modeSpy.count(), 1);

        overlay.setPromptVisible(false);
        QCOMPARE(overlay.keyboardMode(), KeyboardMode::None);
        QCOMPARE(overlay.keyboardModeString(), u"none"_s);
        QCOMPARE(modeSpy.count(), 2);

        overlay.setPromptVisible(true);
        overlay.setPlaying(false);
        QCOMPARE(overlay.keyboardMode(), KeyboardMode::Exclusive);
        overlay.setPromptVisible(false);
        QCOMPARE(overlay.keyboardMode(), KeyboardMode::Exclusive);
    }

    void changingPlaybackStateWhilePromptOpenRestoresTheNewBaseMode()
    {
        PlaybackOverlay overlay;
        overlay.setPlaying(false);
        QCOMPARE(overlay.keyboardMode(), KeyboardMode::Exclusive);

        overlay.setPromptVisible(true);
        overlay.setPlaying(true);
        QCOMPARE(overlay.keyboardMode(), KeyboardMode::Exclusive);
        overlay.setPromptVisible(false);
        QCOMPARE(overlay.keyboardMode(), KeyboardMode::None);
    }
};

QTEST_GUILESS_MAIN(PlaybackOverlayTest)
#include "tst_playback_overlay.moc"
