#include "core/song_lookup.h"

#include <QJsonArray>
#include <QJsonObject>
#include <QSet>

#include <algorithm>

namespace baander::core {

namespace {

constexpr int kPageSize = 100;

QVariantMap trackFromSong(const QJsonObject &song)
{
    const QString artist = song.value(QStringLiteral("artistName")).toString();
    const QString album = song.value(QStringLiteral("albumName")).toString();
    const QString albumId = song.value(QStringLiteral("albumId")).toString();
    const double length = song.value(QStringLiteral("length")).toDouble();
    return {
        {QStringLiteral("kind"), QStringLiteral("song")},
        {QStringLiteral("publicId"), song.value(QStringLiteral("publicId")).toString()},
        {QStringLiteral("title"), song.value(QStringLiteral("title")).toString()},
        {QStringLiteral("artistName"), artist},
        {QStringLiteral("albumName"), album},
        {QStringLiteral("subtitle"), artist.isEmpty() ? album : artist},
        {QStringLiteral("albumId"), albumId},
        {QStringLiteral("albumPublicId"), albumId},
        {QStringLiteral("albumLanguage"), song.value(QStringLiteral("albumLanguage")).toString()},
        {QStringLiteral("length"), length},
        {QStringLiteral("duration"), length},
        {QStringLiteral("available"), song.value(QStringLiteral("available")).toBool(true)},
        {QStringLiteral("year"), song.value(QStringLiteral("year")).toVariant()},
    };
}

} // namespace

SongLookup::SongLookup(QObject *parent)
    : QObject(parent)
{
}

void SongLookup::setApiClient(ApiClient *api)
{
    if (api_ == api) return;
    api_ = api;
    ++generation_;
    tracks_.clear();
}

void SongLookup::remember(const QVariantList &tracks)
{
    for (const QVariant &value : tracks) {
        const QVariantMap track = value.toMap();
        const QString id = track.value(QStringLiteral("publicId")).toString();
        if (!id.isEmpty() && !track.contains(QStringLiteral("unresolved"))) tracks_.insert(id, track);
    }
}

void SongLookup::resolve(const QStringList &ids, std::function<void(bool)> done)
{
    QStringList missing;
    QSet<QString> seen;
    for (const QString &id : ids) {
        if (id.isEmpty() || tracks_.contains(id) || seen.contains(id)) continue;
        seen.insert(id);
        missing.append(id);
    }
    readPage(std::move(missing), std::move(done));
}

void SongLookup::readPage(QStringList missing, std::function<void(bool)> done)
{
    if (missing.isEmpty()) {
        done(true);
        return;
    }
    if (!api_) {
        done(false);
        return;
    }
    const QStringList page = missing.mid(0, kPageSize);
    missing.remove(0, page.size());
    QPointer<SongLookup> self(this);
    api_->get(QStringLiteral("/api/songs/?limit=%1&publicIds=%2").arg(kPageSize).arg(page.join(u',')),
              [self, generation = generation_, page, missing, done = std::move(done)](const ApiResponse &response) {
        // The API client outlives this object, and the callback belongs to an owner that went with it.
        if (!self) return;
        if (self->generation_ != generation || !response.ok) {
            done(false);
            return;
        }
        for (const QJsonValue &value : response.json.object().value(QStringLiteral("data")).toArray()) {
            const QVariantMap track = trackFromSong(value.toObject());
            self->tracks_.insert(track.value(QStringLiteral("publicId")).toString(), track);
        }
        for (const QString &id : page) {
            if (self->tracks_.contains(id)) continue;
            self->tracks_.insert(id, {{QStringLiteral("kind"), QStringLiteral("song")},
                                      {QStringLiteral("publicId"), id},
                                      {QStringLiteral("title"), QStringLiteral("Unavailable track")},
                                      {QStringLiteral("available"), false}});
        }
        self->readPage(missing, done);
    });
}

QVariantList SongLookup::tracks(const QStringList &ids) const
{
    QVariantList result;
    result.reserve(ids.size());
    for (const QString &id : ids) {
        result.append(tracks_.value(id, {{QStringLiteral("kind"), QStringLiteral("song")},
                                         {QStringLiteral("publicId"), id},
                                         {QStringLiteral("title"), QStringLiteral("Unknown track")},
                                         {QStringLiteral("unresolved"), true},
                                         {QStringLiteral("available"), true}}));
    }
    return result;
}

} // namespace baander::core
