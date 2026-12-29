# Finds the exported FFmpeg, libplacebo, libbac and libmpv prefix built from
# docker/ffmpeg and exposes targets to build and check the prefix on Linux,
# macOS and Windows.
#
# BAANDER_QT_MEDIA_PREFIX points at the prefix created by
# ui/qt/cmake/build-qt-media.sh on Linux (Docker) or
# docker/ffmpeg/build-qt-media-native.py on macOS/Windows/Linux. When it is
# absent the Qt build continues without libmpv; BAANDER_QT_REQUIRE_MPV makes a
# missing build a configure error.

include_guard(GLOBAL)

set(BAANDER_QT_MEDIA_PREFIX "" CACHE PATH "Install prefix of the Bånder Qt media build")
option(BAANDER_QT_REQUIRE_MPV "Fail configure when libmpv is not found in the media prefix" OFF)
set(BAANDER_QT_MEDIA_CHECK_SCRIPT "${CMAKE_CURRENT_LIST_DIR}/../../../docker/ffmpeg/qt-media-check.sh"
    CACHE INTERNAL "POSIX wrapper for the cross-platform Qt media check")
set(BAANDER_QT_MEDIA_CHECK_PY "${CMAKE_CURRENT_LIST_DIR}/../../../docker/ffmpeg/qt-media-check.py"
    CACHE INTERNAL "Cross-platform Qt media prefix checker")
set(BAANDER_QT_MEDIA_NATIVE_SCRIPT "${CMAKE_CURRENT_LIST_DIR}/../../../docker/ffmpeg/build-qt-media-native.py"
    CACHE INTERNAL "Native Qt media prefix builder for macOS/Windows/Linux")
find_package(Python3 COMPONENTS Interpreter QUIET)

if(BAANDER_QT_MEDIA_PREFIX)
    set(_baander_qt_media_prefix "${BAANDER_QT_MEDIA_PREFIX}")
else()
    set(_baander_qt_media_prefix "${CMAKE_BINARY_DIR}/qt-media")
endif()
set(BAANDER_QT_MEDIA_PREFIX_RESOLVED "${_baander_qt_media_prefix}" CACHE INTERNAL
    "Install prefix used for the Qt media build")

if(Python3_Interpreter_FOUND)
    set(BAANDER_QT_MEDIA_CHECK_COMMAND "${Python3_EXECUTABLE}" "${BAANDER_QT_MEDIA_CHECK_PY}"
        --prefix "${_baander_qt_media_prefix}" CACHE INTERNAL "Qt media check command")
elseif(NOT WIN32)
    set(BAANDER_QT_MEDIA_CHECK_COMMAND bash "${BAANDER_QT_MEDIA_CHECK_SCRIPT}"
        --prefix "${_baander_qt_media_prefix}" CACHE INTERNAL "Qt media check command")
else()
    set(BAANDER_QT_MEDIA_CHECK_COMMAND "" CACHE INTERNAL "Qt media check command")
endif()

if(APPLE OR WIN32)
    if(Python3_Interpreter_FOUND)
        set(_baander_qt_media_build_command "${Python3_EXECUTABLE}" "${BAANDER_QT_MEDIA_NATIVE_SCRIPT}"
            --prefix "${_baander_qt_media_prefix}")
        set(_baander_qt_media_build_comment "Building the native FFmpeg, libbac and libmpv prefix into ${_baander_qt_media_prefix}")
    else()
        set(_baander_qt_media_build_command ${CMAKE_COMMAND} -E echo
            "Python 3 is required to build the native qt-media prefix on macOS and Windows")
        set(_baander_qt_media_build_comment "Python 3 is required for the native qt-media build")
    endif()
else()
    set(_baander_qt_media_build_command bash "${CMAKE_CURRENT_LIST_DIR}/build-qt-media.sh"
        --prefix "${_baander_qt_media_prefix}")
    set(_baander_qt_media_build_comment "Building the docker/ffmpeg FFmpeg and libmpv prefix into ${_baander_qt_media_prefix}")
endif()
add_custom_target(qt-media
    COMMAND ${_baander_qt_media_build_command}
    COMMENT "${_baander_qt_media_build_comment}"
    USES_TERMINAL VERBATIM)

if(BAANDER_QT_MEDIA_CHECK_COMMAND)
    add_custom_target(qt-media-check
        COMMAND ${BAANDER_QT_MEDIA_CHECK_COMMAND}
        COMMENT "Checking the Qt media prefix configuration, linkage and features"
        USES_TERMINAL VERBATIM)
else()
    add_custom_target(qt-media-check
        COMMAND ${CMAKE_COMMAND} -E echo "Python 3 is required for qt-media-check on Windows"
        COMMAND ${CMAKE_COMMAND} -E false)
endif()

# Locate libmpv: ELF .so on Linux, .dylib on macOS, import library + DLL on Windows.
set(_baander_qt_mpv_library "")
set(_baander_qt_mpv_runtime "")
if(WIN32)
    file(GLOB _baander_qt_mpv_dlls "${_baander_qt_media_prefix}/bin/*mpv*.dll" "${_baander_qt_media_prefix}/bin/mpv*.dll")
    file(GLOB _baander_qt_mpv_implibs
        "${_baander_qt_media_prefix}/lib/*mpv*.lib" "${_baander_qt_media_prefix}/lib/mpv*.lib"
        "${_baander_qt_media_prefix}/lib/*mpv*.dll.a" "${_baander_qt_media_prefix}/lib/mpv*.dll.a")
    if(_baander_qt_mpv_dlls)
        list(GET _baander_qt_mpv_dlls 0 _baander_qt_mpv_runtime)
    endif()
    if(_baander_qt_mpv_implibs)
        list(GET _baander_qt_mpv_implibs 0 _baander_qt_mpv_library)
    endif()
elseif(APPLE)
    find_library(BAANDER_QT_MPV_LIBRARY NAMES mpv
        PATHS "${_baander_qt_media_prefix}/lib" "${_baander_qt_media_prefix}/lib64" NO_DEFAULT_PATH)
    if(BAANDER_QT_MPV_LIBRARY)
        set(_baander_qt_mpv_library "${BAANDER_QT_MPV_LIBRARY}")
    endif()
else()
    foreach(_dir IN ITEMS lib lib64)
        if(EXISTS "${_baander_qt_media_prefix}/${_dir}/libmpv.so" AND NOT _baander_qt_mpv_library)
            set(_baander_qt_mpv_library "${_baander_qt_media_prefix}/${_dir}/libmpv.so")
        endif()
        if(EXISTS "${_baander_qt_media_prefix}/${_dir}/libmpv.so.2" AND NOT _baander_qt_mpv_library)
            set(_baander_qt_mpv_library "${_baander_qt_media_prefix}/${_dir}/libmpv.so.2")
        endif()
    endforeach()
    set(_baander_qt_mpv_runtime "${_baander_qt_mpv_library}")
endif()
find_path(BAANDER_QT_MPV_INCLUDE_DIR NAMES mpv/client.h
    PATHS "${_baander_qt_media_prefix}/include" NO_DEFAULT_PATH)

if(_baander_qt_mpv_library AND BAANDER_QT_MPV_INCLUDE_DIR AND NOT (WIN32 AND NOT _baander_qt_mpv_runtime))
    add_library(mpv::libmpv SHARED IMPORTED)
    if(WIN32)
        set_target_properties(mpv::libmpv PROPERTIES
            IMPORTED_LOCATION "${_baander_qt_mpv_runtime}"
            IMPORTED_IMPLIB "${_baander_qt_mpv_library}"
            INTERFACE_INCLUDE_DIRECTORIES "${BAANDER_QT_MPV_INCLUDE_DIR}")
    else()
        set_target_properties(mpv::libmpv PROPERTIES
            IMPORTED_LOCATION "${_baander_qt_mpv_library}"
            INTERFACE_INCLUDE_DIRECTORIES "${BAANDER_QT_MPV_INCLUDE_DIR}")
    endif()
    get_filename_component(_baander_qt_mpv_dir "${_baander_qt_mpv_library}" DIRECTORY)
    list(APPEND CMAKE_BUILD_RPATH "${_baander_qt_mpv_dir}")
    if(APPLE)
        set(CMAKE_MACOSX_RPATH ON)
        list(APPEND CMAKE_BUILD_RPATH "@loader_path/../lib")
        if(NOT CMAKE_INSTALL_RPATH)
            set(CMAKE_INSTALL_RPATH "@loader_path/../lib")
        endif()
    elseif(NOT WIN32)
        if(NOT CMAKE_INSTALL_RPATH)
            set(CMAKE_INSTALL_RPATH "$ORIGIN/../lib")
        endif()
    endif()
    list(REMOVE_DUPLICATES CMAKE_BUILD_RPATH)
    set(BAANDER_QT_HAVE_MPV ON CACHE INTERNAL "Whether libmpv is linked")
    message(STATUS "baander-qt media: libmpv enabled from ${_baander_qt_media_prefix}")

    if(NOT EXISTS "${_baander_qt_media_prefix}/include/libavfilter/baander_sound.h")
        message(FATAL_ERROR
            "baander-qt media: the FFmpeg under ${_baander_qt_media_prefix} is older than this client and has no baander_sound filter. "
            "Build the prefix again with: ${CMAKE_CURRENT_LIST_DIR}/build-qt-media.sh, or build-qt-media-native.py on macOS and Windows.")
    endif()

    # The loudness worker decodes tracks with the same exported FFmpeg build, and its filter runs the client's sound chain.
    find_path(BAANDER_QT_FFMPEG_INCLUDE_DIR NAMES libavformat/avformat.h
        PATHS "${_baander_qt_media_prefix}/include" NO_DEFAULT_PATH)
    set(_baander_qt_ffmpeg_libs "")
    set(_baander_qt_ffmpeg_ok TRUE)
    foreach(_name IN ITEMS avfilter avformat avcodec avutil swresample)
        find_library(BAANDER_QT_${_name}_LIBRARY NAMES ${_name} lib${_name}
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
            "Exported FFmpeg shared libraries that the client links")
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

    # Bånder Audio Core's static archive installed in the prefix, used by the
    # media link smoke test (and available to consumers that link the prefix).
    find_library(BAANDER_QT_BAC_LIBRARY NAMES bac libbac
        PATHS "${_baander_qt_media_prefix}/lib" "${_baander_qt_media_prefix}/lib64" NO_DEFAULT_PATH)
    if(BAANDER_QT_BAC_LIBRARY)
        add_library(baander::qt_bac STATIC IMPORTED)
        set_target_properties(baander::qt_bac PROPERTIES
            IMPORTED_LOCATION "${BAANDER_QT_BAC_LIBRARY}"
            INTERFACE_INCLUDE_DIRECTORIES "${_baander_qt_media_prefix}/include")
        set(BAANDER_QT_HAVE_BAC ON CACHE INTERNAL "Whether the prefix libbac is available")
        message(STATUS "baander-qt media: libbac enabled from ${BAANDER_QT_BAC_LIBRARY}")
    else()
        set(BAANDER_QT_HAVE_BAC OFF CACHE INTERNAL "Whether the prefix libbac is available")
    endif()

    if(WIN32 AND BAANDER_QT_HAVE_FFMPEG)
        if(NOT CMAKE_RUNTIME_OUTPUT_DIRECTORY)
            set(CMAKE_RUNTIME_OUTPUT_DIRECTORY "${CMAKE_BINARY_DIR}/bin")
        endif()
        file(GLOB _baander_qt_runtime_dlls "${_baander_qt_media_prefix}/bin/*.dll")
        add_custom_target(qt-media-runtime ALL
            COMMAND ${CMAKE_COMMAND} -E make_directory "${CMAKE_RUNTIME_OUTPUT_DIRECTORY}"
            COMMAND ${CMAKE_COMMAND} -E copy_if_different ${_baander_qt_runtime_dlls} "${CMAKE_RUNTIME_OUTPUT_DIRECTORY}"
            COMMENT "Copying the Qt media prefix DLLs beside the Windows client and test executables"
            VERBATIM)
    endif()
elseif(BAANDER_QT_REQUIRE_MPV)
    message(FATAL_ERROR
        "baander-qt media: libmpv was not found under ${_baander_qt_media_prefix}. "
        "Build it with: cmake --build <build> --target qt-media, or set BAANDER_QT_MEDIA_PREFIX.")
else()
    set(BAANDER_QT_HAVE_MPV OFF CACHE INTERNAL "Whether the libmpv build is linked")
    set(BAANDER_QT_HAVE_FFMPEG OFF CACHE INTERNAL "Whether the exported FFmpeg is linked")
    message(STATUS "baander-qt media: libmpv disabled (set BAANDER_QT_MEDIA_PREFIX or build target qt-media)")
endif()

# Copies the prefix's runtime DLLs ahead of any target that links the media stack
# (the Windows top-level ALL target also populates the shared runtime directory).
function(baander_qt_media_deploy_dlls target)
    if(NOT WIN32 OR NOT BAANDER_QT_MEDIA_PREFIX_RESOLVED)
        return()
    endif()
    file(GLOB _media_dlls "${BAANDER_QT_MEDIA_PREFIX_RESOLVED}/bin/*.dll")
    if(_media_dlls)
        add_custom_command(TARGET ${target} POST_BUILD
            COMMAND ${CMAKE_COMMAND} -E make_directory "$<TARGET_FILE_DIR:${target}>"
            COMMAND ${CMAKE_COMMAND} -E copy_if_different ${_media_dlls} "$<TARGET_FILE_DIR:${target}>"
            VERBATIM)
    endif()
endfunction()
