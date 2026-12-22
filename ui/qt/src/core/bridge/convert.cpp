#include "core/bridge/convert.h"

#include <QJsonArray>

namespace baander::core {

client::Json jsonToCore(const QJsonValue &value)
{
    switch (value.type()) {
    case QJsonValue::Bool:
        return value.toBool();
    case QJsonValue::Double: {
        const qint64 integer = value.toInteger();
        return static_cast<double>(integer) == value.toDouble() ? client::Json(integer) : client::Json(value.toDouble());
    }
    case QJsonValue::String:
        return toCore(value.toString());
    case QJsonValue::Array: {
        client::Json array = client::Json::array();
        for (const QJsonValue &item : value.toArray()) array.append(jsonToCore(item));
        return array;
    }
    case QJsonValue::Object: {
        client::Json object = client::Json::object();
        const QJsonObject members = value.toObject();
        for (auto member = members.begin(); member != members.end(); ++member) object.set(toCore(member.key()), jsonToCore(member.value()));
        return object;
    }
    default:
        return {};
    }
}

std::vector<std::string> listToCore(const QStringList &texts)
{
    std::vector<std::string> list;
    for (const QString &text : texts) list.push_back(toCore(text));
    return list;
}

QJsonValue jsonToQt(const client::Json &json)
{
    if (json.isBool()) return json.boolean();
    if (json.isInteger()) return static_cast<qint64>(json.integer());
    if (json.isNumber()) return json.number();
    if (json.isString()) return toQt(json.string());
    if (json.isArray()) {
        QJsonArray array;
        for (const client::Json &item : json.items()) array.append(jsonToQt(item));
        return array;
    }
    if (json.isObject()) {
        QJsonObject object;
        for (const auto &[name, value] : json.members()) object.insert(toQt(name), jsonToQt(value));
        return object;
    }
    return QJsonValue::Null;
}

QStringList listToQt(const std::vector<std::string> &texts)
{
    QStringList list;
    for (const std::string &text : texts) list.append(toQt(text));
    return list;
}

} // namespace baander::core
