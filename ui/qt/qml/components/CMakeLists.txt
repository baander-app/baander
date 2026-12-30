# The desktop's components contain the same files.
set(server_picture "${CMAKE_CURRENT_SOURCE_DIR}/../pictures/ServerPicture.qml")
set_source_files_properties("${server_picture}" PROPERTIES QT_RESOURCE_ALIAS ServerPicture.qml)
set_source_files_properties(SameItem.qml Arrows.qml Motion.qml TvCanvas.qml PROPERTIES QT_QML_SINGLETON_TYPE TRUE)
set(lucide_icons "${CMAKE_CURRENT_SOURCE_DIR}/../desktop/components/LucideIcons.qml")
set_source_files_properties("${lucide_icons}" PROPERTIES QT_RESOURCE_ALIAS LucideIcons.qml QT_QML_SINGLETON_TYPE TRUE)

qt_add_library(components STATIC)
qt_add_qml_module(components
    URI Baander.Components
    VERSION 1.0
    QML_FILES
        AppShell.qml
        Arrows.qml
        ArtworkImage.qml
        BackControl.qml
        TvCanvas.qml
        CastList.qml
        FocusButton.qml
        FocusList.qml
        FocusRing.qml
        Focusable.qml
        Glide.qml
        Icon.qml
        LetterStrip.qml
        ListRow.qml
        ListState.qml
        MediaGrid.qml
        MediaRow.qml
        MediaTile.qml
        Motion.qml
        NavigationStack.qml
        OnScreenKeyboard.qml
        Panel.qml
        PlayActions.qml
        Prompt.qml
        Rail.qml
        RestTile.qml
        RetryLine.qml
        SameItem.qml
        SeekBar.qml
        Slide.qml
        StartPage.qml
        StationTile.qml
        TabRow.qml
        TileSize.qml
        TitlePicture.qml
        TypeText.qml
        TypedText.qml
        "${server_picture}"
        "${lucide_icons}"
    SOURCES
        ../../src/core/name_letters.cpp
        ../../src/core/name_letters.h
)
# The generated type registration includes the headers by their names alone.
target_include_directories(components PRIVATE ../../src/core)
target_link_libraries(components PUBLIC themeplugin typographyplugin core Qt6::Quick)
