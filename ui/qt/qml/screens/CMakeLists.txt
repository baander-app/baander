qt_add_library(screens STATIC)
qt_add_qml_module(screens
    URI Baander.Screens
    VERSION 1.0
    QML_FILES
        ArtworkImage.qml
        MovieDetailScreen.qml
        MovieGrid.qml
        MoviesHome.qml
        QrCodeView.qml
        SeriesDetailScreen.qml
        SeriesGrid.qml
        SignInScreen.qml
        TvHome.qml
        ViewingHomeScreen.qml
)
target_link_libraries(screens PUBLIC componentsplugin themeplugin Qt6::Quick)
