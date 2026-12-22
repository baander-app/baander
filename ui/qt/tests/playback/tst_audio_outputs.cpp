#include "playback/music_engine.h"

#include "music_fixture.h"

#include <QJsonArray>
#include <QSignalSpy>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

const auto kAccount = u"https://music.baander.app member-a"_s;
const auto kHeadphones = u"pipewire/alsa_output.usb-headphones"_s;
const auto kSpeakers = u"pipewire/alsa_output.pci-speakers"_s;

QVariantMap device(const QString &name, const QString &description)
{
    return {{u"name"_s, name}, {u"description"_s, description}};
}

QVariantList devices(bool withHeadphones)
{
    QVariantList list{device(u"auto"_s, u"Autoselect device"_s), device(u"pipewire"_s, u"Default (pipewire)"_s),
                      device(kSpeakers, u"Speakers"_s), device(u"alsa/front"_s, u"Front speakers"_s)};
    if (withHeadphones) list.append(device(kHeadphones, u"Headphones"_s));
    return list;
}

QJsonObject settingsWithGain(double masterGain)
{
    MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
    preferences.masterGain = masterGain;
    return preferences.toPayload();
}

/** An engine on the desktop whose account assigned a profile to the headphones of this device. */
struct OutputFixture : MusicFixture
{
    OutputFixture()
    {
        server.http.setHandler([this](const LocalHttpServer::Request &request) {
            if (request.path == "/api/user/audio-preferences/") return data(QJsonObject{{u"payload"_s, settingsWithGain(-1)}, {u"version"_s, 4}});
            if (request.path == "/api/devices") {
                return data(QJsonArray{QJsonObject{{u"publicId"_s, u"device-tv"_s}, {u"deviceId"_s, u"another"_s}},
                                       QJsonObject{{u"publicId"_s, u"device-desk"_s}, {u"deviceId"_s, u"this-installation"_s}}});
            }
            if (request.path == "/api/user/eq-output-assignments/") {
                return data(QJsonObject{{u"assignments"_s, QJsonArray{
                    assignment(u"device-tv"_s, kSpeakers, u"profile-tv"_s),
                    assignment(u"device-desk"_s, kHeadphones, u"profile-desk"_s)}}});
            }
            if (request.path == "/api/user/eq-profiles/") {
                return data(QJsonObject{{u"profiles"_s, QJsonArray{
                    QJsonObject{{u"publicId"_s, u"profile-tv"_s}, {u"payload"_s, settingsWithGain(5)}},
                    QJsonObject{{u"publicId"_s, u"profile-desk"_s}, {u"payload"_s, settingsWithGain(profileGain)}}}}});
            }
            if (request.path == "/api/stream/delivery") {
                return jsonResponse(200, {{u"kind"_s, u"original"_s}, {u"url"_s, u"https://media.baander.app/track"_s}});
            }
            return noContent();
        });
        engine.audioOutputs()->setDeviceId(u"this-installation"_s);
        engine.setLocalPlayback(true);
    }

    static LocalHttpServer::Response data(const QJsonValue &value) { return jsonResponse(200, {{u"data"_s, value}}); }

    static QJsonObject assignment(const QString &device, const QString &output, const QString &profile)
    {
        return {{u"devicePublicId"_s, device}, {u"outputKey"_s, output}, {u"profilePublicId"_s, profile}};
    }

    void plug(bool headphones)
    {
        mainBackend->properties.insert(u"audio-device-list"_s, devices(headphones));
        emit mainBackend->propertyChanged(u"audio-device-list"_s, devices(headphones));
    }

    QString playingOn() const { return mainBackend->properties.value(u"audio-device"_s).toString(); }
    double heardGain() const { return engine.audioPreferences().masterGain; }

    double profileGain = 2;
};

} // namespace

class AudioOutputsTest : public QObject
{
    Q_OBJECT

private slots:
    void listsTheOutputsOfTheAudioDriver()
    {
        OutputFixture fixture;
        fixture.engine.setAccount(kAccount);
        QCOMPARE(fixture.mainBackend->initializeCount, 0);
        fixture.engine.followAudioOutputs();
        QCOMPARE(fixture.mainBackend->initializeCount, 1);
        fixture.plug(true);
        const QVariantList expected{QVariantMap{{u"name"_s, kSpeakers}, {u"label"_s, u"Speakers"_s}},
                                    QVariantMap{{u"name"_s, kHeadphones}, {u"label"_s, u"Headphones"_s}}};
        QCOMPARE(fixture.engine.audioOutputs()->available(), expected);
        QVERIFY(fixture.engine.audioOutputs()->isConnected());
    }

    void aChosenOutputPlaysWithItsProfileAndFallsBackWhileItIsMissing()
    {
        OutputFixture fixture;
        fixture.engine.setAccount(kAccount);
        fixture.engine.followAudioOutputs();
        fixture.plug(true);
        AudioOutputs &outputs = *fixture.engine.audioOutputs();
        AudioSettings &settings = *fixture.engine.audioSettings();
        QSignalSpy lost(&outputs, &AudioOutputs::lost);
        QSignalSpy returned(&outputs, &AudioOutputs::returned);
        QTRY_COMPARE(fixture.heardGain(), -1.0);

        outputs.select(kHeadphones);
        QCOMPARE(fixture.playingOn(), kHeadphones);
        QTRY_COMPARE(settings.profileId(), u"profile-desk"_s);
        QCOMPARE(fixture.heardGain(), 2.0);

        fixture.plug(false);
        QCOMPARE(fixture.playingOn(), u"auto"_s);
        QCOMPARE(settings.profileId(), QString());
        QCOMPARE(fixture.heardGain(), -1.0);
        QVERIFY(!outputs.isConnected());
        QCOMPARE(outputs.selected(), kHeadphones);
        QCOMPARE(lost.count(), 1);
        QCOMPARE(lost.first().first().toString(), u"Headphones"_s);

        fixture.plug(true);
        QCOMPARE(fixture.playingOn(), kHeadphones);
        QCOMPARE(fixture.heardGain(), 2.0);
        QCOMPARE(returned.count(), 1);

        // The same output of another device carries another profile.
        outputs.select(kSpeakers);
        QCOMPARE(fixture.playingOn(), kSpeakers);
        QCOMPARE(settings.profileId(), QString());
        outputs.select(QString());
        QCOMPARE(fixture.playingOn(), u"auto"_s);
        QCOMPARE(lost.count(), 1);
    }

    void aProfileChosenByHandStaysUntilTheOutputChanges()
    {
        OutputFixture fixture;
        fixture.engine.setAccount(kAccount);
        fixture.engine.followAudioOutputs();
        fixture.plug(true);
        AudioSettings &settings = *fixture.engine.audioSettings();
        fixture.engine.audioOutputs()->select(kHeadphones);
        QTRY_COMPARE(settings.profileId(), u"profile-desk"_s);

        settings.useProfile(u"profile-tv"_s, settingsWithGain(5).toVariantMap());
        const qsizetype before = fixture.server.http.requests().size();
        fixture.engine.refreshPreferences();
        QTRY_VERIFY(fixture.server.http.requests().size() >= before + 5);
        QTest::qWait(50);
        QCOMPARE(settings.profileId(), u"profile-tv"_s);

        // A change of the assigned profile elsewhere reaches the listener with the next reload.
        settings.useProfile(u"profile-desk"_s, settingsWithGain(2).toVariantMap());
        fixture.profileGain = 6;
        fixture.engine.refreshPreferences();
        QTRY_COMPARE(fixture.heardGain(), 6.0);
    }

    void theChoiceComesBackBeforeTheFirstTrackPlays()
    {
        QTemporaryDir directory;
        {
            OutputFixture fixture;
            fixture.engine.setQueueDirectory(directory.path());
            fixture.engine.setAccount(kAccount);
            fixture.engine.followAudioOutputs();
            fixture.plug(true);
            fixture.engine.audioOutputs()->select(kHeadphones);
            fixture.engine.setAccount({});
            QCOMPARE(fixture.playingOn(), u"auto"_s);
        }
        OutputFixture fixture;
        fixture.engine.setQueueDirectory(directory.path());
        fixture.mainBackend->properties.insert(u"audio-device-list"_s, devices(true));
        fixture.engine.setAccount(kAccount);
        QCOMPARE(fixture.engine.audioOutputs()->selectedLabel(), u"Headphones"_s);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.mainBackend->loadCount, 1);
        QCOMPARE(fixture.playingOn(), kHeadphones);
        QTRY_COMPARE(fixture.heardGain(), 2.0);

        // TV mode plays the box's own output.
        fixture.engine.setLocalPlayback(false);
        QCOMPARE(fixture.playingOn(), u"auto"_s);
        QCOMPARE(fixture.engine.audioOutputs()->selected(), QString());
        fixture.engine.stop();
    }
};

QTEST_GUILESS_MAIN(AudioOutputsTest)
#include "tst_audio_outputs.moc"
