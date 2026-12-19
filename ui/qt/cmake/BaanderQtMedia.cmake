# Finds the exported FFmpeg and libmpv prefix built from docker/ffmpeg and
# exposes targets to build and check the prefix.
#
# BAANDER_QT_MEDIA_PREFIX points at the prefix created by
# ui/qt/cmake/build-qt-media.sh. When it is absent the Qt build continues
# without libmpv; BAANDER_QT_REQUIRE_MPV makes a missing build a configure
# error.

include_guard(GLOBAL)

set(BAANDER_QT_MEDIA_PREFIX "" CACHE PATH "Install prefix of the docker/ffmpeg Qt media build")
option(BAANDER_QT_REQUIRE_MPV "Fail configure when the Qt media libmpv build is not found" OFF)
set(BAANDER_QT_MEDIA_CHECK_SCRIPT "${CMAKE_CURRENT_LIST_DIR}/../../../docker/ffmpeg/qt-media-check.sh"
    CACHE INTERNAL "Checks the exported Qt media prefix")

if(BAANDER_QT_MEDIA_PREFIX)
    set(_baander_qt_media_prefix "${BAANDER_QT_MEDIA_PREFIX}")
else()
    set(_baander_qt_media_prefix "${CMAKE_BINARY_DIR}/qt-media")
endif()
set(BAANDER_QT_MEDIA_PREFIX_RESOLVED "${_baander_qt_media_prefix}" CACHE INTERNAL
    "Install prefix used for the docker/ffmpeg FFmpeg and libmpv build")

add_custom_target(qt-media
    COMMAND bash "${CMAKE_CURRENT_LIST_DIR}/build-qt-media.sh" --prefix "${_baander_qt_media_prefix}"
    COMMENT "Building the docker/ffmpeg FFmpeg and libmpv prefix into ${_baander_qt_media_prefix}"
    USES_TERMINAL VERBATIM)
add_custom_target(qt-media-check
    COMMAND bash "${BAANDER_QT_MEDIA_CHECK_SCRIPT}" --prefix "${_baander_qt_media_prefix}"
    COMMENT "Checking the docker/ffmpeg FFmpeg and libmpv prefix configuration and features"
    USES_TERMINAL VERBATIM)

set(_baander_qt_mpv_library "")
foreach(_dir IN ITEMS lib lib64)
    if(EXISTS "${_baander_qt_media_prefix}/${_dir}/libmpv.so" AND NOT _baander_qt_mpv_library)
        set(_baander_qt_mpv_library "${_baander_qt_media_prefix}/${_dir}/libmpv.so")
    endif()
endforeach()
find_path(BAANDER_QT_MPV_INCLUDE_DIR NAMES mpv/client.h
    PATHS "${_baander_qt_media_prefix}/include" NO_DEFAULT_PATH)

if(_baander_qt_mpv_library AND BAANDER_QT_MPV_INCLUDE_DIR)
    add_library(mpv::libmpv SHARED IMPORTED)
    set_target_properties(mpv::libmpv PROPERTIES
        IMPORTED_LOCATION "${_baander_qt_mpv_library}"
        INTERFACE_INCLUDE_DIRECTORIES "${BAANDER_QT_MPV_INCLUDE_DIR}")
    get_filename_component(_baander_qt_mpv_dir "${_baander_qt_mpv_library}" DIRECTORY)
    list(APPEND CMAKE_BUILD_RPATH "${_baander_qt_mpv_dir}")
    list(REMOVE_DUPLICATES CMAKE_BUILD_RPATH)
    set(BAANDER_QT_HAVE_MPV ON CACHE INTERNAL "Whether the docker/ffmpeg libmpv is linked")
    message(STATUS "baander-qt media: libmpv enabled from ${_baander_qt_media_prefix}")

    # The loudness worker decodes tracks with the same exported FFmpeg build.
    find_path(BAANDER_QT_FFMPEG_INCLUDE_DIR NAMES libavformat/avformat.h
        PATHS "${_baander_qt_media_prefix}/include" NO_DEFAULT_PATH)
    set(_baander_qt_ffmpeg_libs "")
    set(_baander_qt_ffmpeg_ok TRUE)
    foreach(_name IN ITEMS avformat avcodec avutil swresample)
        find_library(BAANDER_QT_${_name}_LIBRARY NAMES ${_name}
            PATHS "${_baander_qt_media_prefix}/lib" "${_baander_qt_media_prefix}/lib64" NO_DEFAULT_PATH)
        if(BAANDER_QT_${_name}_LIBRARY)
            list(APPEND _baander_qt_ffmpeg_libs "${BAANDER_QT_${_name}_LIBRARY}")
            get_filename_component(_baander_qt_ffmpeg_dir "${BAANDER_QT_${_name}_LIBRARY}" DIRECTORY)
            list(APPEND CMAKE_BUILD_RPATH "${_baander_qt_ffmpeg_dir}")
        else()
            set(_baander_qt_ffmpeg_ok FALSE)
        endif()
    endforeach()
    list(REMOVE_DUPLICATES CMAKE_BUILD_RPATH)
    if(BAANDER_QT_FFMPEG_INCLUDE_DIR AND _baander_qt_ffmpeg_ok)
        set(BAANDER_QT_FFMPEG_LIBRARIES "${_baander_qt_ffmpeg_libs}" CACHE INTERNAL
            "Exported FFmpeg shared libraries for the loudness worker")
        add_library(baander::qt_ffmpeg INTERFACE IMPORTED)
        set_target_properties(baander::qt_ffmpeg PROPERTIES
            INTERFACE_INCLUDE_DIRECTORIES "${BAANDER_QT_FFMPEG_INCLUDE_DIR}"
            INTERFACE_LINK_LIBRARIES "${_baander_qt_ffmpeg_libs}")
        set(BAANDER_QT_HAVE_FFMPEG ON CACHE INTERNAL "Whether the exported FFmpeg is linked")
        message(STATUS "baander-qt media: FFmpeg enabled from ${_baander_qt_media_prefix}")
    else()
        set(BAANDER_QT_HAVE_FFMPEG OFF CACHE INTERNAL "Whether the exported FFmpeg is linked")
        message(STATUS "baander-qt media: FFmpeg libraries not found; loudness measurement falls back to 0 dB")
    endif()
elseif(BAANDER_QT_REQUIRE_MPV)
    message(FATAL_ERROR
        "baander-qt media: libmpv was not found under ${_baander_qt_media_prefix}. "
        "Build it with: cmake --build <build> --target qt-media, or set BAANDER_QT_MEDIA_PREFIX.")
else()
    set(BAANDER_QT_HAVE_MPV OFF CACHE INTERNAL "Whether the docker/ffmpeg libmpv is linked")
    set(BAANDER_QT_HAVE_FFMPEG OFF CACHE INTERNAL "Whether the exported FFmpeg is linked")
    message(STATUS "baander-qt media: libmpv disabled (set BAANDER_QT_MEDIA_PREFIX or build target qt-media)")
endif()
