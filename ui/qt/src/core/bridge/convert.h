#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/url.h"

#include <QByteArray>
#include <QByteArrayView>
#include <QJsonObject>
#include <QJsonValue>
#include <QList>
#include <QString>
#include <QStringList>
#include <QStringView>
#include <QUrl>
#include <QVariantList>

#include <optional>
#include <string>
#include <string_view>
#include <type_traits>
#include <vector>

namespace baander::core {

inline std::string toCore(QStringView text) { return text.toUtf8().toStdString(); }
inline std::string_view bytesToCore(QByteArrayView bytes) { return {bytes.data(), static_cast<std::size_t>(bytes.size())}; }
/** Nothing when the address has no host or a broken port. */
inline std::optional<client::Url> urlToCore(const QUrl &url) { return client::Url::parse(toCore(url.toString(QUrl::FullyEncoded))); }
client::Json jsonToCore(const QJsonValue &value);
std::vector<std::string> listToCore(const QStringList &texts);
/** The tracks of a queue, each an object of its own members. */
client::Json::Array tracksToCore(const QVariantList &tracks);

inline QString toQt(std::string_view text) { return QString::fromUtf8(text.data(), static_cast<qsizetype>(text.size())); }
inline QByteArray bytesToQt(std::string_view bytes) { return {bytes.data(), static_cast<qsizetype>(bytes.size())}; }
inline QUrl urlToQt(const client::Url &url) { return QUrl(toQt(url.text()), QUrl::StrictMode); }
QJsonValue jsonToQt(const client::Json &json);
inline QJsonObject objectToQt(const client::Json &json) { return jsonToQt(json).toObject(); }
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
