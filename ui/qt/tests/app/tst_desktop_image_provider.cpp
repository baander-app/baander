#include "app/desktop_image_provider.h"
#include "app/page_picture_provider.h"
#include "core/file_key_store.h"
#include "desktop/client_names.h"
#include "desktop/desktop_auth_controller.h"
#include "desktop/desktop_image_source.h"

#include "../core/local_http_server.h"
#include "../desktop/desktop_test_helpers.h"

#include <QBuffer>
#include <QColor>
#include <QImage>
#include <QTest>
#include <QThread>

#include <memory>
#include <vector>

using namespace Qt::StringLiterals;
using namespace baander;
using namespace desktop_test;

namespace {

QByteArray png(const QSize &size, const QColor &colour = Qt::red)
{
    QImage image(size, QImage::Format_RGB32);
    image.fill(colour);
    QByteArray bytes;
    QBuffer buffer(&bytes);
    buffer.open(QIODevice::WriteOnly);
    image.save(&buffer, "PNG");
    return bytes;
}

/** What the engine does with one image: it asks from a thread of its own and keeps the response until it is finished. */
struct Asked
{
    std::unique_ptr<QQuickImageResponse> response;
    int finished = 0;

    QSize size() const
    {
        const std::unique_ptr<QQuickTextureFactory> texture(response->textureFactory());
        return texture ? texture->textureSize() : QSize();
    }
    QColor colour(const QPoint &at = {}) const
    {
        const std::unique_ptr<QQuickTextureFactory> texture(response->textureFactory());
        return texture ? texture->image().pixelColor(at) : QColor();
    }
};

/** A client core whose open reader has the third page of the issue `spring` in the usual width, in one colour. */
class OpenReader : public desktop::ClientNames
{
public:
    explicit OpenReader(const QColor &colour = Qt::red)
    {
        registry_.addAction("reading.picture", [colour](const client::NamedCall &call) -> client::NamedOutcome {
            const client::Json third = client::Json::object({{"issueId", "spring"}, {"page", 3}, {"width", 1600}});
            if (!(call.parameters == third)) return client::refused("not_possible", "The page has gone.");
            return client::NamedReply{.body = png({1600, 2400}, colour).toStdString(), .bodyType = "image/png"};
        });
    }
};

} // namespace

class DesktopImageProviderTest : public QObject
{
    Q_OBJECT

private slots:
    void onlyAPictureThatNeedsTheAccountGetsASourceOfTheProvider_data()
    {
        QTest::addColumn<QString>("address");
        QTest::addColumn<bool>("provided");
        QTest::newRow("cover") << u"https://baander.app/api/images/abc123/file?preset=thumb"_s << true;
        QTest::newRow("timeline sheet") << u"/api/videos/video-1/timeline-preview?party=party-1"_s << true;
        QTest::newRow("another route of a video") << u"/api/videos/video-1/playback-information"_s << false;
        QTest::newRow("another server") << u"https://cdn.baander.app/cover.jpg"_s << false;
    }

    void onlyAPictureThatNeedsTheAccountGetsASourceOfTheProvider()
    {
        QFETCH(const QString, address);
        QFETCH(const bool, provided);
        const QString source = desktop::desktopImageSource(address);
        const QString prefix = u"image://desktop/"_s;
        QCOMPARE(source.startsWith(prefix), provided);
        QCOMPARE(provided ? desktop::decodeDesktopImageId(source.sliced(prefix.size())) : source, address);
        QCOMPARE(desktop::desktopImageSource(source), source);
    }

    void init()
    {
        fixture_ = std::make_unique<Fixture>();
        server_ = std::make_unique<LocalHttpServer>();
        fixture_->setServerUrl(server_->baseUrl().toString());
        auth_ = fixture_->controller();
        core::FileKeyStore keys(fixture_->directory.filePath(u"keys"_s));
        auth_->apiClient()->setDpopKey(keys.create(u"member"_s));
        core::TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        auth_->apiClient()->setTokens(tokens);
        provider_ = std::make_unique<app::DesktopImageProvider>([this] { return auth_->apiClient(); });
    }

    void cleanup()
    {
        provider_.reset();
        auth_.reset();
        server_.reset();
        fixture_.reset();
    }

    void loadsWithTheSessionsCredentialsFromAnotherThread()
    {
        server_->setHandler([](const LocalHttpServer::Request &) { return LocalHttpServer::Response{200, {}, png({64, 32})}; });
        const auto cover = ask(u"/api/images/cover/file"_s, {16, 16});
        QTRY_COMPARE(cover->finished, 1);
        QCOMPARE(cover->response->errorString(), QString());
        // It covers the size, for a view that cuts off what is outside.
        QCOMPARE(cover->size(), QSize(32, 16));
        QCOMPARE(server_->requests().first().target, "/api/images/cover/file?preset=thumb");
        QCOMPARE(server_->requests().size(), 1);
        QCOMPARE(server_->requests().first().headers.value("authorization"), "DPoP access");
        QCOMPARE(server_->requests().first().headers.value("accept"), "image/*");

        // The same size comes from memory, another size from the server.
        const auto again = ask(u"/api/images/cover/file"_s, {16, 16});
        QTRY_COMPARE(again->finished, 1);
        QCOMPARE(again->size(), QSize(32, 16));
        QCOMPARE(server_->requests().size(), 1);
        const auto larger = ask(u"/api/images/cover/file"_s, {});
        QTRY_COMPARE(larger->finished, 1);
        QCOMPARE(larger->size(), QSize(64, 32));
        QCOMPARE(server_->requests().size(), 2);
    }

    void aWidePictureIsAskedForOnceMoreWhenItsHeightFallsShort()
    {
        server_->setHandler([](const LocalHttpServer::Request &request) {
            const int width = request.target.endsWith("preset=small") ? 300 : request.target.endsWith("preset=medium") ? 600 : 1600;
            return LocalHttpServer::Response{200, {}, png({width, width * 9 / 16})};
        });
        const auto still = ask(u"/api/images/still/file"_s, {294, 294});
        QTRY_COMPARE(still->finished, 1);
        QCOMPARE(still->size().height(), 294);
        QCOMPARE(server_->requests().size(), 2);
        QCOMPARE(server_->requests().last().target, "/api/images/still/file?preset=medium");
    }

    void aPosterIsAskedForByItsWidth()
    {
        server_->setHandler([](const LocalHttpServer::Request &) { return LocalHttpServer::Response{200, {}, png({300, 450})}; });
        const auto poster = ask(u"/api/images/poster/file"_s, {240, 360});
        QTRY_COMPARE(poster->finished, 1);
        QCOMPARE(poster->size(), QSize(240, 360));
        QCOMPARE(server_->requests().size(), 1);
        QCOMPARE(server_->requests().first().target, "/api/images/poster/file?preset=small");
    }

    void aPictureThatIsSmallItselfIsAskedForOnce()
    {
        server_->setHandler([](const LocalHttpServer::Request &) { return LocalHttpServer::Response{200, {}, png({120, 60})}; });
        const auto logo = ask(u"/api/images/logo/file"_s, {294, 294});
        QTRY_COMPARE(logo->finished, 1);
        QCOMPARE(logo->size(), QSize(120, 60));
        QCOMPARE(server_->requests().size(), 1);
    }

    void aFailureSaysWhy()
    {
        server_->setHandler([](const LocalHttpServer::Request &request) {
            return request.path == "/api/images/gone/file" ? LocalHttpServer::Response{404, {}, {}}
                                                           : LocalHttpServer::Response{200, {}, "no image"};
        });
        const auto gone = ask(u"/api/images/gone/file"_s, {});
        QTRY_COMPARE(gone->finished, 1);
        QCOMPARE(gone->response->errorString(), u"The server answered with status 404."_s);
        const auto text = ask(u"/api/images/text/file"_s, {});
        QTRY_COMPARE(text->finished, 1);
        QCOMPARE(text->response->errorString(), u"The image data could not be decoded."_s);
        const auto broken = askId(u"not base64!"_s, {});
        QTRY_COMPARE(broken->finished, 1);
        QVERIFY(!broken->response->errorString().isEmpty());
    }

    void aPictureThatTheServerHasYetToMakeIsAskedForAgain()
    {
        int asked = 0;
        server_->setHandler([&asked](const LocalHttpServer::Request &) {
            return ++asked == 1 ? LocalHttpServer::Response{503, {{"Retry-After", "1"}}, {}} : LocalHttpServer::Response{200, {}, png({240, 340})};
        });
        const auto page = ask(u"/api/reading/issues/winter/pages/4?width=240"_s, {240, 340});
        QTRY_COMPARE(page->finished, 1);
        QCOMPARE(page->size(), QSize(240, 340));
        QCOMPARE(server_->requests().size(), 2);

        // One that its item no longer wants by then is not.
        asked = 0;
        const auto gone = ask(u"/api/reading/issues/winter/pages/5?width=240"_s, {240, 340});
        QTRY_COMPARE(server_->requests().size(), 3);
        QTest::qWait(100);
        gone->response->cancel();
        QTRY_COMPARE(gone->finished, 1);
        QCOMPARE(server_->requests().size(), 3);
    }

    void aCancelledImageStillFinishesSoThatTheEngineDeletesIt()
    {
        server_->setHandler([](const LocalHttpServer::Request &) { return LocalHttpServer::Response{200, {}, png({8, 8}), 200}; });
        const auto early = ask(u"/api/images/early/file"_s, {});
        early->response->cancel();
        QTRY_COMPARE(early->finished, 1);
        QCOMPARE(server_->requests().size(), 0);

        const auto late = ask(u"/api/images/late/file"_s, {});
        QTRY_COMPARE(server_->requests().size(), 1);
        late->response->cancel();
        QTRY_COMPARE(late->finished, 1);
        QCOMPARE(late->size(), QSize());
    }

    void aCancelledImageDoesNotWaitForTheServer()
    {
        server_->setHandler([](const LocalHttpServer::Request &) { return LocalHttpServer::Response{200, {}, png({8, 8}), 60000}; });
        const auto gone = ask(u"/api/images/gone/file"_s, {});
        QTRY_COMPARE(server_->requests().size(), 1);
        gone->response->cancel();
        QTRY_COMPARE(gone->finished, 1);
        QCOMPARE(gone->size(), QSize());
    }

    void whatScrolledPastBeforeItsTurnIsNeverAskedFor()
    {
        server_->setHandler([](const LocalHttpServer::Request &) { return LocalHttpServer::Response{200, {}, png({8, 8})}; });
        std::vector<std::shared_ptr<Asked>> covers;
        for (int i = 0; i < 40; ++i) covers.push_back(ask(u"/api/images/cover-%1/file"_s.arg(i), {8, 8}));
        // The provider takes them all, and they stand in line for their signature.
        QCoreApplication::sendPostedEvents();
        for (std::size_t i = 0; i + 1 < covers.size(); ++i) covers[i]->response->cancel();
        for (const auto &cover : covers) QTRY_COMPARE(cover->finished, 1);
        QCOMPARE(covers.back()->size(), QSize(8, 8));
        QCOMPARE(server_->requests().size(), 1);
    }

    void aPageOfTheReaderComesFromTheClientCoreInTheSizeItIsShownIn()
    {
        const OpenReader reader;
        const desktop::ClientNames *open = &reader;
        app::PagePictureProvider pages([&open] { return open; });
        const auto page = askId(u"spring/3/1600"_s, {600, 901}, &pages);
        QTRY_COMPARE(page->finished, 1);
        QCOMPARE(page->response->errorString(), QString());
        QCOMPARE(page->size(), QSize(600, 901));
        // It is never made larger than the server drew it.
        const auto zoomed = askId(u"spring/3/1600"_s, {3200, 4800}, &pages);
        QTRY_COMPARE(zoomed->finished, 1);
        QCOMPARE(zoomed->size(), QSize(1600, 2400));

        const auto gone = askId(u"spring/4/1600"_s, {600, 900}, &pages);
        QTRY_COMPARE(gone->finished, 1);
        QCOMPARE(gone->response->errorString(), u"The page has gone."_s);
        open = nullptr;
        const auto signedOut = askId(u"spring/3/1600"_s, {600, 900}, &pages);
        QTRY_COMPARE(signedOut->finished, 1);
        QCOMPARE(signedOut->size(), QSize());
    }

    void aPageOfTheReaderIsColouredForItsPaper_data()
    {
        const QString warm = u"0.964706,0,0,0,0,0.901961,0,0,0,0,0.784314,0"_s;
        const QString inverted = u"0.574,-1.43,-0.144,1,-0.426,-0.43,-0.144,1,-0.426,-1.43,0.856,1"_s;
        QTest::addColumn<QColor>("printed");
        QTest::addColumn<QString>("colours");
        QTest::addColumn<QColor>("shown");
        QTest::newRow("white on warm paper") << QColor(255, 255, 255) << warm << QColor(246, 230, 200);
        QTest::newRow("black on warm paper") << QColor(0, 0, 0) << warm << QColor(0, 0, 0);
        QTest::newRow("white turned round") << QColor(255, 255, 255) << inverted << QColor(0, 0, 0);
        QTest::newRow("black turned round") << QColor(0, 0, 0) << inverted << QColor(255, 255, 255);
        // A dark red becomes a light one, and no green or blue.
        QTest::newRow("dark red turned round") << QColor(128, 0, 0) << inverted << QColor(255, 200, 200);
    }

    void aPageOfTheReaderIsColouredForItsPaper()
    {
        QFETCH(const QColor, printed);
        QFETCH(const QString, colours);
        QFETCH(const QColor, shown);
        const OpenReader reader(printed);
        app::PagePictureProvider pages([&reader] { return &reader; });
        const auto page = askId(u"spring/3/1600/"_s + colours, {60, 90}, &pages);
        QTRY_COMPARE(page->finished, 1);
        QCOMPARE(page->size(), QSize(60, 90));
        QCOMPARE(page->colour(), shown);
    }

    void aHighlightDarkensThePageAsInkDoes_data()
    {
        QTest::addColumn<QColor>("printed");
        QTest::addColumn<QString>("colours");
        QTest::addColumn<QColor>("marked");
        // The page times 1 - 0.4 + 0.4 times the colour of the highlight.
        QTest::newRow("white") << QColor(255, 255, 255) << u"-"_s << QColor(255, 236, 153);
        QTest::newRow("black text stays black") << QColor(0, 0, 0) << u"-"_s << QColor(0, 0, 0);
        QTest::newRow("grey text gets no paler") << QColor(100, 100, 100) << u"-"_s << QColor(100, 93, 60);
        QTest::newRow("after the paper") << QColor(255, 255, 255) << u"0.5,0,0,0,0,0.5,0,0,0,0,0.5,0"_s << QColor(128, 119, 77);
    }

    void aHighlightDarkensThePageAsInkDoes()
    {
        QFETCH(const QColor, printed);
        QFETCH(const QString, colours);
        QFETCH(const QColor, marked);
        const OpenReader reader(printed);
        app::PagePictureProvider pages([&reader] { return &reader; });
        // Two lines that reach into each other, and another highlight below.
        const auto page = askId(u"spring/3/1600/"_s + colours + u"/66ffd000,1000,1000,5000,1000,1000,1800,5000,1000_66ffffff,0,8000,10000,1000"_s, {100, 150}, &pages);
        QTRY_COMPARE(page->finished, 1);
        QCOMPARE(page->size(), QSize(100, 150));
        const auto isNear = [](const QColor &one, const QColor &other) {
            return qAbs(one.red() - other.red()) <= 1 && qAbs(one.green() - other.green()) <= 1 && qAbs(one.blue() - other.blue()) <= 1;
        };
        for (const QPoint &inside : {QPoint(30, 20), QPoint(30, 29), QPoint(30, 38)}) {
            QVERIFY2(isNear(page->colour(inside), marked), qPrintable(page->colour(inside).name() + u" at "_s + QString::number(inside.y())));
        }
        const QColor beside = page->colour({80, 20});
        QCOMPARE(page->colour({30, 60}), beside);
        QVERIFY(isNear(page->colour({30, 125}), beside));
    }

    void aPageIsNotShownInColoursThatTheAddressDoesNotSay()
    {
        const OpenReader reader;
        app::PagePictureProvider pages([&reader] { return &reader; });
        for (const QString &colours : {u"warm"_s, u"1,0,0"_s, u"1,0,0,0,0,1,0,0,0,0,1,1e9"_s, u"-/yellow,1,1,1,1"_s, u"-/66ffd000,1,1,1"_s, u"-/66ffd000,1,1,1,-1"_s,
                                       u"-/66ffd000,1,1,1,1/more"_s}) {
            const auto page = askId(u"spring/3/1600/"_s + colours, {60, 90}, &pages);
            QTRY_COMPARE(page->finished, 1);
            QCOMPARE(page->size(), QSize());
        }
    }

private:
    std::shared_ptr<Asked> ask(const QString &path, const QSize &size)
    {
        return askId(desktop::desktopImageSource(path).mid(u"image://desktop/"_s.size()), size);
    }

    std::shared_ptr<Asked> askId(const QString &id, const QSize &size, QQuickAsyncImageProvider *from = nullptr)
    {
        QQuickAsyncImageProvider *const provider = from == nullptr ? provider_.get() : from;
        auto asked = std::make_shared<Asked>();
        const std::unique_ptr<QThread> thread(QThread::create([&] {
            asked->response.reset(provider->requestImageResponse(id, size));
            // The engine's thread goes on; this one ends.
            asked->response->moveToThread(QCoreApplication::instance()->thread());
        }));
        thread->start();
        thread->wait();
        // Nothing has run on this thread since, so no signal is missed.
        connect(asked->response.get(), &QQuickImageResponse::finished, this, [asked = asked.get()] { ++asked->finished; });
        return asked;
    }

    std::unique_ptr<Fixture> fixture_;
    std::unique_ptr<LocalHttpServer> server_;
    std::unique_ptr<desktop::DesktopAuthController> auth_;
    std::unique_ptr<app::DesktopImageProvider> provider_;
};

QTEST_MAIN(DesktopImageProviderTest)
#include "tst_desktop_image_provider.moc"
