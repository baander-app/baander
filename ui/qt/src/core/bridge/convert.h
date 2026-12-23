#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/time.h"
#include "baander/client/base/url.h"

#include <QByteArray>
#include <QByteArrayView>
#include <QDateTime>
#include <QJsonObject>
#include <QJsonValue>
#include <QList>
#include <QString>
#include <QStringList>
#include <QStringView>
#include <QTimeZone>
#include <QUrl>
#include <QVariantList>
#include <QVariantMap>

#include <optional>
#include <string>
#include <string_view>
#include <type_traits>
#include <vector>

namespace baander::core {

inline std::string toCore(QStringView text) { return text.toUtf8().toStdString(); }
inline std::string_view bytesToCore(QByteArrayView bytes) { return {bytes.data(), static_cast<std::size_t>(bytes.size())}; }
/** Nothing for an address that client::Url refuses. */
inline std::optional<client::Url> urlToCore(const QUrl &url) { return client::Url::parse(toCore(url.toString(QUrl::FullyEncoded))); }
inline client::WallTime timeToCore(const QDateTime &time) { return client::WallTime(client::milliseconds(time.toMSecsSinceEpoch())); }
client::Json jsonToCore(const QJsonValue &value);
inline client::Json mapToCore(const QVariantMap &map) { return jsonToCore(QJsonObject::fromVariantMap(map)); }
std::vector<std::string> listToCore(const QStringList &texts);
/** The tracks of a queue, each an object of its own members. */
client::Json::Array tracksToCore(const QVariantList &tracks);

inline QString toQt(std::string_view text) { return QString::fromUtf8(text.data(), static_cast<qsizetype>(text.size())); }
inline QByteArray bytesToQt(std::string_view bytes) { return {bytes.data(), static_cast<qsizetype>(bytes.size())}; }
inline QUrl urlToQt(const client::Url &url) { return QUrl(toQt(url.text()), QUrl::StrictMode); }
inline QDateTime timeToQt(client::WallTime time) { return QDateTime::fromMSecsSinceEpoch(time.time_since_epoch().count(), QTimeZone::UTC); }
QJsonValue jsonToQt(const client::Json &json);
inline QJsonObject objectToQt(const client::Json &json) { return jsonToQt(json).toObject(); }
inline QVariantMap mapToQt(const client::Json &json) { return objectToQt(json).toVariantMap(); }
QStringList listToQt(const std::vector<std::string> &texts);
template<class Value, class Convert>
auto listToQt(const std::vector<Value> &values, Convert convert)
{
    QList<std::invoke_result_t<Convert, const Value &>> list;
    for (const Value &value : values) list.append(convert(value));
    return list;
}
QVariantList tracksToQt(const client::Json::Array &tracks);

} // namespace baander::core
