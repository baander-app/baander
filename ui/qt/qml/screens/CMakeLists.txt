qt_add_library(screens STATIC)
qt_add_qml_module(screens
    URI Baander.Screens
    VERSION 1.0
    QML_FILES
        AppRoot.qml
        AppWorkspace.qml
        ArtworkImage.qml
        BoxSettingsScreen.qml
        CatalogDetailScreen.qml
        CatalogGridScreen.qml
        DiscMenuOverlay.qml
        LibraryRoot.qml
        MovieDetailScreen.qml
        MovieGrid.qml
        MoviesHome.qml
        MusicHomeScreen.qml
        NowPlayingScreen.qml
        PickerScreen.qml
        PinEntryScreen.qml
        PlayerScreen.qml
        QrCodeView.qml
        SearchScreen.qml
        MemberSettingsScreen.qml
        SeriesDetailScreen.qml
        SeriesGrid.qml
        SignInScreen.qml
        TvHome.qml
        TvPromptOverlay.qml
        TvSendFailureOverlay.qml
        ViewingHomeScreen.qml
)
target_link_libraries(screens PUBLIC componentsplugin themeplugin Qt6::Quick)
