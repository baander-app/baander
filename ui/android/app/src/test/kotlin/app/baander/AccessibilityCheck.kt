package app.baander

import android.accessibilityservice.AccessibilityServiceInfo
import android.graphics.Bitmap
import android.os.Handler
import android.os.Looper
import android.view.KeyEvent
import android.view.PixelCopy
import android.view.Surface
import android.view.Window
import android.view.accessibility.AccessibilityManager
import android.view.accessibility.AccessibilityNodeInfo
import android.view.accessibility.AccessibilityNodeProvider
import android.view.inspector.WindowInspector
import androidx.activity.ComponentActivity
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.PixelMap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.graphics.compositeOver
import androidx.compose.ui.graphics.luminance
import androidx.compose.ui.graphics.toArgb
import androidx.compose.ui.graphics.toPixelMap
import androidx.compose.ui.platform.ViewRootForTest
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.isRoot
import androidx.compose.ui.test.junit4.AndroidComposeTestRule
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.toSize
import app.baander.design.Accent
import app.baander.design.Mood
import app.baander.design.TextRole
import app.baander.design.palette
import kotlin.math.max
import kotlin.math.min
import org.robolectric.Shadows.shadowOf
import org.robolectric.util.ReflectionHelpers
import org.robolectric.util.ReflectionHelpers.ClassParameter

/**
 * Fails when somebody who uses a screen reader, a keyboard or large text cannot use the window on top. Each picture test
 * ends with it, so that a new sample is checked without another word. A finger needs larger controls than a remote.
 * [withKeys] also walks through the window with the Tab key, which moves the focus and scrolls.
 */
fun AndroidComposeTestRule<*, out ComponentActivity>.checkAccessibility(isTv: Boolean = false, withKeys: Boolean = false) {
    val check = AccessibilityCheck(this, if (isTv) TV_SIZE else FINGER_SIZE)
    check.look()
    if (withKeys) check.walk()
    if (check.problems.isNotEmpty()) throw AssertionError(check.problems.joinToString("\n", "This window is not accessible:\n"))
}

/** What a screen reader says of the window on top, one after the other. */
fun AndroidComposeTestRule<*, out ComponentActivity>.readingOrder(): List<String> = AccessibilityCheck(this, FINGER_SIZE).heard()

/** The window on top. The pictures of Compose show the window of the activity below a menu. */
fun AndroidComposeTestRule<*, *>.pictureOfTop(): Bitmap = runOnIdle {
    val view = WindowInspector.getGlobalWindowViews().last()
    view.invalidate()
    val picture = Bitmap.createBitmap(view.width, view.height, Bitmap.Config.ARGB_8888)
    val done = PixelCopy.OnPixelCopyFinishedListener { check(it == PixelCopy.SUCCESS) }
    val handler = Handler(Looper.getMainLooper())
    if (view.javaClass.simpleName == "DecorView") {
        PixelCopy.request(ReflectionHelpers.getField<Window>(view, "mWindow"), picture, done, handler)
    } else {
        // A menu has a view of its own and no window object.
        val root = ReflectionHelpers.callInstanceMethod<Any>(view, "getViewRootImpl")
        PixelCopy.request(ReflectionHelpers.getField<Surface>(root, "mSurface"), picture, done, handler)
    }
    shadowOf(Looper.getMainLooper()).idle()
    picture
}

/** In dp: what a finger needs, and the smallest key of the keyboard on a TV. */
private const val FINGER_SIZE = 48f
private const val TV_SIZE = 38f

private const val TEXT_CONTRAST = 4.5f

/** The colors that the ring around what has the focus can have. */
internal val RINGS = Mood.entries.flatMap { mood -> Accent.entries.map { palette(mood, it).ring } }.toSet()

private class AccessibilityCheck(private val compose: AndroidComposeTestRule<*, out ComponentActivity>, private val leastSize: Float) {
    val problems = linkedSetOf<String>()

    private val density = compose.activity.resources.displayMetrics.density
    private val top = compose.onAllNodes(isRoot()).fetchSemanticsNodes().last()
    private val view = (top.root as ViewRootForTest).view
    private val window = Rect(Offset.Zero, top.size.toSize())

    /** The texts of the app itself. A name from the library may end in an ellipsis, and none of these. */
    private val ownTexts = R.string::class.java.fields.map { compose.activity.getString(it.getInt(null)) }.toSet()

    /** What a screen reader gets, which is all that nothing else covers. */
    private val read: List<SemanticsNode>
    private val panes: List<SemanticsNode>
    private val picture: PixelMap

    init {
        shadowOf(compose.activity.getSystemService(AccessibilityManager::class.java)).run {
            setEnabledAccessibilityServiceList(listOf(AccessibilityServiceInfo()))
            setEnabled(true)
        }
        // The insets of a window come through Android's queue and move what stands at its edge.
        shadowOf(Looper.getMainLooper()).idle()
        compose.waitForIdle()
        read = nodes().filter { infoOf(it) != null }
        panes = nodes().filter { SemanticsProperties.PaneTitle in it.config }
        picture = takePicture()
    }

    private fun takePicture(): PixelMap {
        val whole = compose.pictureOfTop()
        val (x, y) = IntArray(2).also { place -> compose.runOnIdle { view.getLocationInWindow(place) } }
        return Bitmap.createBitmap(whole, x, y, min(view.width, whole.width - x), min(view.height, whole.height - y)).asImageBitmap().toPixelMap()
    }

    private fun nodes(isMerged: Boolean = true) =
        compose.onAllNodes(SemanticsMatcher("anything") { true }, useUnmergedTree = !isMerged).fetchSemanticsNodes().filter { it.root == top.root }

    private fun infoOf(node: SemanticsNode): AccessibilityNodeInfo? =
        compose.runOnIdle { view.accessibilityNodeProvider.createAccessibilityNodeInfo(numberOf(node)) }

    private fun numberOf(node: SemanticsNode) = if (node.id == top.id) AccessibilityNodeProvider.HOST_VIEW_ID else node.id

    fun look() {
        val controls = read.filter { it.isControl }
        controls.forEach(::checkControl)
        checkSizes(controls)
        checkPictures()
        checkTexts()
        checkOrder()
        checkCovered()
    }

    private fun checkControl(node: SemanticsNode) {
        val config = node.config
        val role = config.getOrNull(SemanticsProperties.Role)
        val hasRole = role != null || listOf(SemanticsActions.SetText, SemanticsActions.SetProgress, SemanticsActions.CustomActions).any { it in config }
        val state = when (role) {
            Role.Tab, Role.RadioButton -> SemanticsProperties.Selected
            Role.Switch, Role.Checkbox -> SemanticsProperties.ToggleableState
            else -> null
        }
        val hold = config.getOrNull(SemanticsActions.OnLongClick)
        if (node.spoken.isBlank()) problems += "no name: ${node.told}"
        if (!hasRole) problems += "no role: ${node.told}"
        if (state != null && state !in config) problems += "does not say whether it is on: ${node.told}"
        if (SemanticsProperties.Focused !in config && node.isEnabled) problems += "takes no focus: ${node.told}"
        if (hold != null && hold.label == null && SemanticsActions.SetText !in config) problems += "does not say what holding does: ${node.told}"
    }

    /** A control that is drawn smaller takes presses around it, unless another one is there. */
    private fun checkSizes(controls: List<SemanticsNode>) {
        val least = leastSize * density
        val places = controls.associateWith { it.whole.grownTo(least) }
        for ((node, place) in places) {
            if (node.isScrolledOut || node.whole.width > least - 1 && node.whole.height > least - 1) continue
            val others = controls.filter { it != node && !it.isIn(node) && !node.isIn(it) && places.getValue(it).deflate(1f).overlaps(place) }
            if (others.isEmpty() && window.inflate(1f).holds(place)) continue
            problems += "too small, ${(node.whole.width / density).toInt()} x ${(node.whole.height / density).toInt()} dp: ${node.told} beside ${others.map { it.told }}"
        }
    }

    /** The words beside a picture say what it shows. One without words, such as a code for a phone, has a name. Who tells news is none. */
    private fun checkPictures() {
        val texts = read.flatMap { it.config.getOrNull(SemanticsProperties.Text).orEmpty() }.map { it.text }
        for (node in read) {
            if (node.isControl || SemanticsProperties.ContentDescription !in node.config || SemanticsProperties.LiveRegion in node.config) continue
            if (node.spoken.length < 2 || node.spoken in texts) problems += "a picture is read: ${node.told}"
        }
    }

    /** A text with the places of its [lines], and the [owner] that it is read with, such as the row of a title. */
    private class Shown(val node: SemanticsNode, val layout: TextLayoutResult, val lines: List<Rect>, val owner: SemanticsNode) {
        val words get() = layout.layoutInput.text.text
    }

    private fun checkTexts() {
        val texts = shownTexts()
        for (text in texts) {
            checkCut(text)
            checkContrast(text)
            checkHeading(text)
        }
        for ((index, one) in texts.withIndex()) {
            for (other in texts.drop(index + 1)) if (one.isOver(other)) problems += "over each other: \"${one.words}\" and \"${other.words}\""
        }
        val isMenu = nodes().any { SemanticsProperties.IsPopup in it.config }
        val hasHeading = read.any { SemanticsProperties.Heading in it.config || SemanticsProperties.PaneTitle in it.config }
        if (!hasHeading && !isMenu && read.count { !it.isControl && it.spoken.isNotBlank() } > 1) problems += "no heading"
    }

    private fun shownTexts(): List<Shown> {
        val merged = nodes().associateBy { it.id }
        val readable = read.map { it.id }.toSet() - top.id
        return nodes(isMerged = false).mapNotNull { node ->
            val layout = node.layout ?: return@mapNotNull null
            val owner = generateSequence(node) { it.parent }.firstNotNullOf { merged[it.id] }
            if (owner.id !in readable || layout.layoutInput.text.isBlank()) return@mapNotNull null
            Shown(node, layout, (0..<layout.lineCount).map { layout.placeOf(it, node) }, owner)
        }
    }

    /** Compose lays the text out again for this question, in all the width that it could have had. */
    private fun TextLayoutResult.placeOf(line: Int, node: SemanticsNode): Rect {
        val width = min(getLineRight(line) - getLineLeft(line), node.size.width.toFloat())
        val left = when (layoutInput.style.textAlign) {
            TextAlign.Center -> (node.size.width - width) / 2
            TextAlign.End -> node.size.width - width
            else -> getLineLeft(line)
        }
        return Rect(left, getLineTop(line), left + width, getLineBottom(line)).translate(node.positionInRoot)
    }

    private fun checkCut(text: Shown) {
        val last = text.layout.lineCount - 1
        val whole = text.node.whole
        val seen = text.node.boundsInRoot
        if (text.layout.isLineEllipsized(last)) {
            if (text.words in ownTexts) problems += "cut: \"${text.words}\""
            if (text.layout.getLineEnd(last, visibleEnd = true) < min(4, text.words.length)) problems += "almost nothing left: \"${text.words}\""
        } else {
            val isTooWide = last == 0 && text.layout.multiParagraph.maxIntrinsicWidth > whole.width + 2
            // What is typed scrolls in its field.
            val isTyped = SemanticsProperties.EditableText in text.node.config
            if (!isTyped && (isTooWide || text.lines.last().bottom > whole.bottom + 1)) problems += "beyond its place: \"${text.words}\""
        }
        val breaks = (0..<last).map(text.layout::getLineEnd)
        if (breaks.any { text.words[it - 1].isLetter() && text.words[it].isLetter() }) problems += "broken in a word: \"${text.words}\""
        val isClipped = whole.width - seen.width > 1 || whole.height - seen.height > 1
        if (isClipped && !text.node.isScrolledOut && !seen.isEmpty) problems += "beyond its edge: \"${text.words}\""
    }

    private fun Shown.isOver(other: Shown): Boolean {
        // The placeholder of a field stands where its text will be.
        if (layer != other.layer || SemanticsProperties.EditableText in node.config) return false
        val seen = lines.filter { node.boundsInRoot.inflate(1f).holds(it) }.map { it.deflate(1.5f) }
        val othersSeen = other.lines.filter { other.node.boundsInRoot.inflate(1f).holds(it) }.map { it.deflate(1.5f) }
        return seen.any { line -> othersSeen.any(line::overlaps) }
    }

    /** What lies over the page, such as a panel or a notice. Its texts may cover those of the page. */
    private val Shown.layer
        get() = generateSequence(node) { it.parent }.firstOrNull { SemanticsProperties.PaneTitle in it.config || SemanticsProperties.LiveRegion in it.config }?.id

    /** Against the color that most of the text's place has. */
    private fun checkContrast(text: Shown) {
        val isBelowPane = panes.any { it.id != text.layer && it.boundsInRoot.overlaps(text.node.boundsInRoot) }
        if (!text.owner.isEnabled || isBelowPane) return
        val colors = mutableMapOf<Int, Int>()
        for (line in text.lines) picture.forEachPixel(line.intersect(text.node.boundsInRoot)) { colors.merge(it.toArgb(), 1, Int::plus) }
        val under = Color(colors.maxByOrNull { it.value }?.key ?: return)
        val shown = text.layout.layoutInput.style.color.compositeOver(under)
        val (dark, light) = listOf(shown.luminance(), under.luminance()).sorted()
        val contrast = (light + 0.05f) / (dark + 0.05f)
        if (contrast < TEXT_CONTRAST) problems += "contrast %.2f of \"%s\": #%06x on #%06x".format(contrast, text.words, shown.toArgb() and 0xFFFFFF, under.toArgb() and 0xFFFFFF)
    }

    /** What is as large as the title of a section is one, unless a press on it does something, it is a code or one of the lines of a song. */
    private fun checkHeading(text: Shown) {
        val style = text.layout.layoutInput.style
        val isLarge = style.fontSize >= TextRole.Title.phoneSize && style.letterSpacing.value <= 0
        val isSilent = generateSequence(text.node) { it.parent }.any { it.config.isClearingSemantics }
        val isLine = SemanticsProperties.Selected in text.node.config
        if (isLarge && !isSilent && !isLine && !text.owner.isControl && SemanticsProperties.Heading !in text.node.config) problems += "no heading: \"${text.words}\""
    }

    /** What the screen reader reads, one after the other. */
    private fun order(): List<SemanticsNode> {
        val next = read.associateWith { node ->
            val info = infoOf(node) ?: return@associateWith -1
            compose.runOnIdle { view.accessibilityNodeProvider.addExtraDataToAccessibilityNodeInfo(numberOf(node), info, READ_BEFORE, null) }
            info.extras.getInt(READ_BEFORE, -1)
        }
        val byNumber = read.associateBy { it.id }
        val starts = read.filter { node -> next.getValue(node) in byNumber && next.values.none { it == node.id } }
        return starts.flatMap { start -> generateSequence(start) { byNumber[next.getValue(it)] }.take(read.size) }.distinct().filter { it.isHeard }
    }

    fun heard() = order().map { it.spoken }

    private fun checkOrder() {
        val order = order()
        if (order.isEmpty() && read.count { it.isHeard } > 1) problems += "no order"
        for ((one, next) in order.zipWithNext()) {
            // Up is the way to what stands beside, such as the next column or a panel, and otherwise a way back.
            val isUp = next.boundsInRoot.bottom <= one.boundsInRoot.top + 1 && next.boundsInRoot.left < one.boundsInRoot.right - 1
            if (isUp && panes.none { next.isIn(it) && !one.isIn(it) }) problems += "read too late: ${next.told} after ${one.told}"
        }
        for (group in nodes()) {
            if (listOf(SemanticsProperties.PaneTitle, SemanticsProperties.SelectableGroup, SemanticsActions.ScrollBy).none { it in group.config }) continue
            val begins = (listOf(false) + order.map { it.isIn(group) }).zipWithNext().count { (before, now) -> now && !before }
            if (begins > 1) problems += "read in $begins parts: ${order.filter { it.isIn(group) }.map { it.spoken }}"
        }
    }

    private fun checkCovered() {
        for (pane in panes) {
            val covered = read.filter { it.isHeard && it != pane && !it.isIn(pane) && pane.boundsInRoot.holds(it.boundsInRoot) }
            if (covered.isNotEmpty()) problems += "read under \"${pane.config[SemanticsProperties.PaneTitle]}\": ${covered.map { it.spoken }}"
        }
    }

    /** Every control has its turn, and shows it. */
    fun walk() {
        val wanted = read.filter { it.isControl && it.isEnabled && !it.waitsBelowPane }
        // One that its list has thrown away no longer knows where it was.
        val listed = wanted.filter { it.isListed }.map { it.id }.toSet()
        compose.runOnIdle {
            view.requestFocusFromTouch()
            val hasFocus = ClassParameter.from(Boolean::class.javaPrimitiveType, true)
            ReflectionHelpers.callInstanceMethod<Unit>(view.viewTreeObserver, "dispatchOnWindowFocusChange", hasFocus)
        }
        val visited = mutableSetOf<Int>()
        val names = mutableSetOf<String>()
        // A list that has scrolled meanwhile makes a row again, which then has another number.
        fun wasVisited(node: SemanticsNode) = node.id in visited || node.id in listed && node.spoken in names
        var misses = 0
        while (misses < 3 && visited.size < 200) {
            for (action in listOf(KeyEvent.ACTION_DOWN, KeyEvent.ACTION_UP)) compose.runOnIdle { view.dispatchKeyEvent(KeyEvent(action, KeyEvent.KEYCODE_TAB)) }
            val node = nodes().lastOrNull { it.config.getOrNull(SemanticsProperties.Focused) == true && it.id != top.id }
            if (node == null || !visited.add(node.id)) {
                if (wanted.all(::wasVisited)) break
                misses++
                continue
            }
            names += node.spoken
            // A notice goes away by itself.
            val isBelowNotice = nodes().any { SemanticsProperties.LiveRegion in it.config && it.boundsInRoot.overlaps(node.boundsInRoot) }
            // Some rings are there one picture later.
            if (!isBelowNotice && (1..2).none { isRingSeen(node) }) problems += "no ring: ${node.told}"
        }
        for (node in wanted) if (!wasVisited(node)) problems += "not reached by Tab: ${node.told}"
    }

    /** The rest of a page that a panel covers in part has its turn when the panel is closed. */
    private val SemanticsNode.waitsBelowPane: Boolean
        get() {
            val page = generateSequence(parent) { it.parent }.lastOrNull { SemanticsActions.ScrollBy in it.config } ?: return false
            return panes.any { !isIn(it) && !page.isIn(it) && it.boundsInRoot.overlaps(page.boundsInRoot) }
        }

    private fun isRingSeen(node: SemanticsNode): Boolean {
        var count = 0
        takePicture().forEachPixel(node.boundsInRoot.inflate(5 * density).intersect(window)) { if (it in RINGS) count++ }
        return count >= node.boundsInRoot.minDimension * density
    }

    private fun PixelMap.forEachPixel(place: Rect, work: (Color) -> Unit) {
        for (y in place.top.toInt()..<min(place.bottom.toInt(), height)) {
            for (x in place.left.toInt()..<min(place.right.toInt(), width)) work(this[x, y])
        }
    }

    private val SemanticsNode.isControl get() = CONTROLS.any { it in config }
    private val SemanticsNode.isEnabled get() = SemanticsProperties.Disabled !in config
    private val SemanticsNode.isHeard get() = id != top.id && !boundsInRoot.isEmpty && (spoken.isNotBlank() || isControl)
    private val SemanticsNode.spoken: String
        get() = (config.getOrNull(SemanticsProperties.ContentDescription) ?: config.getOrNull(SemanticsProperties.Text).orEmpty().map { it.text }).joinToString()
    private val SemanticsNode.told: String
        get() = "\"$spoken\" (${config.getOrNull(SemanticsProperties.Role) ?: "no role"} at ${(boundsInRoot.left / density).toInt()}, ${(boundsInRoot.top / density).toInt()})"

    /** The place without what the edge of a list or of the window cuts off. */
    private val SemanticsNode.whole get() = Rect(positionInRoot, size.toSize())
    private val SemanticsNode.isScrolledOut
        get() = whole != boundsInRoot && generateSequence(parent) { it.parent }.any { SemanticsActions.ScrollBy in it.config }
    private val SemanticsNode.isListed get() = generateSequence(parent) { it.parent }.any { SemanticsActions.ScrollToIndex in it.config }
    private val SemanticsNode.layout: TextLayoutResult?
        get() {
            val ask = config.getOrNull(SemanticsActions.GetTextLayoutResult)?.action ?: return null
            return mutableListOf<TextLayoutResult>().also { answer -> compose.runOnIdle { ask(answer) } }.firstOrNull()
        }

    private fun SemanticsNode.isIn(other: SemanticsNode) = generateSequence(parent) { it.parent }.any { it.id == other.id }
    private fun Rect.holds(other: Rect) = other.left >= left && other.top >= top && other.right <= right && other.bottom <= bottom
    private fun Rect.grownTo(least: Float): Rect {
        val sides = (max(width, least) - width) / 2
        val ends = (max(height, least) - height) / 2
        return Rect(left - sides, top - ends, right + sides, bottom + ends)
    }

    private companion object {
        /** Compose's name for the number of the node that follows. */
        const val READ_BEFORE = "android.view.accessibility.extra.EXTRA_DATA_TEST_TRAVERSALBEFORE_VAL"
        val CONTROLS = listOf(SemanticsActions.OnClick, SemanticsActions.SetProgress, SemanticsActions.SetText, SemanticsActions.CustomActions)
    }
}
