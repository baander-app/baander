#include "core/bridge/convert.h"

#include <QJsonArray>

namespace baander::core {

namespace {

/** Without QJsonValue in between, which takes most of the time a long queue needs. */
client::Json variantToCore(const QVariant &value)
{
    switch (value.typeId()) {
    case QMetaType::QString:
        return toCore(value.toString());
    case QMetaType::QVariantMap: {
        client::Json::Object object;
        const QVariantMap members = value.toMap();
        for (auto member = members.begin(); member != members.end(); ++member) object.emplace(toCore(member.key()), variantToCore(member.value()));
        return object;
    }
    default:
        return jsonToCore(QJsonValue::fromVariant(value));
    }
}

QVariant variantToQt(const client::Json &json)
{
    if (json.isString()) return toQt(json.string());
    if (!json.isObject()) return jsonToQt(json).toVariant();
    QVariantMap object;
    for (const auto &[name, value] : json.members()) object.insert(toQt(name), variantToQt(value));
    return object;
}

} // namespace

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

client::Json::Array tracksToCore(const QVariantList &tracks)
{
    client::Json::Array converted;
    converted.reserve(static_cast<std::size_t>(tracks.size()));
    for (const QVariant &track : tracks) converted.push_back(variantToCore(track));
    return converted;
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

QVariantList tracksToQt(const client::Json::Array &tracks)
{
    QVariantList converted;
    converted.reserve(static_cast<qsizetype>(tracks.size()));
    for (const client::Json &track : tracks) converted.append(variantToQt(track));
    return converted;
}

} // namespace baander::core
