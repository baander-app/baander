#pragma once

#include "core/viewing_model.h"

#include <QVariantList>
#include <QVariantMap>

namespace baander::app {

QVariantMap viewingItemToMap(const core::ViewingItem &item);
QVariantList viewingItemsToList(const QList<core::ViewingItem> &items);

QVariantMap videoFileToMap(const core::VideoFile &video);
QVariantList videoFilesToList(const QList<core::VideoFile> &videos);
QVariantMap movieToMap(const core::Movie &movie);
QVariantList moviesToList(const QList<core::Movie> &movies);
QVariantMap seriesToMap(const core::Series &series);
QVariantList seriesToList(const QList<core::Series> &series);
QVariantMap episodeToMap(const core::Episode &episode);
QVariantList episodesToList(const QList<core::Episode> &episodes);
QVariantMap creditToMap(const core::Credit &credit);
QVariantList creditsToList(const QList<core::Credit> &credits);

} // namespace baander::app
