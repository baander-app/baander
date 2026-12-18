# Finds the pinned LGPL FFmpeg and libmpv build and exposes targets to build and check it.
#
# BAANDER_QT_MEDIA_PREFIX points at the install prefix created by
# build-lgpl-media.sh. When it is absent the Qt build continues without libmpv;
# BAANDER_QT_REQUIRE_MPV makes a missing build a configure error.

include_guard(GLOBAL)

set(BAANDER_QT_MEDIA_PREFIX "" CACHE PATH "Install prefix of the pinned LGPL FFmpeg and libmpv build")
option(BAANDER_QT_REQUIRE_MPV "Fail configure when the pinned LGPL libmpv build is not found" OFF)

if(BAANDER_QT_MEDIA_PREFIX)
    set(_baander_qt_media_prefix "${BAANDER_QT_MEDIA_PREFIX}")
else()
    set(_baander_qt_media_prefix "${CMAKE_BINARY_DIR}/lgpl-media")
endif()
set(BAANDER_QT_MEDIA_PREFIX_RESOLVED "${_baander_qt_media_prefix}" CACHE INTERNAL
    "Install prefix used for the pinned LGPL FFmpeg and libmpv build")

add_custom_target(lgpl-media
    COMMAND bash "${CMAKE_CURRENT_LIST_DIR}/build-lgpl-media.sh" --prefix "${_baander_qt_media_prefix}"
    COMMENT "Building pinned LGPL FFmpeg and libmpv into ${_baander_qt_media_prefix}"
    USES_TERMINAL VERBATIM)
add_custom_target(lgpl-media-check
    COMMAND bash "${CMAKE_CURRENT_LIST_DIR}/check-lgpl-media.sh" --prefix "${_baander_qt_media_prefix}"
    COMMENT "Checking LGPL FFmpeg and libmpv configuration and features"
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
    set(BAANDER_QT_HAVE_MPV ON CACHE INTERNAL "Whether the pinned LGPL libmpv is linked")
    message(STATUS "baander-qt media: LGPL libmpv enabled from ${_baander_qt_media_prefix}")

    # The loudness worker decodes tracks with the same pinned decode-only FFmpeg.
    find_path(BAANDER_QT_FFMPEG_INCLUDE_DIR NAMES libavformat/avformat.h
        PATHS "${_baander_qt_media_prefix}/include" NO_DEFAULT_PATH)
    set(_baander_qt_ffmpeg_libs "")
    set(_baander_qt_ffmpeg_ok TRUE)
    foreach(_name IN ITEMS avformat avcodec avutil swresample)
        find_library(BAANDER_QT_${_name}_LIBRARY NAMES ${_name}
            PATHS "${_baander_qt_media_prefix}/lib" "${_baander_qt_media_prefix}/lib64" NO_DEFAULT_PATH)
        if(BAANDER_QT_${_name}_LIBRARY)
            list(APPEND _baander_qt_ffmpeg_libs "${BAANDER_QT_${_name}_LIBRARY}")
        else()
            set(_baander_qt_ffmpeg_ok FALSE)
        endif()
    endforeach()
    if(BAANDER_QT_FFMPEG_INCLUDE_DIR AND _baander_qt_ffmpeg_ok)
        set(BAANDER_QT_FFMPEG_LIBRARIES "${_baander_qt_ffmpeg_libs}" CACHE INTERNAL
            "Pinned LGPL FFmpeg libraries for the loudness worker")
        set(BAANDER_QT_HAVE_FFMPEG ON CACHE INTERNAL "Whether the pinned LGPL FFmpeg is linked")
        message(STATUS "baander-qt media: LGPL FFmpeg enabled from ${_baander_qt_media_prefix}")
    else()
        set(BAANDER_QT_HAVE_FFMPEG OFF CACHE INTERNAL "Whether the pinned LGPL FFmpeg is linked")
        message(STATUS "baander-qt media: FFmpeg libraries not found; loudness measurement falls back to 0 dB")
    endif()
elseif(BAANDER_QT_REQUIRE_MPV)
    message(FATAL_ERROR
        "baander-qt media: libmpv was not found under ${_baander_qt_media_prefix}. "
        "Build it with: cmake --build <build> --target lgpl-media, or set BAANDER_QT_MEDIA_PREFIX.")
else()
    set(BAANDER_QT_HAVE_MPV OFF CACHE INTERNAL "Whether the pinned LGPL libmpv is linked")
    set(BAANDER_QT_HAVE_FFMPEG OFF CACHE INTERNAL "Whether the pinned LGPL FFmpeg is linked")
    message(STATUS "baander-qt media: libmpv disabled (set BAANDER_QT_MEDIA_PREFIX or build target lgpl-media)")
endif()
