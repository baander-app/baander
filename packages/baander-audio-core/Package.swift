// swift-tools-version:6.0
import PackageDescription

/// The loudness meter and the limiter, which are what the client core uses. CMakeLists.txt builds the whole library.
let package = Package(
    name: "BaanderAudioCore",
    products: [.library(name: "BaanderLoudness", targets: ["BaanderLoudness"])],
    targets: [
        .target(
            name: "BaanderLoudness",
            path: ".",
            sources: ["src/loudness.cpp", "src/limiter.cpp", "src/bitstream.cpp", "src/tables.cpp"],
            publicHeadersPath: "include",
            // Every build computes the same figures.
            cxxSettings: [.unsafeFlags(["-ffp-contract=off"])]
        ),
    ],
    cxxLanguageStandard: .cxx2b
)
