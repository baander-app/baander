#include "playback/series_track_preferences.h"

#include <QJsonDocument>
#include <QJsonObject>
#include <QJsonValue>
#include <QUrl>

#include <memory>

namespace baander::playback {

namespace {

QString encodedId(const QString &value)
{
    return QString::fromLatin1(QUrl::toPercentEncoding(value));
}

QString responseError(const core::ApiResponse &response)
{
    if (response.json.isObject()) {
        const QJsonObject root = response.json.object();
        const QJsonValue error = root.value(QStringLiteral("error"));
        if (error.isString() && !error.toString().isEmpty()) return error.toString();
        if (error.isObject()) {
            const QJsonValue message = error.toObject().value(QStringLiteral("message"));
            if (message.isString() && !message.toString().isEmpty()) return message.toString();
        }
        const QJsonValue message = root.value(QStringLiteral("message"));
        if (message.isString() && !message.toString().isEmpty()) return message.toString();
    }
    if (!response.error.isEmpty()) return response.error;
    if (response.status > 0) return QStringLiteral("The server answered %1.").arg(response.status);
    return QStringLiteral("The request failed.");
}

const QString kAudioReadPath = QStringLiteral("/api/user/audio-track-preferences");
const QString kAudioSeriesPath = QStringLiteral("/api/user/audio-track-preferences/series");
const QString kSubtitleReadPath = QStringLiteral("/api/user/subtitle-preferences");
const QString kSubtitleSeriesPath = QStringLiteral("/api/user/subtitle-preferences/series");

} // namespace

SeriesTrackPreferences::SeriesTrackPreferences(QObject *parent)
    : QObject(parent)
{
}

SeriesTrackPreferences::SeriesTrackPreferences(core::ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api)
{
}

void SeriesTrackPreferences::setApiClient(core::ApiClient *api)
{
    api_ = api;
}

void SeriesTrackPreferences::configure(const QString &videoId, const QString &episodeId)
{
    videoId_ = videoId;
    episodeId_ = episodeId;
    ++generation_;
    audio_ = AudioSelection{};
    subtitle_ = SubtitleSelection{};
}

QString SeriesTrackPreferences::query() const
{
    QString result = QStringLiteral("?videoId=") + encodedId(videoId_);
    if (!episodeId_.isEmpty()) result += QStringLiteral("&episodeId=") + encodedId(episodeId_);
    return result;
}

void SeriesTrackPreferences::load(Done done)
{
    struct State {
        int pending = 2;
        bool done = false;
        QStringList errors;
    };
    auto state = std::make_shared<State>();
    auto finishOne = [state, done](bool ok, const QString &error, bool audio) {
        Q_UNUSED(audio);
        if (state->done) return;
        if (!ok && !error.isEmpty()) state->errors.append(error);
        if (--state->pending == 0) {
            state->done = true;
            if (done) done(state->errors.isEmpty(), state->errors.join(QStringLiteral("; ")));
        }
    };
    readAudio([state, finishOne](bool ok, const QString &error) { finishOne(ok, error, true); });
    readSubtitle([state, finishOne](bool ok, const QString &error) { finishOne(ok, error, false); });
}

void SeriesTrackPreferences::readAudio(Done done)
{
    if (api_ == nullptr) {
        if (done) done(false, QStringLiteral("No authenticated API client is available."));
        return;
    }
    if (videoId_.isEmpty()) {
        if (done) done(false, QStringLiteral("An audio preference needs a video."));
        return;
    }
    const int generation = generation_;
    const QString path = kAudioReadPath + query();
    api_->get(path, [this, generation, done](const core::ApiResponse &response) {
        if (!response.ok) {
            if (done) done(false, responseError(response));
            return;
        }
        const auto parsed = parseAudioSelection(response.json.object());
        if (!parsed) {
            if (done) done(false, QStringLiteral("The audio preference response was not understood."));
            return;
        }
        if (generation == generation_) {
            audio_ = *parsed;
            emit audioChanged();
        }
        if (done) done(true, {});
    });
}

void SeriesTrackPreferences::readSubtitle(Done done)
{
    if (api_ == nullptr) {
        if (done) done(false, QStringLiteral("No authenticated API client is available."));
        return;
    }
    if (videoId_.isEmpty()) {
        if (done) done(false, QStringLiteral("A subtitle preference needs a video."));
        return;
    }
    const int generation = generation_;
    const QString path = kSubtitleReadPath + query();
    api_->get(path, [this, generation, done](const core::ApiResponse &response) {
        if (!response.ok) {
            if (done) done(false, responseError(response));
            return;
        }
        const auto parsed = parseSubtitleSelection(response.json.object());
        if (!parsed) {
            if (done) done(false, QStringLiteral("The subtitle preference response was not understood."));
            return;
        }
        if (generation == generation_) {
            subtitle_ = *parsed;
            emit subtitleChanged();
        }
        if (done) done(true, {});
    });
}

void SeriesTrackPreferences::saveAudio(const QString &trackKey, Done done)
{
    if (!isSeries() || videoId_.isEmpty()) {
        if (done) done(true, {});
        return;
    }
    if (api_ == nullptr) {
        failSave(QStringLiteral("audio"), std::move(done),
                 QStringLiteral("No authenticated API client is available."));
        return;
    }
    ++pendingSaves_;
    attemptSaveAudio(query(), trackKey, false, generation_, std::move(done));
}

void SeriesTrackPreferences::saveSubtitle(const QString &trackKey, Done done)
{
    if (!isSeries() || videoId_.isEmpty()) {
        if (done) done(true, {});
        return;
    }
    if (api_ == nullptr) {
        failSave(QStringLiteral("subtitle"), std::move(done),
                 QStringLiteral("No authenticated API client is available."));
        return;
    }
    ++pendingSaves_;
    attemptSaveSubtitle(query(), trackKey, false, generation_, std::move(done));
}

void SeriesTrackPreferences::attemptSaveAudio(const QString &seriesQuery, const QString &trackKey,
                                              bool retried, int generation, Done done)
{
    putAudio(seriesQuery, trackKey, audio_.version, generation, retried, std::move(done));
}

void SeriesTrackPreferences::attemptSaveSubtitle(const QString &seriesQuery, const QString &trackKey,
                                                 bool retried, int generation, Done done)
{
    putSubtitle(seriesQuery, trackKey, subtitle_.version, generation, retried, std::move(done));
}

void SeriesTrackPreferences::putAudio(const QString &seriesQuery, const QString &trackKey,
                                      int expectedVersion, int generation, bool retried, Done done)
{
    QJsonObject body{
        {QStringLiteral("trackKey"), trackKey},
        {QStringLiteral("expectedVersion"), expectedVersion},
    };
    api_->putJson(kAudioSeriesPath + seriesQuery, body,
                  [this, seriesQuery, trackKey, generation, retried, done = std::move(done)]
                  (const core::ApiResponse &response) {
        if (response.ok) {
            const auto parsed = parseAudioSelection(response.json.object());
            if (!parsed) {
                failSave(QStringLiteral("audio"), done,
                         QStringLiteral("The saved audio preference response was not understood."));
                return;
            }
            if (generation == generation_) {
                audio_ = *parsed;
                emit audioChanged();
            }
            finishPending(done, true, {});
            return;
        }
        if (response.status == 409 && !retried) {
            api_->get(kAudioReadPath + seriesQuery,
                      [this, seriesQuery, trackKey, generation, done](const core::ApiResponse &reload) {
                if (!reload.ok) {
                    finishPending(done, false, responseError(reload));
                    return;
                }
                const auto parsed = parseAudioSelection(reload.json.object());
                if (!parsed) {
                    finishPending(done, false,
                                  QStringLiteral("The reloaded audio preference was not understood."));
                    return;
                }
                if (generation == generation_) {
                    audio_ = *parsed;
                    emit audioChanged();
                }
                putAudio(seriesQuery, trackKey, parsed->version, generation, true, done);
            });
            return;
        }
        failSave(QStringLiteral("audio"), done, responseError(response));
    });
}

void SeriesTrackPreferences::putSubtitle(const QString &seriesQuery, const QString &trackKey,
                                         int expectedVersion, int generation, bool retried, Done done)
{
    QJsonObject body{
        {QStringLiteral("trackKey"), trackKey.isEmpty() ? QJsonValue(QJsonValue::Null) : QJsonValue(trackKey)},
        {QStringLiteral("expectedVersion"), expectedVersion},
    };
    api_->putJson(kSubtitleSeriesPath + seriesQuery, body,
                  [this, seriesQuery, trackKey, generation, retried, done = std::move(done)]
                  (const core::ApiResponse &response) {
        if (response.ok) {
            const auto parsed = parseSubtitleSelection(response.json.object());
            if (!parsed) {
                failSave(QStringLiteral("subtitle"), done,
                         QStringLiteral("The saved subtitle preference response was not understood."));
                return;
            }
            if (generation == generation_) {
                subtitle_ = *parsed;
                emit subtitleChanged();
            }
            finishPending(done, true, {});
            return;
        }
        if (response.status == 409 && !retried) {
            api_->get(kSubtitleReadPath + seriesQuery,
                      [this, seriesQuery, trackKey, generation, done](const core::ApiResponse &reload) {
                if (!reload.ok) {
                    finishPending(done, false, responseError(reload));
                    return;
                }
                const auto parsed = parseSubtitleSelection(reload.json.object());
                if (!parsed) {
                    finishPending(done, false,
                                  QStringLiteral("The reloaded subtitle preference was not understood."));
                    return;
                }
                if (generation == generation_) {
                    subtitle_ = *parsed;
                    emit subtitleChanged();
                }
                putSubtitle(seriesQuery, trackKey, parsed->version, generation, true, done);
            });
            return;
        }
        failSave(QStringLiteral("subtitle"), done, responseError(response));
    });
}

void SeriesTrackPreferences::finishPending(Done done, bool ok, const QString &error)
{
    --pendingSaves_;
    if (done) done(ok, error);
    if (pendingSaves_ > 0) return;
    const QList<std::function<void()>> waiters = std::move(idleWaiters_);
    idleWaiters_.clear();
    for (const auto &waiter : waiters) {
        if (waiter) waiter();
    }
}

void SeriesTrackPreferences::failSave(const QString &resource, Done done, const QString &error)
{
    emit saveFailed(resource, error);
    if (pendingSaves_ > 0) finishPending(std::move(done), false, error);
    else if (done) done(false, error);
}

void SeriesTrackPreferences::whenIdle(std::function<void()> done)
{
    if (pendingSaves_ == 0) {
        if (done) done();
        return;
    }
    idleWaiters_.append(std::move(done));
}

} // namespace baander::playback
