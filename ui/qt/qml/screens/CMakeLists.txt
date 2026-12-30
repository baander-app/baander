set_source_files_properties(ListeningTiles.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
qt_add_library(screens STATIC)
qt_add_qml_module(screens
    URI Baander.Screens
    VERSION 1.0
    SOURCES
        ../../src/app/mpv_video_surface.cpp
        ../../src/app/mpv_video_surface.h
    QML_FILES
        AppRoot.qml
        AppWorkspace.qml
        AudiobookScreen.qml
        AudiobooksHomeScreen.qml
        CatalogDetailScreen.qml
        CatalogGridScreen.qml
        ChapterList.qml
        ControlHint.qml
        DiscMenuOverlay.qml
        EpisodeRow.qml
        FilmChoices.qml
        FilmFailure.qml
        LibraryRoot.qml
        ListeningTiles.qml
        MovieDetailScreen.qml
        MovieGenres.qml
        MovieGrid.qml
        MoviesHome.qml
        MusicHomeScreen.qml
        NameLink.qml
        NowPlayingPage.qml
        NowPlayingScreen.qml
        NewPinScreen.qml
        PersonTile.qml
        PickerScreen.qml
        PinEntryScreen.qml
        PlayerScreen.qml
        PodcastScreen.qml
        PodcastsHomeScreen.qml
        QrCodeView.qml
        RadioCountriesScreen.qml
        RadioHomeScreen.qml
        SearchScreen.qml
        ServerSetupScreen.qml
        SettingRow.qml
        SettingsRoot.qml
        SettingsScreen.qml
        SeriesDetailScreen.qml
        SeriesGrid.qml
        SignInScreen.qml
        SleepTimes.qml
        SpeechSpeeds.qml
        SpokenAbout.qml
        SpokenGridScreen.qml
        SpokenNowPlayingScreen.qml
        SpokenStart.qml
        TitleGrid.qml
        TechnicalDetailsScreen.qml
        TvHome.qml
        TvPromptOverlay.qml
        TvSendFailureOverlay.qml
        ViewingHomeScreen.qml
        titles.js
        VolumeButton.qml
)
target_include_directories(screens PRIVATE "${CMAKE_CURRENT_SOURCE_DIR}/../../src" "${CMAKE_CURRENT_SOURCE_DIR}/../../src/app")
target_link_libraries(screens PUBLIC componentsplugin desktop_componentsplugin themeplugin playback Qt6::Quick Qt6::OpenGL)
