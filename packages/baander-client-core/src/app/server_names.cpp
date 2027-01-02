#include "baander/client/app/server_names.h"

#include "baander/client/app/admin_library_names.h"
#include "baander/client/app/admin_operations_names.h"
#include "baander/client/app/admin_people_names.h"
#include "baander/client/app/audiobook_names.h"
#include "baander/client/app/book_names.h"
#include "baander/client/app/favorite_names.h"
#include "baander/client/app/library_names.h"
#include "baander/client/app/lyrics_names.h"
#include "baander/client/app/metadata_names.h"
#include "baander/client/app/music_names.h"
#include "baander/client/app/notification_names.h"
#include "baander/client/app/party_names.h"
#include "baander/client/app/playlist_names.h"
#include "baander/client/app/podcast_names.h"
#include "baander/client/app/radio_names.h"
#include "baander/client/app/reader_names.h"
#include "baander/client/app/reading_names.h"
#include "baander/client/app/search_names.h"
#include "baander/client/app/settings_names.h"
#include "baander/client/app/video_names.h"
#include "baander/client/library/favorites.h"

#include <memory>

namespace baander::client {

void addServerNames(Registry &names, Loop &loop, SignedInAccount &session, LiveUpdates &live, Storage &storage, Log &log, PartyClient *party)
{
    ApiClient &api = session.api();
    addLibraryNames(names, loop, api, live);
    addAudiobookNames(names, loop, api, live);
    const auto favorites = std::make_shared<Favorites>(loop, api);
    const auto habits = addReaderNames(names, loop, session, storage, log);
    addBookNames(names, loop, session, live, storage, log, favorites, habits);
    addFavoriteNames(names, loop, api, live, favorites);
    addLyricsNames(names, loop, api, live);
    addMusicNames(names, loop, api, live);
    addNotificationNames(names, loop, api, live);
    addPlaylistNames(names, loop, api, live);
    addPodcastNames(names, loop, api, live);
    addRadioNames(names, loop, api, live);
    addReadingNames(names, loop, session, live, storage, log, favorites, habits);
    addSearchNames(names, loop, api, live);
    addAdminPeopleNames(names, loop, api, live);
    addSettingsNames(names, loop, session, live);
    addVideoNames(names, loop, api, live);
    addAdminOperationsNames(names, loop, api, live);
    addAdminLibraryNames(names, loop, api, live);
    addPartyNames(names, loop, session, live, party);
    addMetadataNames(names, loop, api, live);
}

} // namespace baander::client
