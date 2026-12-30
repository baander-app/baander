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
        CatalogDetailScreen.qml
        CatalogGridScreen.qml
        DiscMenuOverlay.qml
        LibraryRoot.qml
        MovieDetailScreen.qml
        MovieGrid.qml
        MoviesHome.qml
        MusicHomeScreen.qml
        NowPlayingScreen.qml
        NewPinScreen.qml
        PersonTile.qml
        PickerScreen.qml
        PinEntryScreen.qml
        PlayerScreen.qml
        QrCodeView.qml
        SearchScreen.qml
        ServerSetupScreen.qml
        SettingRow.qml
        SettingsRoot.qml
        SettingsScreen.qml
        SeriesDetailScreen.qml
        SeriesGrid.qml
        SignInScreen.qml
        TechnicalDetailsScreen.qml
        TvHome.qml
        TvPromptOverlay.qml
        TvSendFailureOverlay.qml
        ViewingHomeScreen.qml
)
target_include_directories(screens PRIVATE "${CMAKE_CURRENT_SOURCE_DIR}/../../src" "${CMAKE_CURRENT_SOURCE_DIR}/../../src/app")
target_link_libraries(screens PUBLIC componentsplugin themeplugin playback Qt6::Quick Qt6::OpenGL)
