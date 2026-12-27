plugins {
    alias(libs.plugins.android.library)
    alias(libs.plugins.kotlin.compose)
    alias(libs.plugins.kotlin.serialization)
}

android {
    namespace = "app.baander.playback"
    compileSdk {
        version = release(libs.versions.compileSdk.get().toInt()) {
            minorApiLevel = libs.versions.compileSdkMinor.get().toInt()
        }
    }

    defaultConfig {
        minSdk = libs.versions.minSdk.get().toInt()
        testInstrumentationRunner = "androidx.test.runner.AndroidJUnitRunner"
    }

    testOptions.targetSdk = libs.versions.targetSdk.get().toInt()
    testOptions.unitTests.isIncludeAndroidResources = true
}

// Robolectric would download the Android that it runs by itself, without the checksums of this build.
val robolectricAndroid = configurations.create("robolectricAndroid") {
    isCanBeConsumed = false
    isTransitive = false
}

// The sound chain is native code, which `client` builds for this computer.
val hostLibraries = project(":client").layout.buildDirectory.dir("host")

tasks.withType<Test>().configureEach {
    val android: FileCollection = robolectricAndroid
    inputs.files(android).withPropertyName("robolectricAndroid").withPathSensitivity(PathSensitivity.NONE)
    jvmArgumentProviders.add(
        CommandLineArgumentProvider {
            listOf("-Drobolectric.offline=true", "-Drobolectric.dependency.dir=${android.singleFile.parent}")
        },
    )
    dependsOn(":client:buildHostLibrary")
    inputs.file(hostLibraries.map { it.file(System.mapLibraryName("baander-client-jni")) })
        .withPropertyName("hostLibrary").withPathSensitivity(PathSensitivity.NONE)
    systemProperty("java.library.path", hostLibraries.get().asFile.path)
}

dependencies {
    api(project(":client"))
    api(libs.okhttp)
    api(libs.media3.exoplayer)
    implementation(platform(libs.compose.bom))
    implementation(project(":design"))
    implementation(libs.compose.foundation)
    implementation(libs.media3.datasource.okhttp)
    implementation(libs.media3.exoplayer.hls)
    implementation(libs.media3.inspector)
    implementation(libs.media3.session)

    testImplementation(libs.junit)
    testImplementation(libs.robolectric)
    testImplementation(libs.test.junit)
    robolectricAndroid(libs.robolectric.android)

    androidTestImplementation(platform(libs.compose.bom))
    androidTestImplementation(libs.activity.compose)
    androidTestImplementation(libs.okhttp.mockwebserver)
    androidTestImplementation(libs.test.core)
    androidTestImplementation(libs.test.junit)
    androidTestImplementation(libs.test.runner)
}
