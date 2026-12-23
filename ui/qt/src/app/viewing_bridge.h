#pragma once

#include "core/viewing_model.h"

#include <QVariantList>
#include <QVariantMap>

/** The rows of the television mode's pages: the server's members, with what the client core says about them. */
namespace baander::app {

QVariantList viewingItemsToList(const QList<core::ViewingItem> &items);
QVariantMap movieToMap(const core::Movie &movie);
QVariantList moviesToList(const QList<core::Movie> &movies);
QVariantList seriesToList(const QList<core::Series> &series);
/** With the season it opens at and the episode that each tab plays. Both lists are those of this file. */
QVariantMap seriesToMap(const core::Series &series, const QVariantList &episodes, const QVariantList &upNext);
QVariantList episodesToList(const QList<core::Episode> &episodes);
QVariantList creditsToList(const QList<core::Credit> &credits);

} // namespace baander::app
