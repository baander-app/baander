#include "desktop/desktop_api.h"

#include "desktop/desktop_error.h"
#include "desktop/desktop_image_source.h"

#include <QJSEngine>
#include <QJsonDocument>
#include <QJsonObject>
#include <QJsonValue>
#include <QPointer>
#include <QQmlEngine>
#include <QUrl>
#include <QUrlQuery>
#include <QVariantList>
#include <QStringList>

namespace baander::desktop {

using baander::core::ApiRequest;
using baander::core::ApiResponse;

namespace {

/**
 * Convert JSON values into native JS objects and arrays. QJSEngine's generic
 * QVariant conversion wraps arrays in an internal sequence object for which
 * Array.isArray() is false, so QML screens would treat every API list as empty.
 */
QJSValue scriptValue(QJSEngine *engine, const QVariant &value)
{
    if (!value.isValid()) return QJSValue(QJSValue::NullValue);
    if (value.typeId() == QMetaType::QVariantMap || value.typeId() == QMetaType::QVariantHash) {
        const QVariantMap map = value.toMap();
        QJSValue object = engine->newObject();
        for (auto it = map.cbegin(); it != map.cend(); ++it) {
            object.setProperty(it.key(), scriptValue(engine, it.value()));
        }
        return object;
    }
    if (value.typeId() == QMetaType::QVariantList) {
        const QVariantList list = value.toList();
        QJSValue array = engine->newArray(static_cast<quint32>(list.size()));
        for (int i = 0; i < list.size(); ++i) {
            array.setProperty(static_cast<quint32>(i), scriptValue(engine, list.at(i)));
        }
        return array;
    }
    return engine->toScriptValue(value);
}

QJSValue scriptResponse(QJSEngine *engine, const QVariantMap &response)
{
    return scriptValue(engine, QVariant(response));
}

} // namespace

DesktopApi::DesktopApi(DesktopAuthController *auth, QObject *parent)
    : QObject(parent)
    , auth_(auth)
{
    if (auth_) {
        connect(auth_, &DesktopAuthController::authenticatedChanged, this, [this] {
            reset();
            emit sessionChanged();
            emit readyChanged();
        });
        connect(auth_, &DesktopAuthController::serverUrlChanged, this, [this] {
            reset();
            emit sessionChanged();
            emit readyChanged();
        });
    }
}

bool DesktopApi::isReady() const
{
    return auth_ != nullptr && auth_->isAuthenticated();
}

bool DesktopApi::isAuthenticated() const
{
    return isReady();
}

QString DesktopApi::pathWithQuery(const QString &path, const QVariantMap &query)
{
    if (query.isEmpty()) return path;
    QUrl url(path);
    QUrlQuery urlQuery(url);
    for (auto it = query.begin(); it != query.end(); ++it) {
        const QString key = it.key();
        const QVariant value = it.value();
        if (!value.isValid() || value.isNull()) continue;
        if (value.typeId() == QMetaType::QVariantList || value.typeId() == QMetaType::QStringList) {
            const QVariantList list = value.toList();
            for (const QVariant &entry : list) {
                if (entry.isValid() && !entry.isNull()) {
                    urlQuery.addQueryItem(key, entry.toString());
                }
            }
        } else if (value.typeId() == QMetaType::Bool) {
            urlQuery.addQueryItem(key, value.toBool() ? QStringLiteral("true") : QStringLiteral("false"));
        } else {
            urlQuery.addQueryItem(key, value.toString());
        }
    }
    url.setQuery(urlQuery);
    const QString encoded = url.toString(QUrl::FullyEncoded);
    return encoded.isEmpty() ? path : encoded;
}

QVariantMap DesktopApi::responseMap(const ApiResponse &response, bool sessionChanged)
{
    QVariantMap map;
    map.insert(QStringLiteral("ok"), response.ok && !sessionChanged);
    map.insert(QStringLiteral("status"), response.status);
    map.insert(QStringLiteral("data"),
               response.json.isNull() ? QVariant() : desktopImageVariant(response.json.toVariant()));
    map.insert(QStringLiteral("networkError"), response.networkError);
    if (response.ok && !sessionChanged) {
        map.insert(QStringLiteral("error"), QString());
        map.insert(QStringLiteral("errorCode"), QString());
        map.insert(QStringLiteral("errorReason"), QString());
        map.insert(QStringLiteral("retryAfterSeconds"), 0);
        return map;
    }
    if (sessionChanged) {
        map.insert(QStringLiteral("error"), QStringLiteral("Authentication changed while the request was in flight."));
        map.insert(QStringLiteral("errorCode"), QStringLiteral("session_changed"));
        map.insert(QStringLiteral("errorReason"), QString());
        map.insert(QStringLiteral("retryAfterSeconds"), 0);
        return map;
    }
    const DesktopApiError error = parseDesktopApiError(response);
    map.insert(QStringLiteral("error"), error.message);
    map.insert(QStringLiteral("errorCode"), error.code);
    map.insert(QStringLiteral("errorReason"), error.reason);
    map.insert(QStringLiteral("retryAfterSeconds"), error.retryAfterSeconds);
    return map;
}

int DesktopApi::request(const QString &method, const QString &path, const QVariantMap &body,
                        const QVariantMap &query, const QJSValue &callback)
{
    return dispatch(method.trimmed().toUpper(), path, body, query, callback);
}

int DesktopApi::get(const QString &path, const QJSValue &callback)
{
    return dispatch(QStringLiteral("GET"), path, {}, {}, callback);
}

int DesktopApi::getWithQuery(const QString &path, const QVariantMap &query, const QJSValue &callback)
{
    return dispatch(QStringLiteral("GET"), path, {}, query, callback);
}

int DesktopApi::post(const QString &path, const QVariantMap &body, const QJSValue &callback)
{
    return dispatch(QStringLiteral("POST"), path, body, {}, callback);
}

int DesktopApi::postWithQuery(const QString &path, const QVariantMap &body, const QVariantMap &query,
                              const QJSValue &callback)
{
    return dispatch(QStringLiteral("POST"), path, body, query, callback);
}

int DesktopApi::put(const QString &path, const QVariantMap &body, const QJSValue &callback)
{
    return dispatch(QStringLiteral("PUT"), path, body, {}, callback);
}

int DesktopApi::putWithQuery(const QString &path, const QVariantMap &body, const QVariantMap &query,
                             const QJSValue &callback)
{
    return dispatch(QStringLiteral("PUT"), path, body, query, callback);
}

int DesktopApi::patch(const QString &path, const QVariantMap &body, const QJSValue &callback)
{
    return dispatch(QStringLiteral("PATCH"), path, body, {}, callback);
}

int DesktopApi::patchWithQuery(const QString &path, const QVariantMap &body, const QVariantMap &query,
                               const QJSValue &callback)
{
    return dispatch(QStringLiteral("PATCH"), path, body, query, callback);
}

int DesktopApi::remove(const QString &path, const QVariantMap &body, const QJSValue &callback)
{
    return dispatch(QStringLiteral("DELETE"), path, body, {}, callback);
}

int DesktopApi::removeWithQuery(const QString &path, const QVariantMap &body, const QVariantMap &query,
                                const QJSValue &callback)
{
    return dispatch(QStringLiteral("DELETE"), path, body, query, callback);
}

int DesktopApi::del(const QString &path, const QVariantMap &body, const QJSValue &callback)
{
    return dispatch(QStringLiteral("DELETE"), path, body, {}, callback);
}

QString DesktopApi::imageSource(const QString &url) const
{
    return desktopImageSource(url);
}

void DesktopApi::reset()
{
    ++sessionGeneration_;
    emit resetOccurred();
}

int DesktopApi::dispatch(const QString &method, const QString &path, const QVariantMap &body,
                         const QVariantMap &query, const QJSValue &callback)
{
    const int requestId = nextRequestId_++;
    if (!auth_ || !auth_->apiClient()) {
        QVariantMap failure{
            {QStringLiteral("ok"), false},
            {QStringLiteral("status"), 0},
            {QStringLiteral("data"), QVariant()},
            {QStringLiteral("error"), QStringLiteral("The desktop API bridge is not connected.")},
            {QStringLiteral("errorCode"), QStringLiteral("bridge_unavailable")},
            {QStringLiteral("errorReason"), QString()},
            {QStringLiteral("retryAfterSeconds"), 0},
            {QStringLiteral("networkError"), 0},
        };
        emit responseReady(requestId, failure);
        if (callback.isCallable()) {
            QJSEngine *engine = qmlEngine(this);
            if (engine == nullptr) engine = qjsEngine(this);
            if (engine != nullptr) {
                callback.call(QJSValueList{scriptResponse(engine, failure)});
            }
        }
        return requestId;
    }

    ApiRequest request;
    request.method = method.toLatin1();
    request.path = pathWithQuery(path, query);
    if (!body.isEmpty()) {
        const QJsonObject object = QJsonObject::fromVariantMap(body);
        request.body = QJsonDocument(object).toJson(QJsonDocument::Compact);
        request.contentType = "application/json";
    }
    request.authenticated = true;
    request.dpop = true;
    request.headers.append({QByteArrayLiteral("X-Requested-With"), QByteArrayLiteral("XMLHttpRequest")});

    const quint64 generation = sessionGeneration_;
    QPointer<DesktopApi> self(this);
    QJSValue callbackCopy = callback;
    auth_->apiClient()->send(request, [self, requestId, generation, callbackCopy](const ApiResponse &response) mutable {
        if (!self) return;
        const bool stale = self->sessionGeneration_ != generation;
        const QVariantMap map = responseMap(response, stale);
        emit self->responseReady(requestId, map);
        if (callbackCopy.isCallable()) {
            QJSEngine *engine = qmlEngine(self);
            if (engine == nullptr) engine = qjsEngine(self);
            if (engine != nullptr) {
                callbackCopy.call(QJSValueList{scriptResponse(engine, map)});
            }
        }
    });
    return requestId;
}

} // namespace baander::desktop
