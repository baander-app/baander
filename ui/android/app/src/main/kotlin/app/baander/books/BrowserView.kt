package app.baander.books

import android.annotation.SuppressLint
import android.content.Context
import android.content.pm.ApplicationInfo
import android.graphics.Color
import android.net.Uri
import android.os.Message
import android.view.View
import android.view.ViewGroup
import android.webkit.ConsoleMessage
import android.webkit.CookieManager
import android.webkit.GeolocationPermissions
import android.webkit.JsPromptResult
import android.webkit.JsResult
import android.webkit.PermissionRequest
import android.webkit.RenderProcessGoneDetail
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceRequest
import android.webkit.WebResourceResponse
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import androidx.webkit.JavaScriptReplyProxy
import androidx.webkit.ProxyConfig
import androidx.webkit.ProxyController
import androidx.webkit.WebViewCompat
import androidx.webkit.WebViewFeature
import app.baander.core.ClientCore
import app.baander.core.json
import app.baander.design.R

/**
 * The browser view of the device with the engine for books in it. It loads that one page, hears its messages, and answers it
 * out of [BookFiles]. It opens no other address, keeps nothing, and gets nothing of the device. [browserProblem] has found that
 * the device can show it.
 */
@SuppressLint("ViewConstructor", "SetJavaScriptEnabled", "RequiresFeature")
internal class BrowserView(context: Context, core: ClientCore, private val model: BookReaderModel) : WebView(context), PageEngine {
    // The bytes of a font are read as those of any other file in the resources.
    @SuppressLint("ResourceType")
    private val files = BookFiles(core, context.assets, { resources.openRawResource(R.font.geist) })
    private var replies: JavaScriptReplyProxy? = null
    private var hasEnded = false
    private val askAgain = Runnable(::askForPictures)

    init {
        files.pictures.onChange = { post(askAgain) }
        setWebContentsDebuggingEnabled(context.applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE != 0)
        settings.run {
            javaScriptEnabled = true
            // The engine sets the size of the text, which would otherwise be enlarged twice.
            textZoom = 100
            // For books that name no font, as in the browser of a computer.
            standardFontFamily = "serif"
            cacheMode = WebSettings.LOAD_NO_CACHE
            // What is answered here needs no network, and nothing else should get there.
            blockNetworkLoads = true
            safeBrowsingEnabled = false
            allowFileAccess = false
            allowContentAccess = false
            setGeolocationEnabled(false)
            setSupportMultipleWindows(true)
            setSupportZoom(false)
        }
        CookieManager.getInstance().setAcceptCookie(false)
        // A view that asks for as much room as its content needs tells its page that the window has no height.
        layoutParams = ViewGroup.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT)
        setBackgroundColor(Color.TRANSPARENT)
        overScrollMode = OVER_SCROLL_NEVER
        isVerticalScrollBarEnabled = false
        isHorizontalScrollBarEnabled = false
        // The pages around it take the keys, and tell a screen reader what is in sight.
        isFocusable = false
        isFocusableInTouchMode = false
        importantForAccessibility = IMPORTANT_FOR_ACCESSIBILITY_NO_HIDE_DESCENDANTS
        importantForAutofill = View.IMPORTANT_FOR_AUTOFILL_NO_EXCLUDE_DESCENDANTS
        // The engine selects words itself, and Android would put its own menu over them.
        setOnLongClickListener { true }
        isHapticFeedbackEnabled = false
        // An address that somebody drops here would be opened.
        setOnDragListener { _, _ -> true }
        webViewClient = Guard()
        webChromeClient = Refusals()
        WebViewCompat.addWebMessageListener(this, "baanderBookBridge", setOf(BookFiles.ORIGIN)) { _, message, _, isMainFrame, proxy ->
            if (!isMainFrame) return@addWebMessageListener
            replies = proxy
            message.data?.let { model.hear(it, this) }
        }
        WebViewCompat.addDocumentStartJavaScript(this, NO_PEERS, setOf("*"))
        ProxyController.getInstance().setProxyOverride(nowhere, context.mainExecutor) { if (!hasEnded) loadUrl(BookFiles.PAGE) }
    }

    override fun send(command: String) {
        replies?.postMessage(command)
    }

    /** The pictures that had to make way are asked for again. While some are left it looks after them, whatever becomes of the others. */
    private fun askForPictures() {
        removeCallbacks(askAgain)
        if (hasEnded) return
        val turn = files.pictures.next() ?: return
        evaluateJavascript(turn.script) { answer ->
            val hasNew = files.pictures.settle(turn, json.decodeFromString<PictureLine.Turn.Answer?>(answer))
            // The engine takes a picture without the mark for a missing one soon.
            postDelayed(askAgain, if (hasNew) 0 else LOOK_AFTER)
        }
    }

    /** It is gone from the page. */
    fun end() {
        hasEnded = true
        removeCallbacks(askAgain)
        replies = null
        files.close()
        destroy()
    }

    private inner class Guard : WebViewClient() {
        override fun shouldInterceptRequest(view: WebView, request: WebResourceRequest): WebResourceResponse = files.answer(request.url, request.method, request.requestHeaders["Referer"])

        // The engine's page is loaded by the app, and leads nowhere.
        override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest) = true

        override fun onRenderProcessGone(view: WebView, detail: RenderProcessGoneDetail): Boolean {
            model.lose(this@BrowserView)
            return true
        }
    }
}

/** How long the pictures in line wait at most until somebody looks after them, in milliseconds. */
private const val LOOK_AFTER = 1_000L

private val needed = listOf(WebViewFeature.WEB_MESSAGE_LISTENER, WebViewFeature.PROXY_OVERRIDE, WebViewFeature.DOCUMENT_START_SCRIPT)

/**
 * For a hint such as `preconnect` a page connects to a server without asking [BookFiles]. With this proxy it does not, nor does
 * it look up the server's name. Nothing answers there, because no app may listen on so low a port.
 */
private val nowhere by lazy { ProxyConfig.Builder().addProxyRule("127.0.0.1:9").removeImplicitRules().build() }

/**
 * WebRTC goes past the proxy too, and the browser view has no setting against it. This takes it from the scripts of the page.
 * One that looked for it in an empty frame would still find it.
 */
private const val NO_PEERS = "delete globalThis.RTCPeerConnection; delete globalThis.webkitRTCPeerConnection"

/** Everything that a page could ask the app or the device for is refused. */
private class Refusals : WebChromeClient() {
    override fun onCreateWindow(view: WebView, isDialog: Boolean, isUserGesture: Boolean, resultMsg: Message) = false
    override fun onPermissionRequest(request: PermissionRequest) = request.deny()
    override fun onGeolocationPermissionsShowPrompt(origin: String, callback: GeolocationPermissions.Callback) = callback.invoke(origin, false, false)

    override fun onShowFileChooser(view: WebView, chosen: ValueCallback<Array<Uri>>, parameters: FileChooserParams): Boolean {
        chosen.onReceiveValue(null)
        return true
    }

    override fun onJsAlert(view: WebView, url: String, message: String, result: JsResult) = cancelled(result)
    override fun onJsConfirm(view: WebView, url: String, message: String, result: JsResult) = cancelled(result)
    override fun onJsPrompt(view: WebView, url: String, message: String, defaultValue: String?, result: JsPromptResult) = cancelled(result)
    override fun onJsBeforeUnload(view: WebView, url: String, message: String, result: JsResult) = cancelled(result)

    private fun cancelled(result: JsResult): Boolean {
        result.cancel()
        return true
    }

    /** It could hold words of the book, which belong into no log. */
    override fun onConsoleMessage(message: ConsoleMessage) = true
}

/** Why the browser view of a device can show no book: there is none, or its [version] is too old. [name] is the app that brings it. */
class BrowserProblem(val app: String, val name: String, val version: String)

/** The engine works with this version of Chromium and later ones. */
internal const val OLDEST_BROWSER = 133

/** The app that brings Android its browser view, for a device that has switched it off or removed it. */
private const val BROWSER_APP = "com.google.android.webview"

/** Null when nothing stands in the way of a book. */
internal fun browserProblem(context: Context): BrowserProblem? {
    val browser = WebViewCompat.getCurrentWebViewPackage(context) ?: return BrowserProblem(BROWSER_APP, "", "")
    val version = browser.versionName.orEmpty()
    if (!isTooOld(version) && needed.all(WebViewFeature::isFeatureSupported)) return null
    val name = browser.applicationInfo?.loadLabel(context.packageManager)?.toString().orEmpty()
    return BrowserProblem(browser.packageName, name, version.substringBefore('.'))
}

/** A number that cannot be read is no reason to refuse every book. */
internal fun isTooOld(version: String) = (version.substringBefore('.').toIntOrNull() ?: OLDEST_BROWSER) < OLDEST_BROWSER

/** Where the app stores of Android find the [app]. */
internal fun storeAddress(app: String) = "market://details?id=$app"
