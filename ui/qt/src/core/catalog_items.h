#pragma once

#include <QJsonArray>
#include <QJsonObject>
#include <QVariantList>
#include <QVariantMap>

namespace baander::core {

QVariantMap albumItemFromJson(const QJsonObject &album);
QVariantMap artistItemFromJson(const QJsonObject &artist);
QVariantMap playlistItemFromJson(const QJsonObject &playlist);
QVariantMap songItemFromJson(const QJsonObject &song);
QVariantMap recentMusicItemFromJson(const QJsonObject &recent);
QVariantMap movieItemFromJson(const QJsonObject &movie);
QVariantMap seriesItemFromJson(const QJsonObject &series);

QVariantList songItemsFromJsonArray(const QJsonArray &songs);

} // namespace baander::core
