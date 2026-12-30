#include "playback/mpv_player.h"

#include "core/identity.h"
#include "playback/trusted_roots.h"

#include <QElapsedTimer>
#include <QMetaObject>
#include <QTimer>
#include <QVariantMap>

#ifdef BAANDER_QT_HAVE_MPV
#include <mpv/client.h>
#include <mpv/render.h>
#include <mpv/stream_cb.h>
#endif

#include <algorithm>
#include <atomic>
#include <clocale>
#include <cmath>
#include <limits>
#include <vector>

namespace baander::playback {

namespace {

QString stringOption(const QMap<QString, QString> &options, const QString &key,
                     const QString &fallback = {})
{
    const auto it = options.constFind(key);
    return it == options.constEnd() ? fallback : it.value();
}

#ifdef BAANDER_QT_HAVE_MPV

constexpr int kPositionPublishIntervalMs = 100;

QVariant nodeToVariant(const mpv_node *node)
{
    if (node == nullptr) return {};
    switch (node->format) {
    case MPV_FORMAT_STRING:
        return QString::fromUtf8(node->u.string);
    case MPV_FORMAT_FLAG:
        return static_cast<bool>(node->u.flag);
    case MPV_FORMAT_INT64:
        return static_cast<qlonglong>(node->u.int64);
    case MPV_FORMAT_DOUBLE:
        return node->u.double_;
    case MPV_FORMAT_NODE_ARRAY: {
        QVariantList list;
        for (int i = 0; i < node->u.list->num; ++i) list.append(nodeToVariant(&node->u.list->values[i]));
        return list;
    }
    case MPV_FORMAT_NODE_MAP: {
        QVariantMap map;
        for (int i = 0; i < node->u.list->num; ++i) {
            map.insert(QString::fromUtf8(node->u.list->keys[i]), nodeToVariant(&node->u.list->values[i]));
        }
        return map;
    }
    default:
        return {};
    }
}

QString endFileReason(const mpv_event_end_file &end)
{
    switch (end.reason) {
    case MPV_END_FILE_REASON_EOF: return QStringLiteral("eof");
    case MPV_END_FILE_REASON_STOP: return QStringLiteral("stop");
    case MPV_END_FILE_REASON_QUIT: return QStringLiteral("quit");
    case MPV_END_FILE_REASON_ERROR:
        return end.error == MPV_ERROR_AO_INIT_FAILED ? QStringLiteral("no-output") : QStringLiteral("error");
    case MPV_END_FILE_REASON_REDIRECT: return QStringLiteral("redirect");
    default: return QStringLiteral("unknown");
    }
}

#endif

QString entryOptions(double startSeconds, const QString &audioFilter)
{
    if (!std::isfinite(startSeconds) || startSeconds < 0) startSeconds = 0;
    const QString start = QStringLiteral("start=") + QString::number(startSeconds, 'f', 3);
    if (audioFilter.isNull()) return start;
    // mpv separates the options with commas, which a filter may have too, so its length in bytes stands before it.
    return start + QStringLiteral(",af=%") + QString::number(audioFilter.toUtf8().size()) + QLatin1Char('%') + audioFilter;
}

} // namespace

struct MpvPlayer::Impl
{
#ifdef BAANDER_QT_HAVE_MPV
    mpv_handle *handle = nullptr;
    std::atomic<mpv_render_context *> renderContext{nullptr};
    bool initialized = false;
    QMap<QString, QVariant> properties;
    QVariantList tracks;
    QTimer positionTimer;
    QElapsedTimer positionClock;
    double pendingPosition = 0;
    bool hasPendingPosition = false;
    MediaStreamOpener streamOpener;
    qint64 lastEntryId = -1;
    qint64 activeEntryId = -1;
#endif
    QString lastError;
};

MpvPlayer::MpvPlayer(QObject *parent)
    : MediaBackend(parent)
    , impl_(std::make_unique<Impl>())
{
#ifdef BAANDER_QT_HAVE_MPV
    impl_->positionTimer.setSingleShot(true);
    impl_->positionTimer.setInterval(kPositionPublishIntervalMs);
    connect(&impl_->positionTimer, &QTimer::timeout, this, &MpvPlayer::flushPendingPosition);
#endif
}

MpvPlayer::~MpvPlayer()
{
#ifdef BAANDER_QT_HAVE_MPV
    impl_->positionTimer.stop();
    destroyRenderContext();
    if (impl_ && impl_->handle != nullptr) {
        mpv_set_wakeup_callback(impl_->handle, nullptr, nullptr);
        mpv_terminate_destroy(impl_->handle);
        impl_->handle = nullptr;
    }
#endif
}

bool MpvPlayer::available()
{
#ifdef BAANDER_QT_HAVE_MPV
    return true;
#else
    return false;
#endif
}

QString MpvPlayer::libraryVersion()
{
#ifdef BAANDER_QT_HAVE_MPV
    const unsigned long version = mpv_client_api_version();
    return QStringLiteral("%1.%2").arg((version >> 16) & 0xffff).arg(version & 0xffff);
#else
    return {};
#endif
}

QString MpvPlayer::lastError() const
{
    return impl_ ? impl_->lastError : QString();
}

#ifdef BAANDER_QT_HAVE_MPV

namespace {

void wakeupCallback(void *context)
{
    auto *player = static_cast<MpvPlayer *>(context);
    QMetaObject::invokeMethod(player, [player] { player->processEvents(); }, Qt::QueuedConnection);
}

void renderUpdateCallback(void *context)
{
    auto *player = static_cast<MpvPlayer *>(context);
    QMetaObject::invokeMethod(player, [player] { player->processRenderUpdate(); }, Qt::QueuedConnection);
}

using StreamCookie = std::shared_ptr<MediaByteStream>;

MediaByteStream &streamOf(void *cookie)
{
    return **static_cast<StreamCookie *>(cookie);
}

int openStream(void *opener, char *uri, mpv_stream_cb_info *info)
{
    StreamCookie stream = (*static_cast<MediaStreamOpener *>(opener))(QString::fromUtf8(uri));
    if (!stream) return MPV_ERROR_LOADING_FAILED;
    info->cookie = new StreamCookie(std::move(stream));
    info->read_fn = [](void *cookie, char *buffer, uint64_t capacity) -> int64_t {
        constexpr uint64_t largest = std::numeric_limits<int>::max();
        return streamOf(cookie).read(buffer, static_cast<qint64>(std::min(capacity, largest)));
    };
    info->seek_fn = [](void *cookie, int64_t offset) -> int64_t {
        const qint64 reached = streamOf(cookie).seek(offset);
        return reached < 0 ? static_cast<int64_t>(MPV_ERROR_GENERIC) : reached;
    };
    info->size_fn = [](void *cookie) -> int64_t {
        const qint64 size = streamOf(cookie).size();
        return size < 0 ? static_cast<int64_t>(MPV_ERROR_UNSUPPORTED) : size;
    };
    info->cancel_fn = [](void *cookie) { streamOf(cookie).cancel(); };
    info->close_fn = [](void *cookie) { delete static_cast<StreamCookie *>(cookie); };
    return 0;
}

} // namespace

void MpvPlayer::setStreamOpener(MediaStreamOpener opener)
{
    impl_->streamOpener = std::move(opener);
}

qint64 MpvPlayer::lastEntryId() const
{
    return impl_->lastEntryId;
}

bool MpvPlayer::initialize(const QMap<QString, QString> &options, QString *error)
{
    if (impl_->handle != nullptr) return true;
    std::setlocale(LC_NUMERIC, "C");
    mpv_handle *handle = mpv_create();
    if (handle == nullptr) {
        impl_->lastError = QStringLiteral("mpv_create failed.");
        if (error != nullptr) *error = impl_->lastError;
        return false;
    }
    // The sound server lists its streams under this name. An option of the caller takes its place.
    mpv_set_option_string(handle, "audio-client-name", core::identity::displayName.toUtf8().constData());
    // mpv turns the check of a server's certificate off by default, and FFmpeg's own default with it.
    mpv_set_option_string(handle, "tls-verify", "yes");
    mpv_set_option_string(handle, "tls-ca-file", trustedRootsFile().toUtf8().constData());
    for (auto it = options.cbegin(); it != options.cend(); ++it) {
        if (it.value().isEmpty()) continue;
        const QByteArray name = it.key().toUtf8();
        const QByteArray value = it.value().toUtf8();
        const int result = mpv_set_option_string(handle, name.constData(), value.constData());
        if (result < 0) {
            impl_->lastError = QStringLiteral("mpv refused option %1=%2: %3")
                                   .arg(it.key(), it.value(), QString::fromUtf8(mpv_error_string(result)));
            mpv_terminate_destroy(handle);
            if (error != nullptr) *error = impl_->lastError;
            return false;
        }
    }
    const int initResult = mpv_initialize(handle);
    if (initResult < 0) {
        impl_->lastError = QStringLiteral("mpv initialization failed: %1")
                               .arg(QString::fromUtf8(mpv_error_string(initResult)));
        mpv_terminate_destroy(handle);
        if (error != nullptr) *error = impl_->lastError;
        return false;
    }
    impl_->handle = handle;
    impl_->initialized = true;
    if (impl_->streamOpener) mpv_stream_cb_add_ro(handle, "baander", &impl_->streamOpener, openStream);
    const QStringList observed = {
        QStringLiteral("time-pos"), QStringLiteral("duration"), QStringLiteral("pause"),
        QStringLiteral("idle-active"), QStringLiteral("track-list"), QStringLiteral("video-params"),
        QStringLiteral("container-fps"), QStringLiteral("estimated-vf-fps"),
        QStringLiteral("frame-drop-count"), QStringLiteral("decoder-frame-drop-count"),
        QStringLiteral("hwdec-current"), QStringLiteral("video-codec"),
        QStringLiteral("width"), QStringLiteral("height"), QStringLiteral("media-title"),
        QStringLiteral("audio-params"), QStringLiteral("audio-out-params"),
        QStringLiteral("volume"), QStringLiteral("mute"), QStringLiteral("replaygain"),
        QStringLiteral("audio-exclusive"), QStringLiteral("playlist-pos"),
        QStringLiteral("playlist-count"), QStringLiteral("idle-active"),
        QStringLiteral("eof-reached"), QStringLiteral("paused-for-cache"),
    };
    for (const QString &name : observed) {
        const QByteArray encoded = name.toUtf8();
        mpv_observe_property(handle, 0, encoded.constData(), MPV_FORMAT_NODE);
    }
    mpv_set_wakeup_callback(handle, wakeupCallback, this);
    return true;
}

bool MpvPlayer::command(const QStringList &arguments, QString *error)
{
    if (impl_->handle == nullptr) {
        impl_->lastError = QStringLiteral("mpv is not initialized.");
        if (error != nullptr) *error = impl_->lastError;
        return false;
    }
    if (arguments.isEmpty()) return false;
    QList<QByteArray> encoded;
    encoded.reserve(arguments.size());
    for (const QString &argument : arguments) encoded.append(argument.toUtf8());
    std::vector<const char *> argv;
    argv.reserve(encoded.size() + 1);
    for (const QByteArray &argument : encoded) argv.push_back(argument.constData());
    argv.push_back(nullptr);
    mpv_node answer{};
    const int result = mpv_command_ret(impl_->handle, argv.data(), &answer);
    if (result < 0) {
        impl_->lastError = QString::fromUtf8(mpv_error_string(result));
        if (error != nullptr) *error = impl_->lastError;
        return false;
    }
    const QVariant entryId = nodeToVariant(&answer).toMap().value(QStringLiteral("playlist_entry_id"));
    if (entryId.isValid()) impl_->lastEntryId = entryId.toLongLong();
    mpv_free_node_contents(&answer);
    return true;
}

QString MpvPlayer::loadOptions(double startSeconds, const QString &audioFilter)
{
    return entryOptions(startSeconds, audioFilter);
}

bool MpvPlayer::load(const QString &url, double startSeconds, bool paused, const QString &audioFilter)
{
    if (impl_->handle == nullptr) return false;
    impl_->positionTimer.stop();
    impl_->hasPendingPosition = false;
    impl_->positionClock.invalidate();
    if (paused) setPaused(true);
    refreshTrustedRoots(url);
    const QStringList arguments = {
        QStringLiteral("loadfile"), url, QStringLiteral("replace"), QStringLiteral("-1"), loadOptions(startSeconds, audioFilter),
    };
    QString error;
    if (!command(arguments, &error)) return false;
    if (!paused) setPaused(false);
    return true;
}

void MpvPlayer::stop()
{
    if (impl_->handle != nullptr) {
        impl_->positionTimer.stop();
        impl_->hasPendingPosition = false;
        impl_->positionClock.invalidate();
        command({QStringLiteral("stop")});
    }
}

void MpvPlayer::setPaused(bool paused)
{
    if (impl_->handle == nullptr) return;
    int flag = paused ? 1 : 0;
    mpv_set_property(impl_->handle, "pause", MPV_FORMAT_FLAG, &flag);
}

void MpvPlayer::togglePaused()
{
    if (impl_->handle != nullptr) command({QStringLiteral("cycle"), QStringLiteral("pause")});
}

void MpvPlayer::seek(double seconds)
{
    if (impl_->handle != nullptr) {
        impl_->positionTimer.stop();
        impl_->hasPendingPosition = false;
        impl_->positionClock.invalidate();
        command({QStringLiteral("seek"), QString::number(seconds, 'f', 3), QStringLiteral("absolute")});
    }
}

void MpvPlayer::seekRelative(double seconds)
{
    if (impl_->handle != nullptr) {
        impl_->positionTimer.stop();
        impl_->hasPendingPosition = false;
        impl_->positionClock.invalidate();
        command({QStringLiteral("seek"), QString::number(seconds, 'f', 3), QStringLiteral("relative")});
    }
}

QVariantList MpvPlayer::tracks() const
{
#ifdef BAANDER_QT_HAVE_MPV
    return impl_->tracks;
#else
    return {};
#endif
}

bool MpvPlayer::selectSubtitleTrack(int trackId)
{
    if (impl_->handle == nullptr) return false;
    const QByteArray encoded = trackId < 0 ? QByteArrayLiteral("no") : QByteArray::number(trackId);
    return mpv_set_property_string(impl_->handle, "sid", encoded.constData()) >= 0;
}

bool MpvPlayer::selectTrackByStreamIndex(const QString &type, int streamIndex)
{
    if (impl_->handle == nullptr) return false;
    const int trackId = mpvTrackIdForStreamIndex(impl_->tracks, type, streamIndex);
    if (trackId < 0) return false;
    if (type == QStringLiteral("audio")) {
        return mpv_set_property_string(impl_->handle, "aid", QByteArray::number(trackId).constData()) >= 0;
    }
    if (type == QStringLiteral("video")) {
        return mpv_set_property_string(impl_->handle, "vid", QByteArray::number(trackId).constData()) >= 0;
    }
    return selectSubtitleTrack(trackId);
}

bool MpvPlayer::addSubtitleFile(const QString &filePath, const QString &title, const QString &language)
{
    if (impl_->handle == nullptr || filePath.isEmpty()) return false;
    QStringList arguments{QStringLiteral("sub-add"), filePath, QStringLiteral("select")};
    if (!title.isEmpty() || !language.isEmpty()) {
        arguments.append(title);
        if (!language.isEmpty()) arguments.append(language);
    }
    return command(arguments);
}

bool MpvPlayer::removeExternalSubtitles()
{
    if (impl_->handle == nullptr) return false;
    const QVariantList tracks = normalizeTrackList(property(QStringLiteral("track-list")).toList());
    bool ok = true;
    for (const QVariant &entry : tracks) {
        const QVariantMap track = entry.toMap();
        if (track.value(QStringLiteral("type")).toString() != QStringLiteral("sub")
            || !track.value(QStringLiteral("external")).toBool()) {
            continue;
        }
        const int id = track.value(QStringLiteral("id")).toInt();
        if (id >= 0 && !command({QStringLiteral("sub-remove"), QString::number(id)})) ok = false;
    }
    return ok;
}

double MpvPlayer::position() const
{
    return propertyDouble(QStringLiteral("time-pos"), 0.0);
}

double MpvPlayer::duration() const
{
    return propertyDouble(QStringLiteral("duration"), 0.0);
}

bool MpvPlayer::isPaused() const
{
    if (impl_->handle == nullptr) return false;
    int flag = 0;
    if (mpv_get_property(impl_->handle, "pause", MPV_FORMAT_FLAG, &flag) < 0) return false;
    return flag != 0;
}

QString MpvPlayer::propertyString(const QString &name) const
{
    if (impl_->handle == nullptr) return {};
    char *value = mpv_get_property_string(impl_->handle, name.toUtf8().constData());
    if (value == nullptr) return {};
    const QString result = QString::fromUtf8(value);
    mpv_free(value);
    return result;
}

double MpvPlayer::propertyDouble(const QString &name, double fallback) const
{
    if (impl_->handle == nullptr) return fallback;
    double value = 0;
    if (mpv_get_property(impl_->handle, name.toUtf8().constData(), MPV_FORMAT_DOUBLE, &value) >= 0) return value;
    const qint64 integer = propertyInt64(name, std::numeric_limits<qint64>::min());
    if (integer != std::numeric_limits<qint64>::min()) return static_cast<double>(integer);
    const QVariant cached = impl_->properties.value(name);
    return cached.isValid() ? cached.toDouble() : fallback;
}

qint64 MpvPlayer::propertyInt64(const QString &name, qint64 fallback) const
{
    if (impl_->handle == nullptr) return fallback;
    int64_t value = 0;
    if (mpv_get_property(impl_->handle, name.toUtf8().constData(), MPV_FORMAT_INT64, &value) >= 0) {
        return static_cast<qint64>(value);
    }
    bool ok = false;
    const QByteArray text = propertyString(name).toUtf8();
    if (text.isEmpty()) return fallback;
    const qlonglong parsed = text.toLongLong(&ok);
    return ok ? parsed : fallback;
}

bool MpvPlayer::setPropertyString(const QString &name, const QString &value)
{
    if (impl_->handle == nullptr) return false;
    return mpv_set_property_string(impl_->handle, name.toUtf8().constData(), value.toUtf8().constData()) >= 0;
}

bool MpvPlayer::observeProperty(const QString &name)
{
    if (impl_->handle == nullptr) return false;
    const QByteArray encoded = name.toUtf8();
    return mpv_observe_property(impl_->handle, 0, encoded.constData(), MPV_FORMAT_NODE) >= 0;
}

QVariant MpvPlayer::property(const QString &name) const
{
    if (impl_->handle == nullptr) return {};
    mpv_node node;
    if (mpv_get_property(impl_->handle, name.toUtf8().constData(), MPV_FORMAT_NODE, &node) < 0) {
        return {};
    }
    QVariant value = nodeToVariant(&node);
    mpv_free_node_contents(&node);
    return value;
}

bool MpvPlayer::createRenderContext(mpv_render_param *params)
{
#ifdef BAANDER_QT_HAVE_MPV
    if (impl_ == nullptr || impl_->handle == nullptr || params == nullptr) return false;
    // mpv has one at a time, and it belongs to the graphics context that was current when it was made.
    if (impl_->renderContext.load() != nullptr) return false;
    mpv_render_context *context = nullptr;
    const int result = mpv_render_context_create(&context, impl_->handle, params);
    if (result < 0 || context == nullptr) {
        impl_->lastError = QStringLiteral("mpv_render_context_create failed: %1")
                               .arg(QString::fromUtf8(mpv_error_string(result)));
        return false;
    }
    impl_->renderContext.store(context);
    mpv_render_context_set_update_callback(context, renderUpdateCallback, this);
    return true;
#else
    Q_UNUSED(params);
    return false;
#endif
}

bool MpvPlayer::renderFrame(mpv_render_param *params)
{
#ifdef BAANDER_QT_HAVE_MPV
    mpv_render_context *context = impl_ != nullptr ? impl_->renderContext.load() : nullptr;
    if (context == nullptr || params == nullptr) return false;
    const int result = mpv_render_context_render(context, params);
    if (result < 0) impl_->lastError = QString::fromUtf8(mpv_error_string(result));
    return result >= 0;
#else
    Q_UNUSED(params);
    return false;
#endif
}

void MpvPlayer::reportFlip()
{
#ifdef BAANDER_QT_HAVE_MPV
    if (mpv_render_context *context = impl_ != nullptr ? impl_->renderContext.load() : nullptr) {
        mpv_render_context_report_swap(context);
    }
#endif
}

void MpvPlayer::destroyRenderContext()
{
#ifdef BAANDER_QT_HAVE_MPV
    mpv_render_context *context = impl_ != nullptr ? impl_->renderContext.exchange(nullptr) : nullptr;
    if (context == nullptr) return;
    mpv_render_context_set_update_callback(context, nullptr, nullptr);
    mpv_render_context_free(context);
#endif
}

void MpvPlayer::publishPosition(double position)
{
#ifdef BAANDER_QT_HAVE_MPV
    if (!std::isfinite(position)) return;
    impl_->pendingPosition = std::max(0.0, position);
    impl_->hasPendingPosition = true;
    if (impl_->positionTimer.isActive()) return;
    if (!impl_->positionClock.isValid()) {
        flushPendingPosition();
        return;
    }
    const qint64 elapsed = impl_->positionClock.elapsed();
    if (elapsed >= kPositionPublishIntervalMs) {
        flushPendingPosition();
        return;
    }
    impl_->positionTimer.start(static_cast<int>(kPositionPublishIntervalMs - elapsed));
#else
    Q_UNUSED(position);
#endif
}

void MpvPlayer::flushPendingPosition()
{
#ifdef BAANDER_QT_HAVE_MPV
    if (!impl_->hasPendingPosition) return;
    const double position = impl_->pendingPosition;
    impl_->hasPendingPosition = false;
    impl_->positionTimer.stop();
    impl_->positionClock.restart();
    emit positionChanged(position);
#endif
}

void MpvPlayer::processRenderUpdate()
{
    emit renderUpdate();
}

void MpvPlayer::processEvents()
{
    if (impl_->handle == nullptr) return;
    for (;;) {
        mpv_event *event = mpv_wait_event(impl_->handle, 0);
        if (event == nullptr || event->event_id == MPV_EVENT_NONE) break;
        switch (event->event_id) {
        case MPV_EVENT_PROPERTY_CHANGE: {
            auto *property = static_cast<mpv_event_property *>(event->data);
            if (property == nullptr || property->name == nullptr) break;
            const QString name = QString::fromUtf8(property->name);
            QVariant value;
            if (property->format == MPV_FORMAT_NODE && property->data != nullptr) {
                value = nodeToVariant(static_cast<mpv_node *>(property->data));
            } else if (property->data == nullptr) {
                value = QVariant();
            }
            impl_->properties.insert(name, value);
            if (name == QStringLiteral("time-pos")) {
                // The property has no value between files, which is not a move to the start.
                if (value.isValid()) publishPosition(value.toDouble());
            } else if (name == QStringLiteral("duration")) {
                emit durationChanged(value.toDouble());
            } else if (name == QStringLiteral("pause")) {
                emit pauseChanged(value.toBool());
            } else if (name == QStringLiteral("track-list")) {
                if (value.isValid()) {
                    impl_->tracks = normalizeTrackList(value.toList());
                    emit tracksChanged(impl_->tracks);
                }
            }
            emit propertyChanged(name, value);
            break;
        }
        case MPV_EVENT_START_FILE:
            impl_->activeEntryId = static_cast<mpv_event_start_file *>(event->data)->playlist_entry_id;
            break;
        case MPV_EVENT_FILE_LOADED:
            emit fileLoaded(impl_->activeEntryId);
            break;
        case MPV_EVENT_PLAYBACK_RESTART:
            emit playbackRestarted();
            break;
        case MPV_EVENT_END_FILE: {
            const auto *end = static_cast<mpv_event_end_file *>(event->data);
            flushPendingPosition();
            if (end->reason == MPV_END_FILE_REASON_REDIRECT) {
                emit entryReplaced(end->playlist_entry_id, end->playlist_insert_id, end->playlist_insert_num_entries);
            }
            emit endFile(endFileReason(*end), end->playlist_entry_id);
            break;
        }
        case MPV_EVENT_CLIENT_MESSAGE: {
            auto *message = static_cast<mpv_event_client_message *>(event->data);
            if (message == nullptr || message->num_args <= 0) break;
            const QString name = QString::fromUtf8(message->args[0]);
            QStringList arguments;
            for (int i = 1; i < message->num_args; ++i) arguments.append(QString::fromUtf8(message->args[i]));
            emit clientMessage(name, arguments);
            break;
        }
        default:
            break;
        }
    }
}

#else

bool MpvPlayer::initialize(const QMap<QString, QString> &, QString *error)
{
    impl_->lastError = QStringLiteral("libmpv is not available in this build.");
    if (error != nullptr) *error = impl_->lastError;
    return false;
}

QString MpvPlayer::loadOptions(double startSeconds, const QString &audioFilter)
{
    return entryOptions(startSeconds, audioFilter);
}

bool MpvPlayer::command(const QStringList &, QString *error)
{
    impl_->lastError = QStringLiteral("libmpv is not available in this build.");
    if (error != nullptr) *error = impl_->lastError;
    return false;
}

bool MpvPlayer::load(const QString &, double, bool, const QString &) { return false; }
void MpvPlayer::stop() {}
void MpvPlayer::setPaused(bool) {}
void MpvPlayer::togglePaused() {}
void MpvPlayer::seek(double) {}
void MpvPlayer::seekRelative(double) {}
QVariantList MpvPlayer::tracks() const { return {}; }
bool MpvPlayer::selectSubtitleTrack(int) { return false; }
bool MpvPlayer::selectTrackByStreamIndex(const QString &, int) { return false; }
bool MpvPlayer::addSubtitleFile(const QString &, const QString &, const QString &) { return false; }
bool MpvPlayer::removeExternalSubtitles() { return false; }
double MpvPlayer::position() const { return 0.0; }
double MpvPlayer::duration() const { return 0.0; }
bool MpvPlayer::isPaused() const { return false; }
QString MpvPlayer::propertyString(const QString &) const { return {}; }
double MpvPlayer::propertyDouble(const QString &, double fallback) const { return fallback; }
qint64 MpvPlayer::propertyInt64(const QString &, qint64 fallback) const { return fallback; }
bool MpvPlayer::setPropertyString(const QString &, const QString &) { return false; }
bool MpvPlayer::observeProperty(const QString &) { return false; }
QVariant MpvPlayer::property(const QString &) const { return {}; }
bool MpvPlayer::createRenderContext(mpv_render_param *) { return false; }
bool MpvPlayer::renderFrame(mpv_render_param *) { return false; }
void MpvPlayer::reportFlip() {}
void MpvPlayer::destroyRenderContext() {}
void MpvPlayer::processRenderUpdate() {}
void MpvPlayer::processEvents() {}
void MpvPlayer::setStreamOpener(MediaStreamOpener) {}
qint64 MpvPlayer::lastEntryId() const { return -1; }

#endif

} // namespace baander::playback
