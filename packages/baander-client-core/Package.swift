// swift-tools-version:6.0
import PackageDescription

let package = Package(
    name: "BaanderClient",
    platforms: [.macOS(.v14), .iOS(.v17), .tvOS(.v17)],
    products: [.library(name: "BaanderClient", targets: ["BaanderClient"])],
    dependencies: [.package(path: "../baander-audio-core")],
    targets: [
        .target(
            name: "BaanderClientCore",
            dependencies: [.product(name: "BaanderLoudness", package: "baander-audio-core")],
            path: ".",
            exclude: ["CMakeLists.txt", "README.md", "kotlin", "scripts", "swift", "tests"],
            sources: ["src", "third_party/qrcodegen/qrcodegen.cpp"],
            publicHeadersPath: "include",
            cxxSettings: [
                .headerSearchPath("src"), .headerSearchPath("third_party"),
                // The equalizer has the same coefficients on every processor.
                .unsafeFlags(["-ffp-contract=off"]),
                // Where the test runner's main thread waits in dispatchMain(), libdispatch on Linux runs the main queue on
                // the threads of its pool, one after another. The loop's check for one thread would end the program.
                .define("NDEBUG", .when(platforms: [.linux])),
            ]
        ),
        .target(name: "BaanderClient", dependencies: ["BaanderClientCore"], path: "swift/Sources/BaanderClient"),
        .testTarget(name: "BaanderClientTests", dependencies: ["BaanderClient"], path: "swift/Tests/BaanderClientTests"),
    ],
    cxxLanguageStandard: .cxx2b
)
