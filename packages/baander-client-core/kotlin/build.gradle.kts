plugins {
    alias(libs.plugins.android.library)
    alias(libs.plugins.kotlin.serialization)
}

android {
    namespace = "app.baander.client"
    compileSdk {
        version = release(libs.versions.compileSdk.get().toInt()) {
            minorApiLevel = libs.versions.compileSdkMinor.get().toInt()
        }
    }
    ndkVersion = libs.versions.ndk.get()

    defaultConfig {
        minSdk = libs.versions.minSdk.get().toInt()
        consumerProguardFiles("consumer-rules.pro")
        ndk {
            abiFilters += listOf("arm64-v8a", "armeabi-v7a", "x86_64")
        }
        externalNativeBuild {
            cmake {
                // The standard library goes into this one library, which hands no C++ object to another.
                arguments += listOf("-DANDROID_STL=c++_static", "-DANDROID_SUPPORT_FLEXIBLE_PAGE_SIZES=ON")
                targets += "baander-client-jni"
            }
        }
    }

    externalNativeBuild {
        cmake {
            path = file("src/main/cpp/CMakeLists.txt")
            version = libs.versions.cmake.get()
        }
    }
}

dependencies {
    api(libs.coroutines.core)
    api(libs.serialization.json)

    testImplementation(libs.junit)
}

// The tests run on this computer, so they need the native library for it. In the debug build the core ends
// the process when it is called from another thread than its own.
val hostBuild = layout.buildDirectory.dir("host")
val hostLibrary = hostBuild.map { it.file(System.mapLibraryName("baander-client-jni")) }

val configureHostLibrary = tasks.register<Exec>("configureHostLibrary") {
    description = "Configures the native library for this computer with the CMake on the PATH."
    commandLine(
        "cmake", "-S", layout.projectDirectory.dir("src/main/cpp"), "-B", hostBuild.get(), "-G", "Ninja", "-DCMAKE_BUILD_TYPE=Debug",
        // For the JDK's headers.
        "-DJAVA_HOME=${System.getProperty("java.home")}",
    )
    outputs.file(hostBuild.map { it.file("build.ninja") })
}

val buildHostLibrary = tasks.register<Exec>("buildHostLibrary") {
    description = "Builds the native library for this computer."
    dependsOn(configureHostLibrary)
    commandLine("cmake", "--build", hostBuild.get(), "--target", "baander-client-jni")
}

tasks.withType<Test>().configureEach {
    dependsOn(buildHostLibrary)
    inputs.file(hostLibrary).withPropertyName("hostLibrary").withPathSensitivity(PathSensitivity.NONE)
    systemProperty("java.library.path", hostBuild.get().asFile.path)
    jvmArgs("-Xcheck:jni")
}
